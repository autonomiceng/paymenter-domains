<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

/**
 * Run each job sent after a response once. Laravel keeps every terminating callback because a web process ends with its
 * request. A fixture process serves many requests, so each one would run all earlier requests' jobs again. Callbacks a
 * process registers once, such as a view or settings cache flush, still run after every request.
 */
function nativeRunAfterResponseJobsOnce(Illuminate\Foundation\Application $app): void
{
    // Registered before any other callback, so Laravel finds the jobs already taken off its list.
    $app->terminating(Closure::bind(static function () use ($app): void {
        $isJob = static fn ($callback): bool => $callback instanceof Closure
            && (new ReflectionFunction($callback))->getClosureScopeClass()?->name === Illuminate\Bus\Dispatcher::class;
        while ($jobs = array_filter($app->terminatingCallbacks, $isJob)) {
            $app->terminatingCallbacks = array_values(array_diff_key($app->terminatingCallbacks, $jobs));
            foreach ($jobs as $job) { $app->call($job); }
        }
    }, null, Illuminate\Foundation\Application::class));
}
