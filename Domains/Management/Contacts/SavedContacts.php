<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, ManagementProgress};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** A domain's contacts as last stored: the registration request, then its confirmed contact changes. The customer and
 * staff pages show them, and the editors refuse a save made on details that changed. */
final class SavedContacts
{
    /** The requests contacts() reads, and how many of them: the newest by id. */
    public const CONTACT_ACTIONS = ['register', 'transfer', 'contacts'];
    public const CONTACT_LIMIT = 100;
    private static function contactOperations(Domain $d): \Illuminate\Support\Collection
    { return $d->operations()->whereIn('action', self::CONTACT_ACTIONS)->where('authority_generation', $d->authority_generation)->where('account_fingerprint', $d->account_fingerprint)->orderByDesc('id')->limit(self::CONTACT_LIMIT)->get(); }
    /** The same requests from the page's own, which are the last changed ones: at the limit those can be others than the newest, so they are read again. */
    public static function pageContactOperations(Domain $d, \Illuminate\Support\Collection $entries): \Illuminate\Support\Collection
    { return $entries->whereIn('action', self::CONTACT_ACTIONS)->count() < self::CONTACT_LIMIT ? $entries : self::contactOperations($d); }
    /** Details by role as last stored: the registration request, then confirmed contact changes in order. Throws on unreadable data. Shared by the customer and staff domain pages. */
    public static function contacts(Domain $d, ?\Illuminate\Support\Collection $operations = null): array
    {
        $ops = $operations ?? self::contactOperations($d);
        $ops = $ops->filter(fn($op) => in_array($op->action, self::CONTACT_ACTIONS, true) && $op->authority_generation === $d->authority_generation && $op->account_fingerprint === $d->account_fingerprint)->sortByDesc('id')->take(self::CONTACT_LIMIT);
        $saved = array_intersect_key(OwnedDomains::acquisition($ops, $d)?->payload['contacts'] ?? [], array_flip(ContactDetails::ROLES));
        foreach ($ops->where('action', 'contacts')->where('state', 'succeeded')->sortBy('id') as $change) {
            $role = $change->payload['role'] ?? null;
            foreach ($role === 'all' ? ContactDetails::ROLES : array_intersect([$role], ContactDetails::ROLES) as $target) { $saved[$target] = $change->payload['contact'] ?? null; }
        }
        return array_filter($saved, 'is_array');
    }
    /** The saved details a contacts form opened on. The customer and staff editors refuse a save when it no longer matches. */
    public static function contactsDigest(array $contacts): string
    { return hash('sha256', json_encode($contacts, JSON_THROW_ON_ERROR)); }
    /** Includes the latest intent so another tab cannot replace a save that has not reached the registrar yet. */
    public static function contactsFormDigest(Domain $d, ?\Illuminate\Support\Collection $operations = null): string
    {
        $operations ??= self::contactOperations($d);
        $latest = $operations->filter(fn($op) => $op->action === 'contacts' && ChangeRequest::is($op)
            && $op->authority_generation === $d->authority_generation && $op->account_fingerprint === $d->account_fingerprint)->sortByDesc('id')->first();
        return hash('sha256', json_encode([self::contactsDigest(self::contacts($d, $operations)), $latest?->id], JSON_THROW_ON_ERROR));
    }
    /** Required fields explicitly returned blank on collected contacts. Never use an old read after a confirmed correction. owner is the registrar's own answer, so staff only. */
    public static function incompleteContacts(Domain $d): ?array
    {
        $profile = Profiles::of($d->registrar_key);
        $blank = static function (?array $records) use ($profile): array {
            $facts = $records['settings']['contacts']['facts'] ?? []; $missing = [];
            foreach ($profile ? $facts['contacts'] ?? [] : [] as $role => $contact) {
                if (is_array($contact) && ($facts['collected'][$role] ?? false) && ($fields = ContactDetails::blank($profile, $contact))) { $missing[$role] = $fields; }
            }
            return $missing;
        };
        // Lists ask this for every row, so a domain with nothing blank stops before its whole inventory is checked.
        if (!$blank($d->observation['records'] ?? null)) { return null; }
        $inventory = ObservationRecords::current($d); $read = $inventory['settings']['contacts'] ?? [];
        $owner = $read['facts']['contacts']['registrant'] ?? null; $missing = $blank($inventory);
        if (($read['state'] ?? null) !== 'complete' || !is_array($owner) || !$missing) { return null; }
        foreach (ObservationProjection::confirmedReads($d, $inventory)[0] as $item) {
            if ($item['op']->action === 'contacts' && ($item['read']['sequence'] ?? 0) > $inventory['sequence']) { return null; }
        }
        return ['owner' => $owner, 'missing' => $missing];
    }
    /** The blank fields by role, names only, for every page's status and Contacts row. Null while a contact change is on its way: its answer decides. */
    public static function missing(Domain $d): ?array
    {
        try { $missing = self::incompleteContacts($d)['missing'] ?? null; }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return null; }
        return $missing === null || (ManagementProgress::for($d)['contacts']['pending'] ?? false) ? null : $missing;
    }
    /** What the customer's form opens with: the owner saved here, else their own account's details, as for a new registration. Never the registrar's, which can be an earlier owner's. */
    public static function customerForm(Domain $d, array $saved): array
    {
        $user = $d->service?->user; $account = empty($saved['registrant']) && $user;
        return ['contact' => $account ? ContactDetails::collect($user)['registrant'] : $saved['registrant'] ?? [], 'account' => $account];
    }
    /** The incompleteContacts() a staff form opened on. The save is refused when they no longer match. */
    public static function observedDigest(?array $incomplete): string
    { return hash('sha256', json_encode($incomplete, JSON_THROW_ON_ERROR)); }
    /** The registrar's contact check for the customer's page and email. The registrar's owner can be an earlier one, so a customer never sees
     * the details it holds, only those saved here: its address stays when it is the saved owner's. */
    public static function customerVerification(Domain $d, ?array $saved = null): array
    {
        $check = ObservationRecords::verification($d);
        if (!isset($check['email'])) { return $check; }
        $own = null;
        try { $own = self::owner($saved ?? self::contacts($d))['email'] ?? null; }
        catch (\Illuminate\Contracts\Encryption\DecryptException) {} // Details nobody can read match no address.
        catch (\Throwable $error) { UnexpectedError::log($error, 'saved owner read', $d->id); }
        return ['email' => $own !== null && strcasecmp($own, $check['email']) === 0 ? $own : null] + $check;
    }
    /** The owner's name and email from contacts(), or null. */
    public static function owner(array $contacts): ?array
    {
        $contact = $contacts['registrant'] ?? null;
        if (!is_array($contact) || !filled($contact['email_address'] ?? null)) { return null; }
        $name = trim(($contact['first_name'] ?? '').' '.($contact['last_name'] ?? ''));
        return ['name' => $name !== '' ? $name : (string) ($contact['organization_name'] ?? ''), 'email' => (string) $contact['email_address']];
    }
}
