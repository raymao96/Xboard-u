<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\PluginController;
use App\Http\Middleware\Admin;
use App\Http\Middleware\RequestLog;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\User;
use Carbon\CarbonImmutable;
use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\PluginRouteAvailability;
use App\Traits\HasPluginConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    public function test_core_traffic_trend_controller_is_loaded_without_plugins_copy(): void
    {
        $root = sys_get_temp_dir() . '/xboard-core-plugin-' . bin2hex(random_bytes(8));
        $manager = new class($root) extends PluginManager {
            public function __construct(string $root)
            {
                parent::__construct();
                $this->pluginPath = $root;
            }

            public function loadRoutesForTest(string $code): void
            {
                $this->loadRoutes($code);
            }
        };
        $this->app->instance(PluginManager::class, $manager);

        $code = 'traffic_trend';
        $corePath = $manager->resolvePluginPath($code);
        $this->assertNotNull($corePath);
        $this->assertTrue($manager->isCorePlugin($code));
        $this->assertSame(
            realpath(base_path('plugins-core/TrafficTrend')),
            realpath($corePath)
        );

        try {
            $manager->loadRoutesForTest($code);

            $controllerClass = 'Plugin\\TrafficTrend\\Controllers\\TrafficController';
            $this->assertTrue(class_exists($controllerClass, false));
            $this->assertSame(
                realpath(base_path('plugins-core/TrafficTrend/Controllers/TrafficController.php')),
                realpath((string) (new \ReflectionClass($controllerClass))->getFileName())
            );

            $config = json_decode(File::get($corePath . '/config.json'), true);
            $admin = hash('crc32b', config('app.key'));
            $request = Request::create("https://example.test/api/v2/{$admin}/plugin/getPlugins");
            $availability = new PluginRouteAvailability($this->app['router'], $request);

            $this->assertSame(
                ['traffic' => ['list' => true, 'save' => false, 'delete' => false]],
                $availability->forPages($corePath, $config['admin_crud'])
            );

            Sanctum::actingAs(new User(['is_admin' => true]));
            Plugin::create([
                'code' => $code,
                'name' => $config['name'],
                'version' => $config['version'],
                'type' => $config['type'],
                'is_enabled' => true,
                'config' => '{}',
                'installed_at' => now(),
            ]);

            $items = collect($this->getJson("/api/v2/{$admin}/plugin/getPlugins")->assertOk()->json('data'))
                ->keyBy('code');
            $this->assertTrue($items->has($code));
            $this->assertSame(
                ['traffic' => ['list' => true, 'save' => false, 'delete' => false]],
                $items[$code]['admin_crud_availability']
            );
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_core_traffic_trend_servers_and_daily_filter(): void
    {
        $root = sys_get_temp_dir() . '/xboard-core-plugin-' . bin2hex(random_bytes(8));
        $manager = new class($root) extends PluginManager {
            public function __construct(string $root)
            {
                parent::__construct();
                $this->pluginPath = $root;
            }

            public function loadRoutesForTest(string $code): void
            {
                $this->loadRoutes($code);
            }
        };
        $this->app->instance(PluginManager::class, $manager);

        $code = 'traffic_trend';
        $corePath = $manager->resolvePluginPath($code);
        $this->assertNotNull($corePath);
        $config = json_decode(File::get($corePath . '/config.json'), true);
        $admin = hash('crc32b', config('app.key'));

        try {
            $manager->loadRoutesForTest($code);
            Plugin::create([
                'code' => $code,
                'name' => $config['name'],
                'version' => $config['version'],
                'type' => $config['type'],
                'is_enabled' => true,
                'config' => '{}',
                'installed_at' => now(),
            ]);

            $base = ['type' => 'vless', 'host' => 'example.test', 'port' => 443, 'server_port' => 443, 'rate' => 1];
            $s2 = Server::create(['name' => 'Dup', 'sort' => 2] + $base);
            $s1 = Server::create(['name' => 'JP-01', 'sort' => 1] + $base);
            $sNullA = Server::create(['name' => 'Dup', 'sort' => null] + $base);
            $sNullB = Server::create(['name' => 'Null-Last', 'sort' => null] + $base);

            $today = CarbonImmutable::today(config('app.timezone'));
            $yesterday = $today->subDay();
            $deletedId = 9999;

            StatServer::create([
                'server_id' => $s1->id, 'server_type' => 'vless', 'record_type' => 'd',
                'record_at' => $today->timestamp, 'u' => 100, 'd' => 200,
            ]);
            StatServer::create([
                'server_id' => $s2->id, 'server_type' => 'vless', 'record_type' => 'd',
                'record_at' => $today->timestamp, 'u' => 10, 'd' => 20,
            ]);
            StatServer::create([
                'server_id' => $deletedId, 'server_type' => 'vless', 'record_type' => 'd',
                'record_at' => $yesterday->timestamp, 'u' => 5, 'd' => 15,
            ]);

            Sanctum::actingAs(new User(['is_admin' => false]));
            $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/servers")->assertStatus(403);

            Sanctum::actingAs(new User(['is_admin' => true]));
            $servers = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/servers")
                ->assertOk()
                ->json('data');
            $this->assertSame([
                ['value' => (string) $s1->id, 'label' => 'JP-01'],
                ['value' => (string) $s2->id, 'label' => "Dup (#{$s2->id})"],
                ['value' => (string) $sNullA->id, 'label' => "Dup (#{$sNullA->id})"],
                ['value' => (string) $sNullB->id, 'label' => 'Null-Last'],
                ['value' => (string) $deletedId, 'label' => "#{$deletedId}（已删除）"],
            ], $servers);

            $range = "start_date={$yesterday->toDateString()}&end_date={$today->toDateString()}";
            $filtered = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?{$range}&server_id={$s1->id}")
                ->assertOk()
                ->json();
            $this->assertSame(2, $filtered['total']);
            $this->assertSame(
                ['date' => $today->toDateString(), 'upload' => 100, 'download' => 200, 'total' => 300],
                $filtered['data'][1]
            );
            $this->assertNull($filtered['data'][0]['total']);

            $empty = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?{$range}&server_id={$sNullB->id}")
                ->assertOk()
                ->json();
            $this->assertSame(['data' => [], 'total' => 0], $empty);

            $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?{$range}&server_id=0")
                ->assertStatus(422);
            $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?{$range}&server_id=abc")
                ->assertStatus(422);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_traffic_trend_allows_one_year_and_reset_log_retains_stat_server_one_year(): void
    {
        $root = sys_get_temp_dir() . '/xboard-core-plugin-' . bin2hex(random_bytes(8));
        $manager = new class($root) extends PluginManager {
            public function __construct(string $root)
            {
                parent::__construct();
                $this->pluginPath = $root;
            }

            public function loadRoutesForTest(string $code): void
            {
                $this->loadRoutes($code);
            }
        };
        $this->app->instance(PluginManager::class, $manager);

        $code = 'traffic_trend';
        $corePath = $manager->resolvePluginPath($code);
        $this->assertNotNull($corePath);
        $config = json_decode(File::get($corePath . '/config.json'), true);
        $admin = hash('crc32b', config('app.key'));

        try {
            $manager->loadRoutesForTest($code);
            Plugin::create([
                'code' => $code,
                'name' => $config['name'],
                'version' => $config['version'],
                'type' => $config['type'],
                'is_enabled' => true,
                'config' => '{}',
                'installed_at' => now(),
            ]);

            $server = Server::create([
                'name' => 'US-01', 'sort' => 1, 'type' => 'vless',
                'host' => 'example.test', 'port' => 443, 'server_port' => 443, 'rate' => 1,
            ]);

            $zone = config('app.timezone');
            $today = CarbonImmutable::today($zone);
            $day90 = $today->subDays(89);
            $day180 = $today->subDays(179);
            $earliest = max(
                $today->modify('-1 year'),
                $today->startOfMonth()->subDay()->modify('-1 year')
            )->addDay();
            $expiredServerDay = $earliest->subDays(2);

            foreach ([$day90, $day180, $expiredServerDay] as $date) {
                StatServer::create([
                    'server_id' => $server->id, 'server_type' => 'vless', 'record_type' => 'd',
                    'record_at' => $date->timestamp, 'u' => 10, 'd' => 20,
                ]);
            }

            Sanctum::actingAs(new User(['is_admin' => true]));
            $res90 = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?start_date={$day90->toDateString()}&end_date={$today->toDateString()}&pageSize=500")
                ->assertOk()
                ->json();
            $this->assertSame(90, $res90['total']);
            $this->assertSame(30, $res90['data'][0]['total']);

            $res180 = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?start_date={$day180->toDateString()}&end_date={$today->toDateString()}&pageSize=500")
                ->assertOk()
                ->json();
            $this->assertSame(180, $res180['total']);
            $this->assertSame(30, $res180['data'][0]['total']);

            $tooEarly = $earliest->subDay();
            $resExpired = $this->getJson("/api/v2/{$admin}/plugin/traffic_trend/daily?start_date={$tooEarly->toDateString()}&end_date={$today->toDateString()}")
                ->assertStatus(422)
                ->json('message');
            $this->assertStringContainsString($earliest->toDateString(), (string) $resExpired);
            $this->assertStringContainsString($today->toDateString(), (string) $resExpired);

            $now = time();
            $expiredUserAt = strtotime('-3 month', $now);
            $recentUserAt = strtotime('-1 month', $now);

            DB::table('v2_stat_user')->insert([
                [
                    'user_id' => 1, 'server_rate' => 1, 'u' => 1, 'd' => 2,
                    'record_type' => 'd', 'record_at' => $expiredUserAt, 'created_at' => $now, 'updated_at' => $now,
                ],
                [
                    'user_id' => 1, 'server_rate' => 1, 'u' => 3, 'd' => 4,
                    'record_type' => 'd', 'record_at' => $recentUserAt, 'created_at' => $now, 'updated_at' => $now,
                ],
            ]);
            DB::table('v2_stat_user_server')->insert([
                [
                    'user_id' => 1, 'server_id' => $server->id, 'server_rate' => 1, 'u' => 1, 'd' => 2,
                    'record_type' => 'd', 'record_at' => $expiredUserAt, 'created_at' => $now, 'updated_at' => $now,
                ],
                [
                    'user_id' => 1, 'server_id' => $server->id, 'server_rate' => 1, 'u' => 3, 'd' => 4,
                    'record_type' => 'd', 'record_at' => $recentUserAt, 'created_at' => $now, 'updated_at' => $now,
                ],
            ]);

            $this->artisan('reset:log')->assertExitCode(0);

            $this->assertTrue(StatServer::where('record_at', $day90->timestamp)->exists());
            $this->assertTrue(StatServer::where('record_at', $day180->timestamp)->exists());
            $this->assertFalse(StatServer::where('record_at', $expiredServerDay->timestamp)->exists());

            $this->assertFalse(DB::table('v2_stat_user')->where('record_at', $expiredUserAt)->exists());
            $this->assertTrue(DB::table('v2_stat_user')->where('record_at', $recentUserAt)->exists());

            $this->assertFalse(DB::table('v2_stat_user_server')->where('record_at', $expiredUserAt)->exists());
            $this->assertTrue(DB::table('v2_stat_user_server')->where('record_at', $recentUserAt)->exists());
        } finally {
            File::deleteDirectory($root);
        }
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
