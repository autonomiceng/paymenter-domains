<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** The contact details a registrar has blank, in the same words for the customer and staff. Field names only, never a value. */
final class MissingContacts
{
    private const ROLES = ['registrant' => 'Owner', 'admin' => 'Admin contact', 'tech' => 'Tech contact', 'auxbilling' => 'Billing contact'];
    private const FIELDS = ['first_name' => 'first name', 'last_name' => 'last name', 'address1' => 'street address', 'city' => 'city', 'state_province' => 'state or province',
        'postal_code' => 'postal code', 'country' => 'country', 'email_address' => 'email', 'phone' => 'phone'];
    /** @param array<string,list<string>> $missing SavedContacts::missing() */
    public static function text(array $missing): string
    {
        $list = static fn (array $fields): string => collect($fields)->map(static fn (string $field) => self::FIELDS[$field])->join(', ', ' and ');
        if (count($missing) === count(self::ROLES) && count(array_unique($missing, SORT_REGULAR)) === 1) { return 'Every contact is missing '.$list(reset($missing)).'.'; }
        return implode(' ', array_map(static fn (string $role, array $fields) => self::ROLES[$role].' is missing '.$list($fields).'.', array_keys($missing), $missing));
    }
}
