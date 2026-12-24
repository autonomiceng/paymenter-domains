<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
use Illuminate\Support\Facades\DB;

function fixtureBusinessSettings(): \Illuminate\Database\Query\Builder
{ return DB::table('domains_business_choices'); }

/** Privileged fixture setup also permits unreadable saved bytes ($raw), without invoking the staff writer. */
function fixtureBusinessChoice(string $key,mixed $value,bool $raw=false): void
{
    fixtureBusinessSettings()->insertOrIgnore(['id' => 1]);
    fixtureBusinessSettings()->where('id', 1)->update([$key => $raw ? $value : json_encode($value, JSON_THROW_ON_ERROR)]);
}
function fixtureBusinessRaw(string $key): ?string
{ return fixtureBusinessSettings()->where('id', 1)->value($key); }
function fixtureClearBusinessChoice(string $key): void
{ fixtureBusinessSettings()->where('id', 1)->update([$key => null]); }

/**
 * The renewal, order and transfer rules staff edit, in the words tests use. Only this function names their storage.
 * Null clears a saved value and text saves unreadable bytes. True for late renewal saves the account's own approval.
 * Price age, unpaid minutes, transfer locks and reminders are the site's; the rest belong to the account given.
 */
function fixtureRules(int|\App\Models\Server $server, array $rules): void
{
    $account = ['scheduled_invoices' => 'domains_billing_enabled', 'early_renewal' => 'domains_manual_renewals_enabled', 'late_renewal' => 'domains_enom_test_late_renewal',
        'issue_days' => 'domains_issue_days', 'due_days' => 'domains_due_days'];
    $site = ['unpaid_minutes' => ['unpaid_minutes'], 'price_hours' => ['price_age_hours'],
        'creation_lock_days' => ['transfer_lock_days', 'creation'], 'previous_lock_days' => ['transfer_lock_days', 'previous']];
    $server = is_int($server) ? \App\Models\Server::findOrFail($server) : $server;
    foreach ($rules as $rule => $value) {
        if (isset($account[$rule])) {
            $setting = $server->settings()->firstOrNew(['key' => $account[$rule]]);
            if ($value === null) { $setting->exists && $setting->delete(); continue; }
            if ($rule === 'late_renewal' && $value === true) {
                $value = json_encode(['fingerprint' => \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $server->id)->sole()->account_fingerprint,
                    'contract' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal::CONTRACT]);
            }
            $setting->fill(['value' => $value, 'encrypted' => $rule === 'late_renewal', 'type' => is_bool($value) ? 'boolean' : (is_int($value) || $rule === 'price_hours' ? 'integer' : 'string')])->save();
            continue;
        }
        [$choice, $part] = [...$site[$rule], null];
        if ($part !== null) {
            $default = \Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory::BUSINESS[$choice]['default'];
            $saved = json_decode((string) fixtureBusinessRaw($choice), true) ?? $default;
            fixtureBusinessChoice($choice, [...$saved, $part => $value ?? $default[$part]]);
        } elseif ($value === null) { fixtureClearBusinessChoice($choice); }
        else { fixtureBusinessChoice($choice, $value, is_string($value)); }
    }
}
/**
 * Reads the site's reminder schedule, whichever server asks: its days as saved JSON and its revision as staff forms carry it.
 * Changes save it, and also permit days the staff form refuses.
 */
function fixtureReminders(int $server = 0, ?array $changes = null): object
{
    $default = \Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory::BUSINESS['reminders']['default'];
    $saved = json_decode((string) fixtureBusinessRaw('reminders'), true) ?? $default;
    if ($changes !== null) {
        foreach (['enabled' => 'enabled', 'before_days' => 'before', 'after_days' => 'after'] as $key => $part) {
            if (isset($changes[$key])) { $saved[$part] = $part === 'enabled' ? $changes[$key] : json_decode($changes[$key], true); }
        }
        fixtureBusinessChoice('reminders', $saved);
    }
    return (object) ['enabled' => $saved['enabled'], 'before_days' => json_encode($saved['before']), 'after_days' => json_encode($saved['after']),
        'revision' => \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::ruleStamp('reminders')];
}
/** The review behind a site rule's form, from the revision staff read. */
function fixtureRuleReview(\App\Models\User $staff, string $rule, string $reason = 'Synthetic site rule', ?string $revision = null): \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview
{
    $review = \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
    return new $review((int) $staff->id, $review::ALL_ACCOUNTS, null, $rule,
        $review::ticket((int) $staff->id, $review::ALL_ACCOUNTS, null, $rule, $revision ?? $review::ruleStamp($rule)), $reason);
}
function fixtureSaveRule(\App\Models\User $staff, string $rule, array $data, string $reason = 'Synthetic site rule', ?string $revision = null): mixed
{ return app(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites::class)->run(fixtureRuleReview($staff, $rule, $reason, $revision), $data); }
/** Saves the reminder schedule as staff do. */
function fixtureSaveReminders(\App\Models\User $staff, int $server, bool $enabled, string $before, string $after, string $reason, ?string $revision = null): void
{ fixtureSaveRule($staff, 'reminders', ['on' => $enabled, 'before' => $before, 'after' => $after], $reason, $revision); }
