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
 */
function fixtureRules(int|\App\Models\Server $server, array $rules): void
{
    $keys = ['scheduled_invoices' => 'domains_billing_enabled', 'early_renewal' => 'domains_manual_renewals_enabled',
        'late_renewal' => 'domains_enom_test_late_renewal', 'issue_days' => 'domains_issue_days', 'due_days' => 'domains_due_days',
        'unpaid_minutes' => 'domains_unpaid_hold_minutes', 'price_hours' => 'domains_price_freshness_hours',
        'creation_lock_days' => 'domains_transfer_creation_lock_days', 'previous_lock_days' => 'domains_transfer_previous_lock_days'];
    $server = is_int($server) ? \App\Models\Server::findOrFail($server) : $server;
    foreach ($rules as $rule => $value) {
        $setting = $server->settings()->firstOrNew(['key' => $keys[$rule]]);
        if ($value === null) { $setting->exists && $setting->delete(); continue; }
        if ($rule === 'late_renewal' && $value === true) {
            $value = json_encode(['fingerprint' => \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $server->id)->sole()->account_fingerprint,
                'contract' => \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal::CONTRACT]);
        }
        $setting->fill(['value' => $value, 'encrypted' => $rule === 'late_renewal',
            'type' => is_bool($value) ? 'boolean' : (is_int($value) || $rule === 'price_hours' ? 'integer' : 'string')])->save();
    }
}
function fixtureReminderPolicy(int $server,?array $changes=null): ?object
{
    $columns=['enabled'=>'reminders_enabled','revision'=>'reminder_revision','before_days'=>'reminder_before_days','after_days'=>'reminder_after_days'];
    if($changes!==null){\Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$server)
        ->update(array_combine(array_map(static fn($key)=>$columns[$key],array_keys($changes)),$changes));}
    return \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::read($server);
}
/** Reads an account's reminder schedule. Changes start it first, and also permit saved bytes the staff form refuses. */
function fixtureReminders(int $server, ?array $changes = null): ?object
{
    if ($changes !== null) {
        \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::enroll($server);
    }
    return fixtureReminderPolicy($server,$changes ?: null);
}
/** Saves the schedule as staff do, from the revision they read. */
function fixtureSaveReminders(\App\Models\User $staff, int $server, bool $enabled, string $before, string $after, string $reason, ?int $revision = null): void
{
    \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules::save($staff, $server,
        $revision ?? (int) fixtureReminders($server)->revision, $enabled, $before, $after, $reason);
}
