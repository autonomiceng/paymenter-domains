<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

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
        $lines = $this->cart->contactLines();
        if (!$lines || !$owner) { return null; }
        $contacts = ContactDetails::collect($owner);
        $values = $contacts['registrant'];
        $values['phone'] = ContactDetails::phoneField($values['phone'], $values['country']);
        $registrars = array_unique(array_column(array_column($lines, 'tld'), 'registrar_key'));
        $stateRequired = in_array('namesilo', $registrars, true);
        return ['values' => $values, 'ready' => self::ready($registrars, $contacts), 'stateRequired' => $stateRequired,
            'limits' => ContactDetails::limits($stateRequired ? 'namesilo' : 'enom'), 'us' => RegistryInputs::usLines($lines),
            'count' => count($lines)];
    }

    private static function ready(array $registrars, #[\SensitiveParameter] array $contacts): bool
    {
        try { foreach ($registrars as $registrar) { ContactDetails::validate($registrar, $contacts); } }
        catch (ContactValidation) { return false; }
        return true;
    }
}
