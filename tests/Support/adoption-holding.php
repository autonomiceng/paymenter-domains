<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic storage promotion, no confirmer.
declare(strict_types=1);
require_once __DIR__.'/adoption-preview.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingIdentityLock;
function adoptionHoldingFixture(\Paymenter\Extensions\Servers\Domains\Data\Environment $environment = \Paymenter\Extensions\Servers\Domains\Data\Environment::Test, ?Closure $beforePreview = null): array
{
    $f = adoptionFixture($environment); extract($f);
    $d = adoptionPendingFixture($service, $binding, ['reservation_name' => 'example.com']);
    if ($beforePreview) { $beforePreview($f, $d); }
    $preview = $reader->preview($target, $context);
    same('ready', $preview->code, 'Synthetic preview');
    return [...$f, 'domain' => $d, 'adoption' => $preview];
}
function attachHolding(array $f): void
{
    DB::transaction(function () use ($f): void {
        $lock = HoldingIdentityLock::lockForAdoption($f['order']->id, $f['service']->id);
        $e = $f['adoption']->evidence;
        $f['domain']->attachAdoption($lock, $e, \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionReader::digest($e), null);
    });
}
function holdingRefused(callable $action, string $label): void
{
    $refused = false;
    try { $action(); } catch (DomainException|LogicException|InvalidArgumentException $e) { $refused = true; }
    expect($refused, $label);
}
