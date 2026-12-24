<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;
use WeakReference;

/**
 * Identifies which application and execution context produced a log event —
 * e.g. the admin app's queue workers versus the api app's web requests.
 *
 * The application name is deployment configuration (`elastic_audit.source_app`);
 * the runtime is detected at capture time, so it must be resolved in the dispatching
 * process and never in the queued job, which would label everything 'queue'.
 *
 * Applications that know better than detection — most often a cron entry point —
 * declare it with useRuntime() or asRuntime() instead of configuring it.
 */
// Not a readonly class: the resolved value object is immutable, but the runtime
// state below is process-local and mutable.
final class SourceContext
{
    public const RUNTIME_HTTP = 'http';

    public const RUNTIME_QUEUE = 'queue';

    public const RUNTIME_SCHEDULE = 'schedule';

    public const RUNTIME_CLI = 'cli';

    /** Longest stored application name; keeps a misconfigured value out of storage. */
    private const APP_MAX_LENGTH = 64;

    /** Artisan commands whose process is a queue worker. */
    private const QUEUE_COMMANDS = ['queue:work', 'queue:listen', 'horizon', 'horizon:work'];

    /** Artisan commands whose process is the scheduler itself. */
    private const SCHEDULE_COMMANDS = ['schedule:run', 'schedule:work'];

    /** Explicit runtime declared by the application; overrides all detection. */
    private static ?string $runtimeOverride = null;

    /**
     * The synthetic request Laravel binds while bootstrapping a console process.
     * A CLI HTTP server such as Octane replaces it with the request currently
     * being handled, which lets detection distinguish web traffic from Artisan.
     *
     * @var WeakReference<Request>|null
     */
    private static ?WeakReference $consoleRequest = null;

    /**
     * Nesting depth of queued jobs / scheduled tasks currently being handled in
     * this process. Maintained by the service provider's event listeners, which
     * catch cases argv cannot see (Horizon, `queue:listen` children, sync
     * dispatch inside a web request).
     */
    private static int $queueDepth = 0;

    private static int $scheduleDepth = 0;

    public function __construct(
        public readonly ?string $app,
        public readonly string $runtime,
        public readonly string $name,
    ) {}

    /**
     * Resolve the application and runtime that are producing the current event.
     */
    public static function resolve(): self
    {
        try {
            $app     = self::normalizeApp(PackageConfig::get('elastic_audit.source_app', null));
            $runtime = self::detectRuntime();
        } catch (Throwable) {
            // Source detection is metadata; it must never break capture. The SAPI
            // is the one signal that cannot throw, so fall back to it rather than
            // labelling a worker or command as web traffic.
            $app     = null;
            $runtime = PHP_SAPI === 'cli' ? self::RUNTIME_CLI : self::RUNTIME_HTTP;
        }

        return new self(
            app: $app,
            runtime: $runtime,
            name: $app === null ? $runtime : "{$app}:{$runtime}",
        );
    }

    /**
     * Declare the runtime for this process, overriding detection until cleared
     * with useRuntime(null). Intended for entry points detection cannot read —
     * chiefly a crontab invoking an artisan command, which is indistinguishable
     * from a manual CLI run.
     *
     * @throws InvalidArgumentException when the runtime is not a known value
     */
    public static function useRuntime(?string $runtime): void
    {
        if ($runtime !== null && ! in_array($runtime, self::runtimes(), true)) {
            throw new InvalidArgumentException(
                "Unknown source runtime [{$runtime}]. Expected one of: ".implode(', ', self::runtimes()).'.',
            );
        }

        self::$runtimeOverride = $runtime;
    }

    /**
     * Run a callback with the given runtime, restoring the previous value
     * afterwards even when the callback throws.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function asRuntime(string $runtime, callable $callback): mixed
    {
        $previous = self::$runtimeOverride;

        self::useRuntime($runtime);

        try {
            return $callback();
        } finally {
            self::$runtimeOverride = $previous;
        }
    }

    public static function enterQueue(): void
    {
        self::$queueDepth++;
    }

    public static function leaveQueue(): void
    {
        self::$queueDepth = max(0, self::$queueDepth - 1);
    }

    public static function enterSchedule(): void
    {
        self::$scheduleDepth++;
    }

    public static function leaveSchedule(): void
    {
        self::$scheduleDepth = max(0, self::$scheduleDepth - 1);
    }

    /**
     * Remember Laravel's synthetic console request before a persistent HTTP
     * server replaces it with a real request. A weak reference avoids retaining
     * application state between tests or worker lifecycles.
     *
     * @internal Registered by the package service provider during boot.
     */
    public static function rememberConsoleRequest(Request $request): void
    {
        self::$consoleRequest = WeakReference::create($request);
    }

    /**
     * Reset mutable runtime state. Intended for tests; production code pairs
     * every enter* call with a leave* call through queue/schedule events. The
     * console request identity remains tied to the application boot lifecycle.
     */
    public static function flush(): void
    {
        self::$runtimeOverride = null;
        self::$queueDepth      = 0;
        self::$scheduleDepth   = 0;
    }

    /**
     * @return list<string>
     */
    public static function runtimes(): array
    {
        return [self::RUNTIME_HTTP, self::RUNTIME_QUEUE, self::RUNTIME_SCHEDULE, self::RUNTIME_CLI];
    }

    private static function detectRuntime(): string
    {
        if (self::$runtimeOverride !== null) {
            return self::$runtimeOverride;
        }

        if (self::$queueDepth > 0) {
            return self::RUNTIME_QUEUE;
        }

        if (self::$scheduleDepth > 0) {
            return self::RUNTIME_SCHEDULE;
        }

        $container = Container::getInstance();

        if (self::hasActiveHttpRequest($container)) {
            return self::RUNTIME_HTTP;
        }

        // DTOs stay constructible without a Laravel application (plain unit tests),
        // so fall back to the SAPI when the container cannot answer.
        if (! method_exists($container, 'runningInConsole')) {
            return PHP_SAPI === 'cli' ? self::RUNTIME_CLI : self::RUNTIME_HTTP;
        }

        if (! $container->runningInConsole()) {
            return self::RUNTIME_HTTP;
        }

        $command = self::consoleCommand();

        if (in_array($command, self::QUEUE_COMMANDS, true)) {
            return self::RUNTIME_QUEUE;
        }

        if (in_array($command, self::SCHEDULE_COMMANDS, true)) {
            return self::RUNTIME_SCHEDULE;
        }

        return self::RUNTIME_CLI;
    }

    private static function hasActiveHttpRequest(Container $container): bool
    {
        if (! $container->bound('request')) {
            return false;
        }

        $request        = $container->make('request');
        $consoleRequest = self::$consoleRequest?->get();

        return $consoleRequest === null || $request !== $consoleRequest;
    }

    /**
     * First non-option argument of the artisan invocation, e.g. 'queue:work'.
     */
    private static function consoleCommand(): ?string
    {
        $argv = $_SERVER['argv'] ?? null;

        if (! is_array($argv)) {
            return null;
        }

        $skipEnvironment = false;

        foreach (array_slice($argv, 1) as $argument) {
            if ($skipEnvironment) {
                $skipEnvironment = false;

                continue;
            }

            if ($argument === '--env') {
                // Laravel's global --env option accepts its value as the next
                // argument, so that value is not the Artisan command name.
                $skipEnvironment = true;

                continue;
            }

            if (! is_string($argument) || $argument === '' || str_starts_with($argument, '-')) {
                continue;
            }

            return strtolower($argument);
        }

        return null;
    }

    /**
     * Application names are stored as exact-match keywords and filter values,
     * so restrict them to a small, predictable character set. ':' is excluded
     * because it separates the app from the runtime in the composed name.
     */
    private static function normalizeApp(mixed $app): ?string
    {
        if (! is_string($app)) {
            return null;
        }

        $app = strtolower(trim($app));
        $app = (string) preg_replace('/[^a-z0-9._-]+/', '-', $app);

        // Trimmed after capping so a name cut mid-word cannot end in a separator.
        $app = trim(substr($app, 0, self::APP_MAX_LENGTH), '-');

        return $app === '' ? null : $app;
    }
}
