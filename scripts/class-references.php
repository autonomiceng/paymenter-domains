<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Composer\ClassMapGenerator\ClassMapGenerator;
use Composer\ClassMapGenerator\PhpFileParser;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Compilers\ComponentTagCompiler;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php scripts/class-references.php PAYMENTER_RELEASE AE_STRIPE_SOURCE AE_STRIPE_HTTP_FAKE\n");
    exit(2);
}
$loader = require $argv[1].'/vendor/autoload.php';

final class ClassReferences extends NameResolver
{
    public string $path;
    public array $definitions = [];
    public array $references = [];
    public array $imports = [];
    public array $namespaces = [];
    public array $testDefinitions = [];

    public function enterNode(Node $node)
    {
        parent::enterNode($node);
        if ($node instanceof Stmt\ClassLike && $node->namespacedName !== null) {
            if (str_starts_with($this->path, 'tests/')) {
                $this->testDefinitions[(string) $node->namespacedName] = true;
            } else {
                $this->definitions[(string) $node->namespacedName] = true;
            }
        }
        if ($node instanceof Stmt\Namespace_ && $node->name !== null) {
            $this->namespaces[(string) $node->name] = true;
        }
        // NameResolver registers imports as aliases, even if nothing refers to them.
        if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                if (($node->type | $use->type) === Stmt\Use_::TYPE_NORMAL) {
                    $name = Name::concat($node->prefix ?? null, $use->name);
                    $this->imports[(string) $name][] = [$this->path, $use->getStartLine()];
                }
            }
        }
    }

    protected function resolveClassName(Name $name): Name
    {
        $resolved = parent::resolveClassName($name);
        if (!$resolved->isSpecialClassName()) {
            $this->references[(string) $resolved][] = [$this->path, $name->getStartLine()];
        }
        return $resolved;
    }
}

$parser = (new ParserFactory)->createForHostVersion();
$names = new ClassReferences;
$traverser = new NodeTraverser($names);
$blade = new BladeCompiler(new Filesystem, sys_get_temp_dir());
// Compile bound attributes without looking up components in a running application.
$blade->withoutComponentTags();
$tags = new class extends ComponentTagCompiler {
    public function componentClass(string $component) { return $component; }
};
// Separate adjacent Blade directives so the compiler sees both.
$blade->precompiler(fn ($value) => $tags->compile(preg_replace('/(@end\w+)@/', '$1 @', $value)));
foreach (['Domains', 'tests'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $names->path = $file->getPathname();
        $source = file_get_contents($names->path);
        if (str_ends_with($names->path, '.blade.php')) {
            $source = $blade->compileString($source);
        }
        try {
            $traverser->traverse($parser->parse($source));
        } catch (PhpParser\Error $error) {
            fwrite(STDERR, "{$names->path}:{$error->getStartLine()}: {$error->getMessage()}\n");
            exit(1);
        }
    }
}

// A use statement can import a namespace, for example Enom in Enom\TestRuntime.
foreach (array_diff_key($names->imports, $names->namespaces) as $name => $locations) {
    $names->references[$name] = array_merge($locations, $names->references[$name] ?? []);
}
$names->definitions += ClassMapGenerator::createMap($argv[2]);
$names->testDefinitions += array_flip(PhpFileParser::findClasses($argv[3]));
$names->definitions += Facade::defaultAliases()->all();
foreach (glob('Domains/Management/Contacts/Phone/*.zip') as $archive) {
    $zip = new ZipArchive;
    $zip->open($archive);
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $member = $zip->getNameIndex($i);
        if (str_ends_with($member, '.php')) {
            $names->definitions += array_flip(PhpFileParser::findClasses("zip://$archive#$member"));
        }
    }
}

$failed = false;
foreach (array_diff_key($names->references, $names->definitions) as $name => $locations) {
    if (class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false)
        || (($file = $loader->findFile($name)) && in_array($name, PhpFileParser::findClasses($file), true))) {
        continue;
    }
    foreach ($locations as [$path, $line]) {
        // The native image uses the Memcached extension stub in enom-test-send-limit-test.php.
        if (isset($names->testDefinitions[$name]) && (str_starts_with($path, 'tests/') || $name === 'Memcached')) {
            continue;
        }
        // Only the optional local screenshot helper loads this extension from its supplied theme.
        if ($path === 'tests/Support/cart-reprice-render.php' && $name === 'Paymenter\Extensions\Others\BecoAdmin\BecoAdmin') {
            continue;
        }
        fwrite(STDERR, "$path:$line: $name does not resolve. Fix the import or the caller.\n");
        $failed = true;
    }
}
if (!$failed) {
    echo count($names->references)." distinct class names resolved in Domains and tests.\n";
}
exit((int) $failed);
