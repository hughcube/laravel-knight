<?php

use Composer\Autoload\ClassLoader;
use HughCube\Laravel\Knight\OPcache\OPcache;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use PhpParser\ParserFactory;

$basePath = getcwd();
$preloadFile = getenv('OUTPUT_PATH') ?: $basePath.'/preload.php';
$skipBootstrap = '1' === getenv('SKIP_BOOTSTRAP');

// 1. 默认预加载配置定义（开箱即用，覆盖高频核心组件与业务应用）
$defaultConfig = [
    /**
     * 需显式预加载的命名空间白名单
     */
    'include_namespaces' => [
        // 业务应用与核心工具套件
        'App\\',
        'HughCube\\',
        'Laravel\\Octane\\',

        // Laravel 核心基础契约与容器
        'Illuminate\\Contracts\\',
        'Illuminate\\Container\\',
        'Illuminate\\Foundation\\',
        'Illuminate\\Support\\',
        'Illuminate\\Pipeline\\',

        // HTTP / 路由 / 鉴权 / 表单校验 / 国际化
        'Illuminate\\Routing\\',
        'Illuminate\\Http\\',
        'Illuminate\\Auth\\',
        'Illuminate\\Validation\\',
        'Illuminate\\Translation\\',

        // 数据库与缓存 (Database 涵盖 Manager, Connection, Grammars, Eloquent, Query)
        'Illuminate\\Database\\',
        'Illuminate\\Cache\\',

        // 事件 / 异步与任务调度 / 日志
        'Illuminate\\Events\\',
        'Illuminate\\Bus\\',
        'Illuminate\\Queue\\',
        'Illuminate\\Log\\',

        // 高频核心第三方组件
        'Carbon\\',
        'Psr\\',
        'Symfony\\Component\\HttpFoundation\\',
        'Laravel\\SerializableClosure\\',
    ],

    /**
     * 需额外显式预加载的具体类名清单
     */
    'include_classes' => [],

    /**
     * 严禁常驻共享内存的命名空间黑名单（开发、测试、调试与迁移）
     */
    'exclude_namespaces' => [
        'Tests\\',
        'PHPUnit\\',
        'Mockery\\',
        'Faker\\',
        'Spatie\\LaravelIgnition\\',
        'Spatie\\Ignition\\',
        'Symfony\\Component\\VarDumper\\',
        'Laravel\\Telescope\\',
        'Clockwork\\',
        'Illuminate\\Testing\\',
        'Database\\Migrations\\',
        'Database\\Seeders\\',
        'Barryvdh\\LaravelIdeHelper\\',
        'Laravel\\Sail\\',
        'Laravel\\Pail\\',
        'NunoMaduro\\Collision\\',
    ],

    /**
     * 排除的具体类/接口/Trait 黑名单
     */
    'exclude_classes' => [],
];

// 2. 加载项目自定义配置（若根目录存在 preload-config.php）
$configFile = $basePath.'/preload-config.php';
$userConfig = [];
if (is_file($configFile)) {
    $loaded = require $configFile;
    if (is_array($loaded)) {
        $userConfig = $loaded;
        echo 'Loaded custom preload config from: '.$configFile, PHP_EOL;
    }
}

// 合并配置：支持用户配置自定义扩展或排除
$config = [
    'include_namespaces' => array_values(array_unique(array_merge(
        $defaultConfig['include_namespaces'],
        $userConfig['include_namespaces'] ?? []
    ))),
    'include_classes' => array_values(array_unique(array_merge(
        $defaultConfig['include_classes'],
        $userConfig['include_classes'] ?? []
    ))),
    'exclude_namespaces' => array_values(array_unique(array_merge(
        $defaultConfig['exclude_namespaces'],
        $userConfig['exclude_namespaces'] ?? []
    ))),
    'exclude_classes' => array_values(array_unique(array_merge(
        $defaultConfig['exclude_classes'],
        $userConfig['exclude_classes'] ?? []
    ))),
];

// 记录初始系统类，后续用于 diff 提取新声明类
$initialClasses = array_merge(
    get_declared_classes(),
    get_declared_interfaces(),
    get_declared_traits()
);

// 3. 模拟标准环境上下文，避免引导过程因缺失请求环境产生副作用
call_user_func(function () {
    $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
});

// 4. 引导 Laravel 基础应用 (Bootstrap Application)
call_user_func(function () use ($basePath, $skipBootstrap) {
    if ($skipBootstrap) {
        echo 'Skipping Laravel application bootstrap...', PHP_EOL;
        return;
    }

    echo 'Bootstrapping Laravel application...', PHP_EOL;

    $indexFile = $basePath.'/public/index.php';
    if (!is_file($indexFile)) {
        $indexFile = $basePath.'/index.php';
    }

    if (is_file($indexFile)) {
        ob_start();
        require $indexFile;
        ob_clean();
        echo 'Application bootstrapped successfully.', PHP_EOL;
    } else {
        fwrite(STDERR, 'Warning: index.php not found, skipping bootstrap.'.PHP_EOL);
    }
});

// 动态追加当前应用的主命名空间（若应用自定义了非 App 命名空间）
$app = class_exists(Container::class) ? Container::getInstance() : null;
if ($app && method_exists($app, 'getNamespace')) {
    try {
        $appNamespace = $app->getNamespace();
        if (!empty($appNamespace) && !in_array($appNamespace, $config['include_namespaces'], true)) {
            $config['include_namespaces'][] = $appNamespace;
        }
    } catch (Throwable $e) {
    }
}

// 5. 深度安全发现与类预热 (Deep Safe Discovery & Class Warmup)
echo 'Discovering routes, middlewares, and application classes...', PHP_EOL;

$discoveredClasses = [];

// 5.1 遍历已注册路由及其关联控制器与中间件
if ($app && $app->bound('router')) {
    try {
        $routes = $app->make('router')->getRoutes();
        foreach ($routes as $route) {
            $action = $route->getActionName();
            if ($action && false === strpos($action, '@') && $action !== 'Closure') {
                $discoveredClasses[] = $action;
            } elseif ($action && false !== strpos($action, '@')) {
                [$ctrl] = explode('@', $action);
                $discoveredClasses[] = $ctrl;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && false === strpos($middleware, ':')) {
                    $discoveredClasses[] = $middleware;
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Warning during route discovery: '.$e->getMessage().PHP_EOL);
    }
}

// 5.2 从 Composer ClassMap 安全扫描业务命名空间与白名单核心库
$loaders = ClassLoader::getRegisteredLoaders();
$loader = reset($loaders);
$classMap = $loader ? $loader->getClassMap() : [];

$loadedCount = 0;
foreach ($classMap as $class => $file) {
    if (!is_file($file)) {
        continue;
    }

    // 检查黑名单
    foreach ($config['exclude_namespaces'] as $bl) {
        if (0 === strpos($class, $bl)) {
            continue 2;
        }
    }

    // 检查白名单命中
    $shouldLoad = in_array($class, $config['include_classes'], true);
    if (!$shouldLoad) {
        foreach ($config['include_namespaces'] as $ns) {
            if (0 === strpos($class, $ns)) {
                $shouldLoad = true;
                break;
            }
        }
    }

    if ($shouldLoad) {
        try {
            if (class_exists($class, true) || interface_exists($class, true) || trait_exists($class, true)) {
                $loadedCount++;
            }
        } catch (Throwable $e) {
            // 忽略单一类解析异常，保障整体收集进程不受单点故障影响
        }
    }
}

// 5.3 预加载路由提取的控制器与动作类
foreach ($discoveredClasses as $class) {
    try {
        if (class_exists($class, true) || interface_exists($class, true) || trait_exists($class, true)) {
            $loadedCount++;
        }
    } catch (Throwable $e) {
    }
}

// 5.4 兼容支持 WITH_REMOTE_SCRIPTS 远程运行期热点脚本提取
if ('1' === getenv('WITH_REMOTE_SCRIPTS')) {
    echo 'Loading remote scripts...', PHP_EOL;
    try {
        $opcache = OPcache::i();
        $remoteScripts = $opcache->getRemoteScripts();
        if (!empty($remoteScripts) && class_exists(ParserFactory::class)) {
            $parser = (new ParserFactory())->createForNewestSupportedVersion();
            foreach ($remoteScripts as $script) {
                $file = function_exists('base_path') ? base_path($script) : $basePath.'/'.$script;
                if (!is_file($file)) {
                    continue;
                }
                $content = @file_get_contents($file);
                if (empty($content)) {
                    continue;
                }
                $stmts = $parser->parse($content);
                if ($stmts) {
                    $remoteClasses = $opcache->getPHPParserStmtClasses($stmts);
                    foreach ($remoteClasses as $rc) {
                        try {
                            if (class_exists($rc, true) || interface_exists($rc, true) || trait_exists($rc, true)) {
                                $loadedCount++;
                            }
                        } catch (Throwable $e) {
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Warning: Failed to fetch or parse remote scripts: '.$e->getMessage().PHP_EOL);
    }
}

echo sprintf('  Successfully scanned and loaded %d classes/interfaces/traits.', $loadedCount), PHP_EOL;

// 6. 过滤与拓扑排序 (Filtering & Topological Sorting)
$loads = Collection::empty()
    ->merge(get_declared_classes())
    ->merge(get_declared_interfaces())
    ->merge(get_declared_traits())
    // 剔除初始系统类
    ->diff($initialClasses)
    // 剔除用户显式排除类
    ->diff($config['exclude_classes'])
    // 安全过滤器
    ->filter(function ($class) use ($config) {
        // 排除全局无命名空间别名类
        if (strripos($class, '\\') <= 0) {
            return false;
        }
        // 排除 PhpParser 语法分析器自身类
        if (0 === strpos($class, 'PhpParser\\')) {
            return false;
        }
        // 排除黑名单命名空间
        foreach ($config['exclude_namespaces'] as $bl) {
            if (0 === strpos($class, $bl)) {
                return false;
            }
        }
        return true;
    })
    ->values()
    ->map(function ($class) use ($basePath) {
        $reflection = new ReflectionClass($class);
        $file = $reflection->getFileName();
        $basePrefix = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR;
        $relativeFile = $file ? str_replace($basePrefix, '', $file) : 'unknown';

        return [
            'class'        => $class,
            'file'         => $relativeFile,
            'is_interface' => $reflection->isInterface(),
            'is_trait'     => $reflection->isTrait(),
        ];
    })
    // 严格按 Interface (1) -> Trait (2) -> Class (3) 拓扑排序，确保继承关系绝对安全
    ->sort(function ($a, $b) {
        $getPriority = function ($item) {
            if ($item['is_interface']) {
                return 1;
            } elseif ($item['is_trait']) {
                return 2;
            }
            return 3;
        };
        return $getPriority($a) <=> $getPriority($b);
    })
    ->values();

// 统计
$stats = [
    'interfaces' => $loads->filter(fn ($i) => $i['is_interface'])->count(),
    'traits'     => $loads->filter(fn ($i) => $i['is_trait'])->count(),
    'classes'    => $loads->filter(fn ($i) => !$i['is_interface'] && !$i['is_trait'])->count(),
];

echo sprintf('Collected %d items: %d interfaces, %d traits, %d classes', $loads->count(), $stats['interfaces'], $stats['traits'], $stats['classes']), PHP_EOL;

// 7. 生成 preload.php 文件
$contents = "<?php\n";
$contents .= "/**\n";
$contents .= " * OPcache Preload File (Optimized)\n";
$contents .= ' * Generated at: '.date('Y-m-d H:i:s')."\n";
$contents .= ' * Total items: '.$loads->count()."\n";
$contents .= ' *   - Interfaces: '.$stats['interfaces']."\n";
$contents .= ' *   - Traits: '.$stats['traits']."\n";
$contents .= ' *   - Classes: '.$stats['classes']."\n";
$contents .= " */\n\n";
$contents .= "require_once __DIR__.'/vendor/autoload.php';\n\n";

// 生成预加载语句
foreach ($loads as $item) {
    $class = $item['class'];
    if ($item['is_interface']) {
        $contents .= "interface_exists('{$class}', true);\n";
    } elseif ($item['is_trait']) {
        $contents .= "trait_exists('{$class}', true);\n";
    } else {
        $contents .= "class_exists('{$class}', true);\n";
    }
}

if (file_put_contents($preloadFile, $contents) <= 0) {
    throw new Exception('Unable to write preload file: '.$preloadFile);
}

echo sprintf('Preload file created: %s', $preloadFile), PHP_EOL;
echo sprintf('Total preloaded items: %d', $loads->count()), PHP_EOL;
echo PHP_EOL;
echo 'To use this preload file, add the following to your php.ini:', PHP_EOL;
echo sprintf('  opcache.preload=%s', $preloadFile), PHP_EOL;
