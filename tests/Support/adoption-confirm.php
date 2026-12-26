<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once dirname(__DIR__).'/native-app.php';
require_once __DIR__.'/adoption-preview.php';
require_once __DIR__.'/lifecycle-scenarios.php';
function adoptionCommitFixture(\Paymenter\Extensions\Servers\Domains\Data\Environment $environment = \Paymenter\Extensions\Servers\Domains\Data\Environment::Live, array $registrars = ['enom','namesilo'], bool $nameSiloLocal = true): array
{
    config(['app.url' => 'https://domains-tests.invalid', 'domains.adoption.enabled' => true]);
    fixtureOrigin();
    $f = adoptionFixture($environment, $registrars, $nameSiloLocal); extract($f);
    \Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema::install();
    \Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
    \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
    \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
    $permissions = ['admin.domains.view', 'admin.domains.adopt.preview', 'admin.domains.adopt', 'admin.domains.manage', 'admin.domains.fund', 'admin.services.update', 'admin.invoices.view'];
    Illuminate\Support\Facades\DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode($permissions)]);
    $guard = new \Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard(new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing(), $clock);
    $guard->boot(); \Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity::boot(); \Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation::boot();
    $commit = new \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionCommit($mapping, $bindings, $clock);
    return [...$f, ...compact('commit', 'guard', 'permissions')];
}
