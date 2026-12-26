<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals;

same('Check this page, then try again. If it fails again, open System checks on the registrar account.', SettingsRefusals::refusal(new DomainException('Unrecognized private synthetic detail'), 'acceptance'), 'Unknown refusal deliberately uses generic guidance');
echo "Unknown settings refusals never show their private detail.\n";
