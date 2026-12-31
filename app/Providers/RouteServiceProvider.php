<?php

namespace App\Providers;

use App\Utils\Helper;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Console\Input\ArgvInput;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        // HTTPS scheme is forced per-request via middleware (Octane-safe).
        $this->configureRateLimiting();
        parent::boot();
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('subscribe', function (Request $request) {
            $ipEnabled = (bool) admin_setting('subscribe_limit_by_ip_enable', 0);
            $tokenEnabled = (bool) admin_setting('subscribe_limit_by_token_enable', 0);

            if (!$ipEnabled && !$tokenEnabled) {
                return Limit::none();
            }

            $tooManyResponse = static function (Request $request, array $headers) {
                return response('Too Many Requests', 429, array_merge($headers, [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'Cache-Control' => 'private, no-store',
                    'Vary' => 'User-Agent',
                ]));
            };

            $limits = [];

            if ($tokenEnabled) {
                $routeToken = $request->route('token');
                $rawToken = $routeToken !== null ? $routeToken : $request->query('token');
                $validToken = ($rawToken !== null && $rawToken !== '')
                    ? Helper::validateSubscriptionToken($rawToken)
                    : null;

                if ($validToken !== null) {
                    $tokenCount = max(1, (int) admin_setting('subscribe_limit_token_count', 15));
                    $tokenExpire = max(1, (int) admin_setting('subscribe_limit_token_expire', 1));
                    $tokenLimit = Limit::perMinutes($tokenExpire, $tokenCount)
                        ->by('sub:tok:' . hash('sha256', strtolower($validToken)))
                        ->response($tooManyResponse);

                    // Laravel charges limits in order. Check the token first, but when
                    // both limits apply, charge it only if the IP gate also admitted the request.
                    if ($ipEnabled) {
                        $tokenLimit->after(static fn () => true);
                    }
                    $limits[] = $tokenLimit;
                }
            }

            if ($ipEnabled) {
                $ipCount = max(1, (int) admin_setting('subscribe_limit_ip_count', 60));
                $ipExpire = max(1, (int) admin_setting('subscribe_limit_ip_expire', 1));
                $limits[] = Limit::perMinutes($ipExpire, $ipCount)
                    ->by('sub:ip:' . (string) ($request->ip() ?: 'unknown'))
                    ->response($tooManyResponse);
            }

            return $limits !== [] ? $limits : Limit::none();
        });
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        // Image builds and first-time installation run before database-backed route names exist.
        if ($this->app->runningInConsole()
            && in_array((new ArgvInput())->getFirstArgument(), ['package:discover', 'storage:link', 'xboard:install'], true)) {
            return;
        }
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        Route::group([
            'prefix' => '/api/v1',
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V1') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V1\\' . basename($file, '.php'))->map($router);
            }
        });


        Route::group([
            'prefix' => '/api/v2',
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V2') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V2\\' . basename($file, '.php'))->map($router);
            }
        });
    }
}
