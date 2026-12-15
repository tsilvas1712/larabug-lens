<?php

namespace LarabugLens;

use DateTimeInterface;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Captura automática (queries, logs, requests, jobs, exceptions) para o VS Code.
 *
 * LENS_WATCH=true|false  (padrão: ligado só em APP_ENV=local)
 * LENS_WATCHERS=queries,logs,requests,jobs  (padrão: todos)
 */
class LensServiceProvider extends ServiceProvider
{
    private static bool $busy = false;

    public function boot(): void
    {
        if (! $this->enabled()) {
            return;
        }

        $watchers = $this->watchers();
        $events = $this->app['events'];

        if (in_array('queries', $watchers, true)) {
            $events->listen('Illuminate\Database\Events\QueryExecuted', fn ($e) => $this->guard(fn () => $this->query($e)));
        }

        if (in_array('logs', $watchers, true)) {
            $events->listen('Illuminate\Log\Events\MessageLogged', fn ($e) => $this->guard(fn () => $this->log($e)));
        }

        if (in_array('requests', $watchers, true)) {
            $events->listen('Illuminate\Foundation\Http\Events\RequestHandled', fn ($e) => $this->guard(fn () => $this->request($e)));
        }

        if (in_array('jobs', $watchers, true)) {
            $events->listen('Illuminate\Queue\Events\JobProcessed', fn ($e) => $this->guard(fn () => $this->job($e, 'processed')));
            $events->listen('Illuminate\Queue\Events\JobFailed', fn ($e) => $this->guard(fn () => $this->job($e, 'failed')));
        }
    }

    private function enabled(): bool
    {
        $flag = getenv('LENS_WATCH');

        if ($flag === false || $flag === '') {
            return $this->app->environment('local');
        }

        return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
    }

    private function watchers(): array
    {
        $list = getenv('LENS_WATCHERS');

        return $list ? array_map('trim', explode(',', $list)) : ['queries', 'logs', 'requests', 'jobs'];
    }

    /** Evita recursão e garante que nunca derrubamos a aplicação. */
    private function guard(callable $fn): void
    {
        if (self::$busy) {
            return;
        }

        self::$busy = true;

        try {
            $fn();
        } catch (Throwable) {
        } finally {
            self::$busy = false;
        }
    }

    /** Primeiro frame fora de vendor e deste pacote: onde o código da aplicação disparou o evento. */
    private function caller(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file && ! str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) && ! str_starts_with($file, __DIR__)) {
                return [$file, $frame['line'] ?? null];
            }
        }

        return [null, null];
    }

    private function query($e): void
    {
        [$file, $line] = $this->caller();

        Lens::event('query', [
            'sql' => $this->interpolate($e->sql, $e->bindings),
            'time' => round($e->time, 2),
            'connection' => $e->connectionName,
        ], null, $file, $line);
    }

    private function interpolate(string $sql, array $bindings): string
    {
        $bindings = array_values($bindings);
        $i = 0;

        return preg_replace_callback('/\?/', function () use (&$i, $bindings) {
            if (! array_key_exists($i, $bindings)) {
                return '?';
            }

            $v = $bindings[$i++];

            return match (true) {
                $v === null => 'NULL',
                is_bool($v) => $v ? '1' : '0',
                is_int($v), is_float($v) => (string) $v,
                $v instanceof DateTimeInterface => "'" . $v->format('Y-m-d H:i:s') . "'",
                default => "'" . str_replace("'", "''", (string) $v) . "'",
            };
        }, $sql) ?? $sql;
    }

    private function log($e): void
    {
        $context = (array) $e->context;
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        if ($exception instanceof Throwable) {
            Lens::event('exception', [
                'class' => get_class($exception),
                'message' => $exception->getMessage(),
            ], [
                'trace' => array_slice(explode("\n", $exception->getTraceAsString()), 0, 25),
                'context' => $context,
            ], $exception->getFile(), $exception->getLine());

            return;
        }

        [$file, $line] = $this->caller();

        Lens::event('log', [
            'level' => $e->level,
            'message' => (string) $e->message,
        ], $context ?: null, $file, $line);
    }

    private function request($e): void
    {
        $request = $e->request;
        $path = '/' . ltrim($request->path(), '/');

        foreach (['/_ignition', '/telescope', '/horizon', '/_debugbar', '/livewire/'] as $skip) {
            if (str_starts_with($path, $skip)) {
                return;
            }
        }

        $route = method_exists($request, 'route') ? $request->route() : null;

        Lens::event('request', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'status' => $e->response->getStatusCode(),
            'duration' => defined('LARAVEL_START') ? round((microtime(true) - LARAVEL_START) * 1000, 1) : null,
            'route' => is_object($route) ? ($route->getName() ?: $route->uri()) : null,
            'action' => is_object($route) ? $route->getActionName() : null,
        ]);
    }

    private function job($e, string $status): void
    {
        Lens::event('job', [
            'name' => $e->job->resolveName(),
            'status' => $status,
            'queue' => $e->job->getQueue(),
            'connection' => $e->connectionName,
            'error' => $status === 'failed' ? $e->exception->getMessage() : null,
        ]);
    }
}
