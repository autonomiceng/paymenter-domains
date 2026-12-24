<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
/** Provider policy port for the local activation engine. Implementations perform no provider requests. */
interface LiveActivationEvidence
{
    public function deployment(AccountBinding $binding): bool;
    public function site(): string;
    public function account(AccountBinding $binding): array;
    public function enabled(AccountBinding $binding,string $feature): bool;
    public function label(): string;
    /** Provider-only portal controls, retained in the dated evidence hash. */
    public function requireControls(array $evidence): void;
    /** What an approval names beside the account, mode and site: the saved login's revision, or '' when the account ID already names the login. */
    public function login(AccountBinding $binding): string;
}
