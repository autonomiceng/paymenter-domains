<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// scripts/php-test prepends this file, which runs the named script itself. An uncaught throw in the script or in any
// file it requires then fails the run and names that file. Laravel's exception handler exits 0, so without this a
// throw after a support file set $nativeSuccessful passed. Fatal errors already exit 255.
declare(strict_types=1);
if (get_cfg_var('domains_fixture_costs') !== false) { require __DIR__.'/fixture-costs.php'; }
try {
    require $_SERVER['SCRIPT_FILENAME'];
} catch (Throwable $uncaught) {
    // An assertion helper throws for its caller, so name the first frame outside it.
    $frames = [['file' => $uncaught->getFile(), 'line' => $uncaught->getLine()], ...$uncaught->getTrace()];
    $source = current(array_filter($frames, static fn (array $frame): bool => isset($frame['file'])
        && $frame['file'] !== __DIR__.'/assertions.php')) ?: $frames[0];
    fwrite(STDERR, $source['file'].':'.$source['line'].': uncaught '.$uncaught::class.': '.$uncaught->getMessage()
        .PHP_EOL.$uncaught.PHP_EOL);
    exit(1);
}
exit;
