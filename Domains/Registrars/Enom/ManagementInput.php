<?php
// Enom 444f31c limits; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
final class ManagementInput extends ManagementPayload
{
    public static function validate(string $action,#[\SensitiveParameter] array $p,string $name): array
    {
        if ($action==='nameservers' && ($p['use_default']??null)===true) {
            if (($p['nameservers']??[])!==[]) { throw new \DomainException('Default reset cannot include custom nameservers.'); }
            return ['nameservers'=>[],'use_default'=>true];
        }
        return parent::normalize($action,$p,$name,'enom');
    }
}
