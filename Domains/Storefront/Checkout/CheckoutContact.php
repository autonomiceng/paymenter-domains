<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;

/** What the checkout contact form shows for the current cart. No registrar reads. */
final class CheckoutContact
{
    public function __construct(private readonly CartAdmission $cart) {}

    /**
     * Null without a signed-in customer or a domain in the cart. `ready`: every registrar in the cart accepts the
     * account's contact, so the form opens as a summary. `count`: domain lines the contact is for.
     *
     * @return array{values: array<string, string>, ready: bool, stateRequired: bool, limits: array, us: array, count: int}|null
     */
    public function data(#[\SensitiveParameter] ?User $owner): ?array
    {
        $lines = $this->cart->drawnContactLines();
        if (!$lines || !$owner) { return null; }
        $values = ContactDetails::draft($owner);
        $contacts = OrderContact::roles($values);
        $values['phone'] = ContactDetails::phoneField($values['phone'], $values['country']);
        $registrars = array_unique(array_column(array_column($lines, 'tld'), 'registrar_key'));
        $stateRequired = false; $limits = ContactDetails::limits();
        foreach ($registrars as $key) {
            $profile = Profiles::of($key);
            $stateRequired = $stateRequired || $profile?->stateRequired;
            foreach ($profile?->contactLimits ?? [] as $field => $limit) { $limits[$field] = min($limits[$field], $limit); }
        }
        return ['values' => $values, 'ready' => self::ready($registrars, $contacts), 'stateRequired' => $stateRequired,
            'limits' => $limits, 'us' => RegistryInputs::usLines($lines),
            'count' => count($lines)];
    }

    private static function ready(array $registrars, #[\SensitiveParameter] array $contacts): bool
    {
        try { foreach ($registrars as $registrar) { ContactDetails::validate($registrar, $contacts); } }
        catch (ContactValidation) { return false; }
        return true;
    }
}
