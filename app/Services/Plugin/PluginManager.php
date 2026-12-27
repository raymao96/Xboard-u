<?php

namespace App\Services\Plugin;

use App\Models\Plugin;
use App\Models\PluginInstall;
use App\Support\PackageFiles;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Octane\Contracts\Client;
use RuntimeException;

class PluginManager
{
    protected string $pluginPath;
    protected string $corePluginPath;
    protected array $loadedPlugins = [];
    protected bool $pluginsInitialized = false;
    protected array $configTypesCache = [];

    public function __construct()
    {
        $this->pluginPath = base_path('plugins');
        $this->corePluginPath = base_path('plugins-core');
    }

    /**
     * 获取插件的命名空间
     */
    public function getPluginNamespace(string $pluginCode): string
    {
        return 'Plugin\\' . Str::studly($pluginCode);
    }

    public function resolvePluginPath(string $pluginCode): ?string
    {
        $dirName = $this->directoryName($pluginCode);
        $corePath = PackageFiles::directory($this->corePluginPath, $dirName);
        if (File::isDirectory($corePath)) {
            return $corePath;
        }
        $userPath = PackageFiles::directory($this->pluginPath, $dirName);
        if (File::isDirectory($userPath)) {
            return $userPath;
        }
        return null;
    }

    public function getPluginPath(string $pluginCode): string
    {
        return $this->resolvePluginPath($pluginCode)
            ?? $this->getUserPluginPath($pluginCode);
    }

    public function getUserPluginPath(string $pluginCode): string
    {
        $path = PackageFiles::directory($this->pluginPath, $this->directoryName($pluginCode));
        if (is_dir($path) && (!is_file($path . '/config.json') || is_link($path . '/config.json')
            || (json_decode(File::get($path . '/config.json'), true)['code'] ?? null) !== $pluginCode)) {
            throw new \InvalidArgumentException('Plugin identifier does not match its installed package');
        }
        return $path;
    }

    public function isCorePlugin(string $pluginCode): bool
    {
        return File::isDirectory(PackageFiles::directory($this->corePluginPath, $this->directoryName($pluginCode)));
    }

    private function directoryName(string $code): string
    {
        if (!preg_match('/^[a-z0-9_]+$/D', $code)) {
            throw new \InvalidArgumentException('Invalid plugin code');
        }
        return Str::studly($code);
    }

    public function getPluginPaths(): array
    {
        return [$this->corePluginPath, $this->pluginPath];
    }

    /**
     * 加载插件类
     */
    protected function loadPlugin(string $pluginCode): ?AbstractPlugin
    {
        if (isset($this->loadedPlugins[$pluginCode])) {
            return $this->loadedPlugins[$pluginCode];
        }

        $pluginClass = $this->getPluginNamespace($pluginCode) . '\\Plugin';

        // Resolve core/user precedence before Composer can autoload an older
        // installed copy from plugins/.
        if (!class_exists($pluginClass, false)) {
            $pluginFile = $this->getPluginPath($pluginCode) . '/Plugin.php';
            if (!File::exists($pluginFile)) {
                Log::warning("Plugin class file not found: {$pluginFile}");
                return null;
            }
            require_once $pluginFile;
        }

        if (!class_exists($pluginClass, false)) {
            Log::error("Plugin class not found: {$pluginClass}");
            return null;
        }

        $plugin = new $pluginClass($pluginCode);
        $this->loadedPlugins[$pluginCode] = $plugin;

        return $plugin;
    }

    /**
     * 注册插件的服务提供者
     */
    protected function registerServiceProvider(string $pluginCode): void
    {
        $providerClass = $this->getPluginNamespace($pluginCode) . '\\Providers\\PluginServiceProvider';

        if (class_exists($providerClass)) {
            app()->register($providerClass);
        }
    }

    /**
     * 加载插件的路由
     */
    protected function loadRoutes(string $pluginCode): void
    {
        $routesPath = $this->getPluginPath($pluginCode) . '/routes';
        if (File::exists($routesPath)) {
            $webRouteFile = $routesPath . '/web.php';
            $apiRouteFile = $routesPath . '/api.php';
            if (File::exists($webRouteFile)) {
                Route::middleware('web')
                    ->namespace($this->getPluginNamespace($pluginCode) . '\\Controllers')
                    ->group(function () use ($webRouteFile) {
                        require $webRouteFile;
                    });
            }
            if (File::exists($apiRouteFile)) {
                Route::middleware('api')
                    ->namespace($this->getPluginNamespace($pluginCode) . '\\Controllers')
                    ->group(function () use ($apiRouteFile) {
                        require $apiRouteFile;
                    });
            }
        }
    }

    /**
     * 加载插件的视图
     */
    protected function loadViews(string $pluginCode): void
    {
        $viewsPath = $this->getPluginPath($pluginCode) . '/resources/views';
        if (File::exists($viewsPath)) {
            View::addNamespace(Str::studly($pluginCode), $viewsPath);
            return;
        }
    }

    /**
     * 注册插件命令
     */
    protected function registerPluginCommands(string $pluginCode, AbstractPlugin $pluginInstance): void
    {
        try {
            // 调用插件的命令注册方法
            $pluginInstance->registerCommands();
        } catch (\Exception $e) {
            Log::error("Failed to register commands for plugin '{$pluginCode}': " . $e->getMessage());
        }
    }

    /** The parent owns this lock until the CLI worker and local runtime switch finish. */
    private function change(string $code, string $action, Closure $operation): bool
    {
        $lock = Cache::lock('plugin:lifecycle:' . $this->directoryName($code), 120);
        if (!$lock->get()) {
            throw new RuntimeException('插件正在处理其他操作，请稍后重试');
        }
        try {
            $attempt = PluginInstall::find($code);
            if ($attempt && !$attempt->allows($action)) {
                throw new RuntimeException('插件安装未完成，请先继续安装');
            }
            if (!in_array($action, ['upload', 'update'], true)
                && Plugin::where('code', $code)->whereNotNull('pending_upgrade')->exists()) {
                throw new RuntimeException('插件升级未完成，请先继续升级');
            }
            return $operation($attempt);
        } finally {
            $lock->release();
        }
    }

    /**
     * Installations are visible only after the worker committed and the local
     * runtime accepted the reload. Retrying that last step must not call install() twice.
     */
    public function install(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'install', function (?PluginInstall $attempt) use ($pluginCode) {
            $path = $this->getPluginPath($pluginCode);
            $config = $this->installConfig($pluginCode);
            $attempt ??= new PluginInstall(['code' => $pluginCode]);
            $registered = Plugin::where('code', $pluginCode)->first();
            if ($registered && (!$attempt->exists || $attempt->ticket !== null)) {
                throw new RuntimeException('Plugin already installed');
            }

            $hash = PluginRuntime::fingerprint($path);
            if (!$registered) {
                $this->migrations($pluginCode)->validateInstallation($path, $attempt);
                $attempt->package_hash = $hash;
                $attempt->ticket = (string) Str::uuid();
                $attempt->saveOrFail();
                $this->runInstaller($attempt, $config);
                $registered = Plugin::where('code', $pluginCode)->first();
                $attempt->refresh();
            }

            if (!$registered || $registered->is_enabled || $registered->version !== $config['version']
                || $attempt->ticket !== null || $attempt->package_hash !== $hash) {
                throw new RuntimeException('无法确认插件安装结果，请核对插件文件和面板日志');
            }
            try {
                PluginRuntime::reload($path);
            } catch (\Throwable $e) {
                report($e);
                throw new RuntimeException('初始化已完成，重载失败。请检查服务后再次点击安装，无需重复初始化', 0, $e);
            }
            Cache::forget("plugin_config_{$pluginCode}");
            $attempt->delete();

            return true;
        });
    }

    private function installConfig(string $code): array
    {
        $configFile = $this->getPluginPath($code) . '/config.json';
        if (!File::exists($configFile)) {
            throw new RuntimeException('Plugin config file not found');
        }
        $config = json_decode(File::get($configFile), true);
        if (!is_array($config) || !$this->validateConfig($config) || $config['code'] !== $code) {
            throw new RuntimeException('Invalid plugin config');
        }
        if (!$this->checkDependencies($config['require'] ?? [])) {
            throw new RuntimeException('Dependencies not satisfied');
        }

        return $config;
    }

    protected function runInstaller(PluginInstall $attempt, array $config): void
    {
        // Keep the panel's own initial CLI setup independent of a second PHP
        // process: the setup command may still be configuring its connection.
        if (PHP_SAPI === 'cli' && !app()->bound(Client::class) && $this->isCorePlugin($attempt->code)
            && !class_exists($this->getPluginNamespace($attempt->code) . '\\Plugin', false)) {
            $this->commitInstall($attempt, $config);
            return;
        }
        if (!PluginRuntime::execute(PluginRuntime::php(), 'plugin:apply-install', $attempt->code, $attempt->ticket)) {
            throw new RuntimeException('插件安装未完成，请检查面板日志后重试安装。已执行的迁移将保留');
        }
    }

    /** Only the short-lived CLI process executes a user package's PHP during installation. */
    public function applyInstall(string $code, string $ticket): void
    {
        $attempt = PluginInstall::findOrFail($code);
        if (PHP_SAPI !== 'cli' || $attempt->ticket !== $ticket || Plugin::where('code', $code)->exists()
            || $attempt->package_hash !== PluginRuntime::fingerprint($this->getPluginPath($code))
            || class_exists($this->getPluginNamespace($code) . '\\Plugin', false)) {
            throw new RuntimeException('插件安装任务已失效或未在独立进程中运行');
        }
        $this->commitInstall($attempt, $this->installConfig($code));
    }

    protected function commitInstall(PluginInstall $attempt, array $config): void
    {
        $code = $attempt->code;
        $migrationNames = $this->migrations($code)->install($attempt);

        // DDL has its own durable record. Roll back registration and transactional
        // initialization together, retaining the migration receipts on failure.
        DB::transaction(function () use ($attempt, $code, $config, $migrationNames) {
            $plugin = $this->loadPlugin($code);
            if (!$plugin) {
                throw new RuntimeException('无法加载待安装的插件');
            }
            Plugin::create([
                'code' => $code,
                'name' => $config['name'],
                'version' => $config['version'],
                'type' => $config['type'] ?? Plugin::TYPE_FEATURE,
                'is_enabled' => false,
                'config' => json_encode($this->extractDefaultConfig($config)),
                'installed_at' => now(),
                'migration_names' => $migrationNames,
            ]);
            $plugin->install();
            $this->publishAssets($code);
            $attempt->ticket = null;
            $attempt->saveOrFail();
        });
    }

    /**
     * 提取插件默认配置
     */
    protected function extractDefaultConfig(array $config): array
    {
        $defaultValues = [];
        if (isset($config['config']) && is_array($config['config'])) {
            foreach ($config['config'] as $key => $item) {
                if (is_array($item)) {
                    $defaultValues[$key] = $item['default'] ?? null;
                } else {
                    $defaultValues[$key] = $item;
                }
            }
        }
        return $defaultValues;
    }

    private function migrations(string $code): PluginMigrations
    {
        return new PluginMigrations($code, $this->getPluginPath($code), $this->getPluginPaths());
    }

    /**
     * 发布插件资源
     */
    protected function publishAssets(string $pluginCode): void
    {
        $assetsPath = $this->getPluginPath($pluginCode) . '/resources/assets';
        if (File::exists($assetsPath)) {
            PackageFiles::replace($assetsPath, PackageFiles::directory(public_path('plugins'), $pluginCode), true);
        }
    }

    /**
     * 验证配置文件
     */
    protected function validateConfig(array $config): bool
    {
        $requiredFields = [
            'name',
            'code',
            'version',
            'description',
            'author'
        ];

        foreach ($requiredFields as $field) {
            if (!isset($config[$field]) || empty($config[$field])) {
                return false;
            }
        }

        // 验证插件代码格式
        if (!preg_match('/^[a-z0-9_]+$/', $config['code'])) {
            return false;
        }

        // 验证版本号格式
        if (!preg_match('/^\d+\.\d+\.\d+$/', $config['version'])) {
            return false;
        }

        // 验证插件类型
        if (isset($config['type'])) {
            $validTypes = ['feature', 'payment'];
            if (!in_array($config['type'], $validTypes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 启用插件
     */
    public function enable(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'enable', function () use ($pluginCode) {
            if (!Plugin::where('code', $pluginCode)->exists()) {
                throw new RuntimeException('Plugin not installed');
            }
            return $this->activate($pluginCode);
        });
    }

    private function activate(string $pluginCode, bool $publish = true): bool
    {
        $plugin = $this->loadPlugin($pluginCode);

        if (!$plugin) {
            throw new \Exception('Plugin not found: ' . $pluginCode);
        }

        // 获取插件配置
        $dbPlugin = Plugin::query()
            ->where('code', $pluginCode)
            ->first();

        if ($dbPlugin && !empty($dbPlugin->config)) {
            $values = json_decode($dbPlugin->config, true) ?: [];
            $values = $this->castConfigValuesByType($pluginCode, $values);
            $plugin->setConfig($values);
        }

        // 注册服务提供者
        $this->registerServiceProvider($pluginCode);

        // 加载路由
        $this->loadRoutes($pluginCode);

        // 加载视图
        $this->loadViews($pluginCode);

        // The upgrade coordinator publishes only after the new code has booted.
        if ($publish) {
            Plugin::where('code', $pluginCode)->update(['is_enabled' => true, 'updated_at' => now()]);
        }
        // 初始化插件
        $plugin->boot();

        return true;
    }

    /**
     * 禁用插件
     */
    public function disable(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'disable', fn () => $this->deactivate($pluginCode));
    }

    private function deactivate(string $pluginCode): bool
    {
        $plugin = $this->loadPlugin($pluginCode);
        if (!$plugin) {
            throw new \Exception('Plugin not found');
        }

        Plugin::query()
            ->where('code', $pluginCode)
            ->update([
                'is_enabled' => false,
                'updated_at' => now(),
            ]);

        Cache::forget("plugin_config_{$pluginCode}");
        $plugin->cleanup();

        return true;
    }

    /**
     * 卸载插件
     */
    public function uninstall(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'uninstall', fn () => $this->removeInstallation($pluginCode));
    }

    private function removeInstallation(string $pluginCode): bool
    {
        $record = Plugin::where('code', $pluginCode)->firstOrFail();
        if ($record->is_enabled) {
            $this->deactivate($pluginCode);
        }
        $this->migrations($pluginCode)->revert($record);
        $record->delete();
        Cache::forget("plugin_config_{$pluginCode}");

        return true;
    }

    /**
     * 删除插件
     *
     * @param string $pluginCode
     * @return bool
     * @throws \Exception
     */
    public function delete(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'delete', fn ($attempt) => $this->deleteFiles($pluginCode, $attempt));
    }

    private function deleteFiles(string $pluginCode, ?PluginInstall $attempt): bool
    {
        if ($this->isCorePlugin($pluginCode)) {
            throw new \Exception('核心插件不允许删除');
        }
        if (Plugin::where('code', $pluginCode)->exists()) {
            throw new RuntimeException('请先卸载插件后再删除文件');
        }

        $pluginPath = $this->getUserPluginPath($pluginCode);
        if (!File::exists($pluginPath)) {
            throw new \Exception('插件不存在');
        }

        File::deleteDirectory($pluginPath);
        $attempt?->delete();

        return true;
    }

    /**
     * 检查依赖关系
     */
    protected function checkDependencies(array $requires): bool
    {
        foreach ($requires as $package => $version) {
            if ($package === 'xboard') {
                // 检查xboard版本
                // 实现版本比较逻辑
            }
        }
        return true;
    }

    /**
     * 升级插件
     *
     * @param string $pluginCode
     * @return bool
     * @throws \Exception
     */
    public function update(string $pluginCode): bool
    {
        return $this->change($pluginCode, 'update', function () use ($pluginCode) {
            $plugin = Plugin::where('code', $pluginCode)->firstOrFail();
            return $this->upgrade($plugin);
        });
    }

    private function upgrade(Plugin $plugin, ?string $source = null): bool
    {
        $code = $plugin->code;
        $path = $this->getPluginPath($code);
        $manifest = json_decode(File::get(($source ?? $path) . '/config.json'), true);
        if (!is_array($manifest) || !$this->validateConfig($manifest) || $manifest['code'] !== $code) {
            throw new RuntimeException('插件升级配置无效');
        }
        $upgrade = new PluginUpgrade($plugin, $path, $this->migrations($code));
        $upgrade->run($manifest['version'], $source, fn () => $this->deactivate($code));

        return true;
    }

    /** Called only by the short-lived CLI command after the old package was disabled. */
    public function applyUpgrade(string $code, string $ticket): void
    {
        $plugin = Plugin::where('code', $code)->firstOrFail();
        $worker = new PluginUpgrade($plugin, $this->getPluginPath($code), $this->migrations($code));
        $worker->apply($ticket, function (string $from, string $to) use ($code, $plugin) {
            $instance = $this->loadPlugin($code);
            if (!$instance) {
                throw new RuntimeException('无法加载新版插件');
            }
            if ($plugin->config) {
                $values = json_decode($plugin->config, true) ?: [];
                $instance->setConfig($this->castConfigValuesByType($code, $values));
            }
            $instance->update($from, $to);
        }, fn () => $this->activate($code, publish: false));
    }

    /**
     * 上传插件
     *
     * @param \Illuminate\Http\UploadedFile $file
     * @return bool
     * @throws \Exception
     */
    public function upload($file): bool
    {
        return $this->uploadWithCode($file) !== null;
    }

    /** Return the code from the validated manifest, without opening the ZIP twice. */
    public function uploadWithCode($file): ?string
    {
        $tmpPath = storage_path('tmp/plugins');
        if (!File::exists($tmpPath)) {
            File::makeDirectory($tmpPath, 0755, true);
        }

        $extractPath = $tmpPath . '/' . uniqid();
        $zip = new \ZipArchive();

        if ($zip->open($file->path()) !== true) {
            throw new \Exception('无法打开插件包文件');
        }

        try {
            PackageFiles::extract($zip, $extractPath);
            return $this->installUploadedFiles($extractPath);
        } finally {
            if (is_dir($extractPath)) {
                File::deleteDirectory($extractPath);
            }
        }
    }

    private function installUploadedFiles(string $extractPath): ?string
    {

        $configFile = File::glob($extractPath . '/*/config.json');
        if (empty($configFile)) {
            $configFile = File::glob($extractPath . '/config.json');
        }

        if (empty($configFile)) {
            File::deleteDirectory($extractPath);
            throw new \Exception('插件包格式错误：缺少配置文件');
        }

        $pluginPath = dirname(reset($configFile));
        $config = json_decode(File::get($pluginPath . '/config.json'), true);

        if (!is_array($config) || !$this->validateConfig($config) || $this->isCorePlugin($config['code'])) {
            throw new \Exception('插件配置文件格式错误');
        }

        $code = $config['code'];
        $this->change($code, 'upload', function (?PluginInstall $attempt) use ($code, $config, $pluginPath) {
            $target = $this->getUserPluginPath($code);
            $installed = Plugin::where('code', $code)->first();
            if (is_dir($target) && !$installed?->pending_upgrade) {
                $old = json_decode(File::get($target . '/config.json'), true)['version'] ?? null;
                if (!$old || version_compare($config['version'], $old, '<=')) {
                    throw new RuntimeException('上传插件版本不高于已安装版本，无法升级');
                }
            }
            if ($installed) {
                return $this->upgrade($installed, $pluginPath);
            }
            if ($attempt) {
                $this->migrations($code)->validateInstallation($pluginPath, $attempt);
            }
            PackageFiles::replace($pluginPath, $target);
            return true;
        });

        return $code;
    }

    /**
     * Initializes all enabled plugins from the database.
     * This method ensures that plugins are loaded, and their routes, views,
     * and service providers are registered only once per request cycle.
     */
    public function initializeEnabledPlugins(): void
    {
        if ($this->pluginsInitialized) {
            return;
        }

        $enabledPlugins = Plugin::where('is_enabled', true)->get();

        foreach ($enabledPlugins as $dbPlugin) {
            try {
                $pluginCode = $dbPlugin->code;

                $pluginInstance = $this->loadPlugin($pluginCode);
                if (!$pluginInstance) {
                    continue;
                }

                if (!empty($dbPlugin->config)) {
                    $values = json_decode($dbPlugin->config, true) ?: [];
                    $values = $this->castConfigValuesByType($pluginCode, $values);
                    $pluginInstance->setConfig($values);
                }

                $this->registerServiceProvider($pluginCode);
                $this->loadRoutes($pluginCode);
                $this->loadViews($pluginCode);
                $this->registerPluginCommands($pluginCode, $pluginInstance);

                $pluginInstance->boot();

            } catch (\Exception $e) {
                Log::error("Failed to initialize plugin '{$dbPlugin->code}': " . $e->getMessage());
            }
        }

        $this->pluginsInitialized = true;
    }

    /**
     * Register scheduled tasks for all enabled plugins.
     * Called from Console Kernel. Only loads main plugin class and config for scheduling.
     * Avoids full HTTP/plugin boot overhead.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     */
    public function registerPluginSchedules(Schedule $schedule): void
    {
        Plugin::where('is_enabled', true)
            ->get()
            ->each(function ($dbPlugin) use ($schedule) {
                try {
                    $pluginInstance = $this->loadPlugin($dbPlugin->code);
                    if (!$pluginInstance) {
                        return;
                    }
                    if (!empty($dbPlugin->config)) {
                        $values = json_decode($dbPlugin->config, true) ?: [];
                        $values = $this->castConfigValuesByType($dbPlugin->code, $values);
                        $pluginInstance->setConfig($values);
                    }
                    $pluginInstance->schedule($schedule);

                } catch (\Exception $e) {
                    Log::error("Failed to register schedule for plugin '{$dbPlugin->code}': " . $e->getMessage());
                }
            });
    }

    /**
     * Get all enabled plugin instances.
     *
     * This method ensures that all enabled plugins are initialized and then returns them.
     * It's the central point for accessing active plugins.
     *
     * @return array<AbstractPlugin>
     */
    public function getEnabledPlugins(): array
    {
        $this->initializeEnabledPlugins();

        $enabledPluginCodes = Plugin::where('is_enabled', true)
            ->pluck('code')
            ->all();

        return array_intersect_key($this->loadedPlugins, array_flip($enabledPluginCodes));
    }

    /**
     * Get enabled plugins by type
     */
    public function getEnabledPluginsByType(string $type): array
    {
        $this->initializeEnabledPlugins();

        $enabledPluginCodes = Plugin::where('is_enabled', true)
            ->byType($type)
            ->pluck('code')
            ->all();

        return array_intersect_key($this->loadedPlugins, array_flip($enabledPluginCodes));
    }

    /**
     * Get enabled payment plugins
     */
    public function getEnabledPaymentPlugins(): array
    {
        return $this->getEnabledPluginsByType('payment');
    }

    /**
     * install default plugins
     */
    public static function installDefaultPlugins(): void
    {
        $pluginManager = app(self::class);
        $coreDir = base_path('plugins-core');

        if (!File::isDirectory($coreDir)) {
            return;
        }

        foreach (File::directories($coreDir) as $directory) {
            $configFile = $directory . '/config.json';
            if (!File::exists($configFile)) {
                continue;
            }
            $config = json_decode(File::get($configFile), true);
            $code = $config['code'] ?? null;
            if (!$code) {
                continue;
            }
            if (!Plugin::where('code', $code)->exists()) {
                $pluginManager->install($code);
                $pluginManager->enable($code);
                Log::info("Installed and enabled core plugin: {$code}");
            }
        }
    }

    /**
     * 根据 config.json 的类型信息对配置值进行类型转换（仅处理 type=json 键）。
     */
    protected function castConfigValuesByType(string $pluginCode, array $values): array
    {
        $types = $this->getConfigTypes($pluginCode);
        foreach ($values as $key => $value) {
            $type = $types[$key] ?? null;

            if ($type === 'json') {
                if (is_array($value)) {
                    continue;
                }
                
                if (is_string($value) && $value !== '') {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $values[$key] = $decoded;
                    }
                }
            }
        }
        return $values;
    }

    /**
     * 读取并缓存插件 config.json 中的键类型映射。
     */
    protected function getConfigTypes(string $pluginCode): array
    {
        if (isset($this->configTypesCache[$pluginCode])) {
            return $this->configTypesCache[$pluginCode];
        }
        $types = [];
        $configFile = $this->getPluginPath($pluginCode) . '/config.json';
        if (File::exists($configFile)) {
            $config = json_decode(File::get($configFile), true);
            $fields = is_array($config['config'] ?? null) ? $config['config'] : [];
            foreach ($fields as $key => $meta) {
                $types[$key] = is_array($meta) ? ($meta['type'] ?? 'string') : 'string';
            }
        }
        $this->configTypesCache[$pluginCode] = $types;
        return $types;
    }
}
