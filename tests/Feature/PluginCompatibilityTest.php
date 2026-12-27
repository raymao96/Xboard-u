<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\PluginController;
use App\Http\Middleware\Admin;
use App\Http\Middleware\RequestLog;
use App\Models\Plugin;
use App\Models\User;
use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\PluginRouteAvailability;
use App\Traits\HasPluginConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PluginCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_saved_plugins_controller_cache_is_refreshed(): void
    {
        Sanctum::actingAs(new User(['is_admin' => true]));
        Plugin::create([
            'code' => 'telegram', 'name' => 'Telegram', 'version' => '1.0.0',
            'type' => 'feature', 'is_enabled' => true, 'config' => '{"enabled":true}',
            'installed_at' => now(),
        ]);
        $reader = new class {
            use HasPluginConfig;
        };
        $reader->setPluginCode('telegram');
        $this->assertTrue($reader->getConfig('enabled'));
        Cache::put('plugin_config_other', ['mark' => 'B1'], 3600);
        $fields = app(PluginConfigService::class)->getConfig('telegram');
        $key = array_key_first($fields);
        $this->assertNotNull($key);
        $this->postJson('/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/config', [
            'code' => 'telegram', 'config' => [$key => false, 'unknown' => 'ignored'],
        ])->assertOk()->assertExactJson(['message' => '配置更新成功']);

        $reader->setPluginCode('telegram');
        $this->assertSame([$key => false], $reader->getConfig());
        $this->assertSame(['mark' => 'B1'], Cache::get('plugin_config_other'));
    }

    public function test_invalid_fields_do_not_hide_other_plugins_or_create_a_partial_config(): void
    {
        $root = sys_get_temp_dir() . '/xboard-field-' . bin2hex(random_bytes(8));
        $manager = new class($root) extends PluginManager {
            public function __construct(string $root)
            {
                parent::__construct();
                $this->pluginPath = $root;
            }
        };
        $this->app->instance(PluginManager::class, $manager);
        $this->app->forgetInstance(PluginConfigService::class);
        Sanctum::actingAs(new User(['is_admin' => true]));
        $code = 'broken_field';
        $path = $manager->getUserPluginPath($code);
        $metadata = [
            'code' => $code, 'name' => 'Sample', 'version' => '1.0.0',
            'author' => 'Test', 'description' => 'Invalid field example',
        ];
        Plugin::create($metadata + [
            'type' => 'feature', 'is_enabled' => false, 'config' => '{"mark":"safe"}', 'installed_at' => now(),
        ]);
        $prefix = '/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/';
        try {
            File::ensureDirectoryExists($path);
            File::put($path . '/config.json', json_encode($metadata + [
                'config' => ['mark' => ['type' => 'string'], 'broken' => ['label' => 'Missing type']],
                'admin_menus' => [false],
                'admin_crud' => ['bad' => 42],
            ]));
            $items = collect($this->getJson($prefix . 'getPlugins')->assertOk()->json('data'))->keyBy('code');
            $this->assertTrue($items->has('telegram'));
            $this->assertTrue($items->has($code));
            $this->assertNull($items[$code]['admin_crud_availability']);
            $fields = $this->getJson($prefix . 'config?code=' . $code)->assertOk()->json('data');
            $this->assertSame(['mark', 'broken'], array_keys($fields));
            $this->assertSame('safe', $fields['mark']['value']);
            $this->assertNull($fields['broken']['type']);
            $this->assertSame($items[$code]['config'], $fields);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_availability_uses_the_matching_handler_and_effective_middleware_without_dispatch(): void
    {
        $routes = new class extends RouteCollection {
            public int $reads = 0;

            public function getRoutesByMethod()
            {
                $this->reads++;
                return parent::getRoutesByMethod();
            }
        };
        $router = new Router($this->app['events'], $this->app);
        $router->setRoutes($routes);
        $router->aliasMiddleware('admin', Admin::class);
        $router->aliasMiddleware('log', RequestLog::class);
        $request = Request::create('https://example.test/api/v2/control/plugin/getPlugins');
        $availability = new PluginRouteAvailability($router, $request);
        $handler = [PluginHandlerFixture::class, 'handle'];
        $external = [PluginController::class, 'index'];
        $router->group(['prefix' => 'api/v2/control', 'middleware' => ['admin', 'log']], function () use (
            $router, $handler, $external
        ) {
            $router->get('items/{view}', $external);
            $router->get('items/all', $handler);
            $router->get('report/list', $handler);
            $router->post('my_plugin/save', $handler);
            $router->post('my-plugin/delete', $handler);
            $router->post('no-log', $handler)->withoutMiddleware('log');
            $router->post('no-admin', $handler)->withoutMiddleware('admin');
            $router->post('wrong-owner', $external);
            $router->post('missing', [PluginHandlerFixture::class, 'missing']);
            $router->get('shared', [PluginHandlerFixture::class, 'success']);
            $router->get('local', static fn () => throw new \LogicException('must not run'));
        });

        $page = [
            'api' => ['list' => '/report/list', 'save' => '/my_plugin/save', 'delete' => '/my-plugin/delete'],
            'actions' => ['create' => true, 'edit' => true, 'delete' => true],
        ];
        $valid = ['list' => true, 'save' => true, 'delete' => true];
        $none = array_fill_keys(array_keys($valid), false);
        $pages = ['records' => $page, 'summary' => ['api' => $page['api'], 'form' => []]];
        $this->assertSame(['records' => $valid, 'summary' => ['list' => true, 'save' => false, 'delete' => false]],
            $availability->forPages(__DIR__, $pages));
        $this->assertSame($none, $availability->forPages(app_path(), $pages)['records']);
        foreach (['/no-log', '/no-admin', '/wrong-owner', '/missing', '/report/list',
            '/not-registered', 'https://example.test', '../save', '//other', '/my_plugin//save'] as $path) {
            $page['api']['save'] = $path;
            $this->assertSame(array_replace($valid, ['save' => false]),
                $availability->forPages(__DIR__, ['test' => $page])['test'], $path);
        }
        $page['api'] = ['list' => '/items/all'];
        $this->assertSame($none, $availability->forPages(__DIR__, [$page])[0]);
        $page['api']['list'] = '/shared';
        $this->assertSame($none, $availability->forPages(__DIR__, [$page])[0]);
        $page['api']['list'] = '/local';
        $this->assertTrue($availability->forPages(__DIR__, [$page])[0]['list']);
        $this->assertSame(1, $routes->reads);
    }
}

final class PluginHandlerFixture extends \App\Http\Controllers\Controller
{
    public function __construct()
    {
        throw new \LogicException('Checking a route must not instantiate the controller');
    }

    public function handle(): never
    {
        throw new \LogicException('Checking a route must not invoke the handler');
    }
}
