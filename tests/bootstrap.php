<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/runner-entry.php';
require_once __DIR__.'/Support/default-rule.php';
require_once __DIR__.'/Support/render-artifacts.php';
require_once __DIR__.'/Support/catalogue-columns.php';
require_once __DIR__.'/Support/money-facts.php';

spl_autoload_register(static function (string $name): void {
    $prefix = 'Paymenter\\Extensions\\Servers\\Domains\\';
    if (str_starts_with($name, $prefix)) {
        require dirname(__DIR__).'/Domains/'.str_replace('\\', '/', substr($name, strlen($prefix))).'.php';
    }
});

function expect(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

function same(mixed $expected, mixed $actual, string $message): void
{
    expect($expected === $actual, $message);
}

/** A management request's recorded attempt fields, for comparing snapshots of its evidence. */
function managementEvidence(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): array
{
    $m = $op->managementAttempt();
    if ($m === null) { return []; }
    $fields = ['claim' => $m->facts?->token->claimKey, 'sealed_at' => $m->sealedAt()?->format(DATE_ATOM), 'send_state' => $m->sendState()?->value]
        + array_diff_key(get_object_vars($m), ['facts' => true, 'funding' => true]);
    return array_filter($fields, static fn ($v) => $v !== null && $v !== [] && $v !== false);
}

/** Synthetic fixtures explicitly accept processing without installing a provider runtime. */
function syntheticActivation(): Closure
{
    return static fn () => null;
}
