<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
// Compile once what native tests load: Blade views into this app, and PHP into the opcode cache php-test sets.
// A source missing here still works; each command then compiles it itself. DOMAINS_TEST_OPCODES_PART names one part:
// vendor, the Paymenter dependency the runner keeps between runs, or app, the rest. Without it, both are compiled.
declare(strict_types=1);
ini_set('memory_limit', '512M');
// Compiling reports vendor deprecations that loading an already compiled file does not.
ini_set('display_errors', '0');
require __DIR__.'/operation-fixture.php';
ini_set('display_errors', '1');

$sources = static function (string $directory, string $suffix = '.php'): Generator {
    if (!is_dir($directory)) { return; }
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), ['lang', 'Lang', 'tests', 'Tests', 'Testing', 'stubs', 'node_modules'], true)));
    foreach ($files as $file) { if (str_ends_with($file->getPathname(), $suffix)) { yield $file->getPathname(); } }
};
$part = getenv('DOMAINS_TEST_OPCODES_PART') ?: null;
$finder = app('view')->getFinder();
$blade = app('blade.compiler');
foreach ($part === 'vendor' ? [] : [$finder->getPaths(), ...array_values($finder->getHints())] as $directories) {
    foreach ($directories as $directory) {
        foreach ($sources($directory, '.blade.php') as $view) {
            // Some package views name components this app does not register; no test renders those.
            try { $blade->compile($view); } catch (InvalidArgumentException) {}
        }
    }
}
$root = dirname(__DIR__, 2);
$app = base_path();
$vendor = realpath($app.'/vendor');
$loaded = array_flip(get_included_files());
$parts = [
    'app' => [$root.'/Domains', $app.'/app', $app.'/config', $app.'/routes', $app.'/storage/framework/views'],
    'vendor' => [$vendor.'/composer', ...array_map(static fn (string $package): string => $vendor.'/'.$package, [
        'laravel/framework/src', 'livewire/livewire', 'filament', 'league/commonmark/src', 'phpunit/phpunit/src/Framework',
        'ramsey/uuid/src', 'nesbot/carbon/src/Carbon', 'symfony', 'spatie', 'monolog/monolog/src', 'vlucas/phpdotenv/src',
        'dedoc/scramble/src', 'laravel/passport/src', 'ueberdosis/tiptap-php/src', 'doctrine/inflector', 'nette',
        'owen-it/laravel-auditing/src', 'egulias/email-validator/src', 'brick/math/src', 'blade-ui-kit',
    ])],
];
foreach ($part === null ? array_merge(...array_values($parts)) : $parts[$part] as $directory) {
    foreach ($sources($directory) as $source) {
        if (isset($loaded[$source])) { continue; }
        // Packages ship files for newer PHP versions; this version never loads them.
        try { @opcache_compile_file($source); } catch (ParseError) {}
    }
}
$nativeSuccessful = true;
