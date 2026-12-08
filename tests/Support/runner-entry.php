<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Test files run through scripts/php-test, which applies the runner's sandbox. Run any other way, a test file stops
// before any work and names the runner command, rather than passing or failing without that sandbox.
(static function (): void {
    $entry = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
    if (get_cfg_var('domains_test_runner') !== false || !str_ends_with($entry, '-test.php')) {
        return;
    }
    $root = dirname(__DIR__, 2);
    $test = str_starts_with($entry, $root.'/') ? substr($entry, strlen($root) + 1) : $entry;
    fwrite(STDERR, $test.' runs only through the test runner, which applies its sandbox and fixtures. From '.$root
        .', run python3 scripts/test.py --only '.$test.PHP_EOL);
    exit(2);
})();
