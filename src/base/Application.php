<?php

namespace Wind\Base;

use DI\ContainerBuilder;
use Wind\Base\Event\SystemError;
use Psr\EventDispatcher\EventDispatcherInterface;
use Revolt\EventLoop;
use Wind\Annotation\Collectable;
use Wind\Annotation\Scanner;
use Workerman\Worker;

/**
 * 应用程序
 *
 * 应用程序为进程内全局只有一个
 *
 * @package Wind\Base
 *
 * @property Worker[] $workers
 */
class Application
{

    public readonly \DI\Container $container;

    public readonly Config $config;

    /**
     * The Framework Start Timestamp
     */
    public readonly int $startTimestamp;

    /**
     * @var Application
     */
    private static $instance;

    /**
     * @var Worker[]
     */
    private $workers = [];
    private $components = [];

    /**
     * @return Application
     */
    public static function getInstance()
    {
        return self::$instance;
    }

    /**
     * Dispatch and display error
     *
     * @param string|\Throwable $error
     */
    private function dispatchError($error)
    {
        try {
            $eventDispatcher = $this->container->get(EventDispatcherInterface::class);
            $eventDispatcher->dispatch(new SystemError($error));
        } catch (\Throwable $e) {
            echo fmtException($e, config('max_stack_trace'));
        }

        if ($error instanceof \Throwable) {
            echo fmtException($error, config('max_stack_trace'));
        }
    }

    /**
     * Start the wind framework application
     *
     * @param string $mode 'server' or 'console'
     */
    public static function start($mode='server')
    {
        if (PHP_VERSION_ID < 80100) {
            echo "Error: Wind framework require PHP version >= 8.1.0.\n";
            exit(1);
        }

        define('WIND_MODE', $mode);

        if (self::$instance !== null) return;

        self::$instance = new Application();
        self::$instance->initEnv();
        self::$instance->initErrorHandlers();
        self::$instance->initAnnotation();
        self::$instance->setComponents();

        if (WIND_MODE == 'server') {
			try {
				self::$instance->runServers();
				Worker::$eventLoopClass = Revolt::class;
				Worker::runAll();
			} catch (\Throwable $e) {
				echo $e;
				exit(1);
			}
        }
    }

    public function __construct()
    {
        //Config
        $this->config = new Config();

        //Container
        $builder = new ContainerBuilder();
        $builder->useAttributes(false);

        if ($this->config->exists('definitions')) {
            $builder->addDefinitions($this->config->get('definitions'));
        }

        $container = $builder->build();
        $container->set(Config::class, $this->config);
        $this->container = $container;
    }

    private function initEnv()
    {
        $timezone = $this->config->get('default_timezone');
        if ($timezone) {
            date_default_timezone_set($timezone);
        }

        $this->startTimestamp = time();
    }

    private function initErrorHandlers()
    {
        //Error handlers
        $friendlyErrorType = function ($type) {
            return match ($type) {
                E_ERROR => 'E_ERROR',
                E_WARNING => 'E_WARNING',
                E_PARSE => 'E_PARSE',
                E_NOTICE => 'E_NOTICE',
                E_CORE_ERROR => 'E_CORE_ERROR',
                E_CORE_WARNING => 'E_CORE_WARNING',
                E_COMPILE_ERROR => 'E_COMPILE_ERROR',
                E_COMPILE_WARNING => 'E_COMPILE_WARNING',
                E_USER_ERROR => 'E_USER_ERROR',
                E_USER_WARNING => 'E_USER_WARNING',
                E_USER_NOTICE => 'E_USER_NOTICE',
                E_STRICT => 'E_STRICT',
                E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
                E_DEPRECATED => 'E_DEPRECATED',
                E_USER_DEPRECATED => 'E_USER_DEPRECATED',
                default => ''
            };
        };

        $dispatchError = $this->dispatchError(...);

        set_error_handler(static function ($errno, $errstr, $errfile, $errline) use ($friendlyErrorType, $dispatchError) {
            if (!(error_reporting() & $errno)) {
                // This error code is not included in error_reporting, so let it fall
                // through to the standard PHP error handler
                return false;
            }

            $errName = $friendlyErrorType($errno);
            $error = "$errName: $errstr in $errfile:$errline";
            $dispatchError($error);
            return false;
        }, E_ALL ^ E_NOTICE | E_STRICT);

        set_exception_handler($this->dispatchError(...));

        register_shutdown_function(static function () use ($friendlyErrorType, $dispatchError) {
            $error = error_get_last();
            //过滤掉会被 set_error_handler 捕获到错误
            if ($error && !(error_reporting() & $error['type']) && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_COMPILE_WARNING | E_STRICT))) {
                $errName = $friendlyErrorType($error['type']);
                $error = "$errName: {$error['message']} in {$error['file']}:{$error['line']}";
                $dispatchError($error);
            }
        });
    }

    private function initAnnotation()
    {
        $map = $this->config->get('annotation.scan_ns_paths');
        if ($map) {
            $scanner = new Scanner();

            foreach ($map as $ns => $path) {
                //filter by wind mode
                if (str_contains($ns, '@')) {
                    [$ns, $mode] = explode('@', $ns);
                    if ($mode != WIND_MODE) {
                        continue;
                    }
                }
                $scanner->addNamespace($ns, $path);
            }

            foreach ($scanner->scan() as $a) {
                $attribute = $a['attribute']->newInstance();
                if ($attribute instanceof Collectable) {
                    if ($a['ref'] instanceof \ReflectionClass) {
                        $attribute->collectClass($a['ref']);
                    } elseif ($a['ref'] instanceof \ReflectionMethod) {
                        $attribute->collectMethod($a['ref']);
                    } else {
                        throw new \RuntimeException('Unknown annotation collect type for '.get_class($attribute));
                    }
                }
            }
        }
    }

    private function runServers()
    {
        $server = $this->config->get('server');

        //Channel Server
        if ($server['channel']['enable']) {
            new \Channel\Server($server['channel']['addr'] ?? '127.0.0.1', $server['channel']['port'] ?? 2206);
        }

        $supportServers = [
            'http' => \Wind\Web\HttpServer::class,
            'websocket' => \Wind\Web\WebSocketServer::class,
        ];

        foreach ($server['servers'] as $srv) {
        	if (isset($srv['enable']) && $srv['enable'] === false) {
        		break;
	        }

        	if (!isset($supportServers[$srv['type']])) {
                throw new \RuntimeException("Unsupported server type '{$srv['type']}'.");
            }

            $worker = new $supportServers[$srv['type']]($srv['listen'], $srv['context_options'] ?? []);
            $worker->count = $srv['worker_num'] ?? 1;
            $worker->reusePort = $srv['reuse_port'] ?? false;
            $this->addWorker($worker);
        }
    }

    private function setComponents()
    {
        $components = $this->config->get('components');
        foreach ($components as $component) {
            $this->addComponent($component);
        }
    }

    public function addWorker(Worker $worker)
    {
        $this->workers[] = $worker;
    }

    /**
     * 添加自定义组件
     *
     * @param string $component 自定义组件的入口类名
     */
    public function addComponent($component)
    {
        if (in_array($component, $this->components)) {
            return;
        }

        call_user_func([$component, 'provide'], $this);

        $this->components[] = $component;
    }

    /**
     * 在 Worker 启动时初始化系统组件
     *
     * @param ?Worker $worker
     */
    public function startComponents(?Worker $worker=null)
    {
        // EventLoop errorHandler 必须延迟到 fork 之后设置。
        //
        // 原因：EventLoop::setErrorHandler() 会通过 EventLoop::getDriver() 立即创建 driver，
        // driver 在构造时创建底层 epoll 实例（如 EvDriver 的 \EvLoop / EventDriver 的 \EventBase）。
        // 若在 master 进程（initErrorHandlers）里设置，driver 及其 epoll 会在 pcntl_fork()
        // 之前创建，fork 后所有 worker 共享同一个 epoll 文件描述符表：任一 worker 的 fd 就绪会
        // 唤醒所有 worker、产生大量读空（EAGAIN）的虚假回调，导致整体 CPU 被放大。
        // 因此把设置从 initErrorHandlers() 移到这里——worker 的 onWorkerStart 在 fork 之后执行，
        // 每个 worker 进程会各自创建独立的 driver/epoll；console 模式下无 fork，同样在此设置。
        EventLoop::setErrorHandler($this->dispatchError(...));

        foreach ($this->components as $component) {
            if ($worker) {
                defer(static fn() => $component::start($worker));
            } else {
                $component::start($worker);
            }
        }
    }

    public function __get($name)
    {
        switch ($name) {
            case 'container':
            case 'config':
            case 'workers':
            case 'startTimestamp':
                return $this->{$name};
            default: throw new \Error("Try to get undefined property '$name' of Application.");
        }
    }

}
