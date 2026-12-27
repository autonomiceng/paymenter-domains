<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

// At each comma or statement end the last name is either the imported class or its alias.
function classImports(array $tokens, int &$i): array
{
    $items = [];
    $name = null;
    while (isset($tokens[$i + 1]) && $tokens[$i + 1]->isIgnorable()) { $i++; }
    if (($tokens[$i + 1]->text ?? '') === '(') { return []; } // Closure capture
    $skipAll = isset($tokens[$i + 1]) && $tokens[$i + 1]->is([T_FUNCTION, T_CONST]);
    $skip = $skipAll;
    while (isset($tokens[++$i])) {
        $part = $tokens[$i];
        if ($part->isIgnorable()) { continue; }
        if ($part->is([T_FUNCTION, T_CONST])) { $skip = true; }
        if (!$part->is(['{', ',', '}', ';'])) {
            $name = $part;
            continue;
        }
        if ($name && !$skip && $part->text !== '{') {
            $alias = basename(str_replace('\\', '/', $name->text));
            $items[$alias] = $name->line;
        }
        if ($part->text === ';') { break; }
        $name = null;
        $skip = $skipAll;
    }
    return $items;
}

function unusedImports(string $source): Generator
{
    $tokens = PhpToken::tokenize($source, TOKEN_PARSE); // Tells a method named namespace() from the keyword
    $depth = $namespaceDepth = $scope = 0;
    $imports = $references = [];
    for ($i = 0; isset($tokens[$i]); $i++) {
        $token = $tokens[$i];
        if ($token->id === T_NAMESPACE) {
            $scope++;
            while (isset($tokens[$i]) && !$tokens[$i]->is([';', '{'])) { $i++; }
            $depth = $namespaceDepth = (int) (($tokens[$i]->text ?? '') === '{');
            continue;
        }
        if ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) { $depth++; }
        if ($token->id === ord('}')) { $depth--; }
        if ($token->id === T_USE && $depth === $namespaceDepth) {
            foreach (classImports($tokens, $i) as $name => $line) { $imports[] = [$scope, $name, $line]; }
        } elseif ($token->is([T_STRING, T_NAME_QUALIFIED])) {
            $references[$scope][strtolower(explode('\\', $token->text)[0])] = true;
        } elseif ($token->is([T_DOC_COMMENT, T_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
            // Keep names used only in documentation or in PHP embedded in a fixture.
            preg_match_all('/[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*/', $token->text, $matches);
            foreach ($matches[0] as $word) { $references[$scope][strtolower($word)] = true; }
        }
    }
    foreach ($imports as [$scope, $name, $line]) {
        if (!isset($references[$scope][strtolower($name)])) { yield [$name, $line]; }
    }
}

if ($argc < 2) {
    fwrite(STDERR, "Usage: php tests/unused-imports.php FILE...\n");
    exit(2);
}
$failed = false;
foreach (array_slice($argv, 1) as $path) {
    foreach (unusedImports(file_get_contents($path)) as [$name, $line]) {
        fwrite(STDERR, "$path:$line: unused class import $name. Remove it from the use statement.\n");
        $failed = true;
    }
}
exit((int) $failed);
