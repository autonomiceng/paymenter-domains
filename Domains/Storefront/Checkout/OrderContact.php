<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation, PhoneNumber};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup;

/** Request-local input from the exact native Cart checkout call. Never stored in cart properties. */
final class OrderContact
{
    private const ATTRIBUTE = 'domains.order_contact';

    public static function begin(User $owner, #[\SensitiveParameter] mixed $input): void
    {
        self::clear();
        if (!is_array($input) || array_diff(array_keys($input), ['contact', 'save_account', 'us'])
            || !is_array($input['contact'] ?? null) || !is_bool($input['save_account'] ?? false)) {
            throw new ContactValidation(['contact']);
        }
        request()->attributes->set(self::ATTRIBUTE, ['owner' => (int) $owner->id, ...$input]);
    }

    public static function clear(): void { request()->attributes->remove(self::ATTRIBUTE); }

    public static function contacts(User $owner): array
    {
        $input = request()->attributes->get(self::ATTRIBUTE);
        if ($input !== null && ($input['owner'] ?? null) !== (int) $owner->id) { throw new \DomainException('Contact owner changed.'); }
        return $input === null ? ContactDetails::collect($owner) : self::roles($input['contact']);
    }

    public static function capture(User $owner, Tld $tld, string $action, int $item): array
    {
        return ContactSetup::forOrder($tld, self::contacts($owner), $action, $item,
            request()->attributes->get(self::ATTRIBUTE)['us'][$item] ?? null);
    }

    public static function roles(#[\SensitiveParameter] array $contact): array
    { return array_fill_keys(ContactDetails::ROLES, $contact); }

    /**
     * Address/phone only: account email changes retain Paymenter's verification flow. Caller owns user lock/transaction.
     * $typedPhone still has its extension, which no registrar gets. It has its own row and names its number, so it stops
     * counting when the account's phone changes.
     */
    public static function saveAccount(User $owner, #[\SensitiveParameter] array $contact, #[\SensitiveParameter] string $typedPhone): void
    {
        $phone = PhoneNumber::read(trim($typedPhone), $contact['country']);
        $contact['phone'] = $phone->number ?? $contact['phone'];
        $extension = ['key'=>ContactDetails::PHONE_EXTENSION];
        if ($phone->extension === null) { $owner->properties()->where($extension)->delete(); }
        else { $owner->properties()->updateOrCreate($extension, ['name'=>'Phone extension', 'value'=>$phone->number.' ext '.$phone->extension]); }
        $map = ['organization_name'=>'company_name', 'address1'=>'address', 'address2'=>'address2', 'city'=>'city',
            'state_province'=>'state', 'postal_code'=>'zip', 'country'=>'country', 'phone'=>'phone'];
        foreach ($map as $field => $key) {
            $value = $field === 'country' ? config('app.countries')[$contact[$field]] : $contact[$field];
            $owner->properties()->updateOrCreate(['key'=>$key], ['name'=>$key, 'value'=>$value]);
        }
    }

    public static function saveRequested(User $owner, #[\SensitiveParameter] array $contact): void
    {
        $input = request()->attributes->get(self::ATTRIBUTE);
        if ($input['save_account'] ?? false) {
            self::saveAccount($owner, $contact, (string) ($input['contact']['phone'] ?? ''));
        }
    }
}
