<?php

namespace App\Services\Plugin;

use App\Http\Middleware\Admin;
use App\Http\Middleware\RequestLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/** One instance per getPlugins request. Never dispatch a route or instantiate its controller. */
final class PluginRouteAvailability
{
    private ?array $routes = null;
    private array $matches = [];

    public function __construct(private Router $router, private Request $request)
    {
    }

    public function forPages(string $directory, array $pages): array
    {
        $result = [];
        $root = realpath($directory);
        foreach ($pages as $path => $page) {
            if (!$root || !is_array($page)) {
                continue;
            }
            $actions = is_array($page['actions'] ?? null) ? $page['actions'] : [];
            $api = is_array($page['api'] ?? null) ? $page['api'] : [];
            $save = ($actions['create'] ?? false) === true || ($actions['edit'] ?? false) === true;
            $result[$path] = [
                'list' => $this->available($root, 'GET', $api['list'] ?? null),
                'save' => $save && $this->available($root, 'POST', $api['save'] ?? null),
                'delete' => ($actions['delete'] ?? false) === true
                    && $this->available($root, 'POST', $api['delete'] ?? null),
            ];
        }

        return $result;
    }

    private function available(string $root, string $method, mixed $path): bool
    {
        if (!is_string($path) || !preg_match('#^/?[\pL\pN._~-]+(?:/[\pL\pN._~-]+)*/?$#uD', $path)
            || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path)) {
            return false;
        }

        $uri = Str::beforeLast($this->request->path(), '/plugin/getPlugins') . '/' . trim($path, '/');
        $key = $method . ' ' . $uri;
        if (!array_key_exists($key, $this->matches)) {
            try {
                $this->matches[$key] = $this->handlerFiles($method, $uri);
            } catch (Throwable) {
                // Missing routes, unloadable controllers and ambiguous handlers stay local to this action.
                $this->matches[$key] = [];
            }
        }

        $files = $this->matches[$key];
        foreach ($files as $file) {
            if (!$file || !str_starts_with((string) realpath($file), $root . DIRECTORY_SEPARATOR)) {
                return false;
            }
        }
        return $files !== [];
    }

    private function handlerFiles(string $method, string $uri): array
    {
        $this->routes ??= $this->indexRoutes();
        // Preserve registration order, including parameterized routes that might shadow a literal.
        $candidates = ($this->routes[$method][$uri] ?? []) + ($this->routes[$method]['*'] ?? []);
        if (!$candidates) {
            return [];
        }

        ksort($candidates);
        $collection = new RouteCollection();
        foreach ($candidates as $candidate) {
            $collection->add(clone $candidate);
        }
        $probe = Request::create($this->request->getSchemeAndHttpHost() . '/' . $uri, $method);
        $route = $collection->match($probe);
        $middleware = $this->router->resolveMiddleware($route->middleware(), $route->excludedMiddleware());
        if ($route->isFallback || !in_array(Admin::class, $middleware, true)
            || !in_array(RequestLog::class, $middleware, true)) {
            return [];
        }

        return $this->sourceFiles($route);
    }

    private function indexRoutes(): array
    {
        $index = [];
        $byMethod = $this->router->getRoutes()->getRoutesByMethod();
        foreach (['GET', 'POST'] as $method) {
            foreach (array_values($byMethod[$method] ?? []) as $order => $route) {
                $uri = $route->uri();
                $index[$method][str_contains($uri, '{') ? '*' : $uri][$order] = $route;
            }
        }
        return $index;
    }

    private function sourceFiles(Route $route): array
    {
        $uses = $route->getAction('uses');
        if ($uses instanceof Closure) {
            return [(new ReflectionFunction($uses))->getFileName()];
        }
        if (!is_string($uses) || !str_contains($uses, '@')) {
            return [];
        }

        [$class, $method] = explode('@', $uses, 2);
        $controller = new ReflectionClass($class);
        $handler = new ReflectionMethod($class, $method);
        if (!$controller->isInstantiable() || !$handler->isPublic() || $handler->isAbstract()) {
            return [];
        }

        // A local class inheriting a shared implementation does not prove exclusive ownership.
        return [$controller->getFileName(), $handler->getFileName()];
    }
}
