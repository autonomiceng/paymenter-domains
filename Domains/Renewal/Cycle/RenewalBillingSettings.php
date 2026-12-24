<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
/** Which renewal invoices may go out: scheduled ones follow the account's Renewals switch, an owner's early one the site's rule. Issued debts keep their own calendar. */
final class RenewalBillingSettings
{
    public const SCHEDULED=SettingsInventory::BILLING_ENABLED;
    public static function scheduled(int $serverId,bool $lock=false): bool
    {
        $read=static fn(): bool=>self::enabled(Server::find($serverId)?->settings()->where('key',self::SCHEDULED)->when($lock,fn($q)=>$q->lockForUpdate())->pluck('value','key')??collect());
        return $lock?$read():AccountPageReads::get(__METHOD__,$serverId,$read);
    }
    /** The Renewals switch writes this with its send permission, inside the caller's one transaction. */
    public static function setSwitch(int $serverId,bool $on): void
    {
        if($on){BillingCalendar::timing();}
        $s=Server::whereKey($serverId)->lockForUpdate()->firstOrFail();
        $row=$s->settings()->where('key',self::SCHEDULED)->lockForUpdate()->first()??$s->settings()->make(['key'=>self::SCHEDULED]);
        $row->value=$on?'1':'0';$row->type='boolean';$row->encrypted=false;$row->save();
    }
    /** Read a switch from the caller's existing settings snapshot. */
    public static function enabled(\Illuminate\Support\Collection $values, bool $manual = false): bool
    {
        if($manual){return BusinessSetting::value(SettingsInventory::EARLY_RENEWAL)===true;}
        return filter_var($values->get(self::SCHEDULED, SettingsInventory::SERVER[self::SCHEDULED]['default']), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }
}
