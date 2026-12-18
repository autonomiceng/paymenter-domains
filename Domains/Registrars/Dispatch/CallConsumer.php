<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

enum CallConsumer: string
{
    case Holding = 'Holding refresh';
    case Discovery = 'Holding discovery';
    case Storefront = 'Storefront';
    case Cart = 'Cart and checkout';
    case Registration = 'Registration';
    case Renewal = 'Renewal';
    case Transfer = 'Transfer';
    case Catalogue = 'Catalogue';
    case Staff = 'Staff';
    case CustomerManagement = 'Customer management';
    case StaffManagement = 'Staff management';
    case Balance = 'Scheduled balance check';
    case Other = 'Other';

    public static function operation(string $action): self
    {
        return match ($action) {
            'register', 'registration', 'registration_contact' => self::Registration,
            'renew', 'renewal' => self::Renewal,
            'transfer', 'transfer_contact' => self::Transfer,
            default => self::Other,
        };
    }
}
