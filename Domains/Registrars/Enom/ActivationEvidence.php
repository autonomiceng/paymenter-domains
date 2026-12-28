<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Contracts\LiveActivationEvidence;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountFacts;
/** Preserve Enom deployment and dated history evidence without changing stored receipts. */
final class ActivationEvidence implements LiveActivationEvidence
{
    public function __construct(private readonly ?AccountFacts $facts=null) {}
    public function deployment(AccountBinding $binding): bool {return EnomLive::deployment($binding);}
    public function site(): string {return EnomLive::site();}
    public function account(AccountBinding $binding): array {return EnomLive::account($binding,$this->facts);}
    public function enabled(AccountBinding $binding,string $feature): bool {return EnomLive::enabled($binding,$feature);}
    public function label(): string {return 'Enom';}
    public function requireControls(array $evidence): void {}
    /** The account ID is the API user, so the approval names no login. It counts only while the site lists the account, as a send does. */
    public function login(AccountBinding $binding): string {EnomLive::account($binding,$this->facts);return '';}
}
