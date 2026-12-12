<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
/** Staff-reviewed renewal billing switches and calendar. Native server settings stay the only source; issued debts keep their own calendar. */
final class RenewalBillingSettings
{
    public const SCHEDULED=SettingsInventory::BILLING_ENABLED;
    public const MANUAL=SettingsInventory::MANUAL_RENEWALS;
    public const ISSUE=SettingsInventory::ISSUE_DAYS;
    public const DUE=SettingsInventory::DUE_DAYS;
    public const KEYS=[self::SCHEDULED,self::MANUAL,...SettingsInventory::CALENDAR];
    public const CONFIRM_REQUIRED='Explicit renewal billing confirmation required.';
    public const INVALID_INPUT='Invalid renewal billing input.';
    public const UNCHANGED='Renewal billing unchanged.';
    /** Effective values with the billing defaults; an unreadable calendar is reported as null, never repaired. */
    public static function read(int $serverId,bool $lock=false): array
    {
        $server=Server::find($serverId);$query=$server?->settings()->whereIn('key',self::KEYS)->orderBy('id');
        $rows=$query?($lock?$query->lockForUpdate():$query)->get():collect();$values=$rows->pluck('value','key');
        try{$timing=BillingCalendar::timing($rows);}catch(\DomainException){$timing=null;}
        return ['scheduled'=>self::enabled($values), 'manual'=>self::enabled($values, true),
            'issue_days'=>$timing['issue']??null,'due_days'=>$timing['due']??null,'calendar_saved'=>$values->has(self::ISSUE)||$values->has(self::DUE)];
    }
    public static function facts(int $serverId): array
    {
        $v=self::read($serverId);
        return ['Scheduled renewal invoices'=>$v['scheduled']?'On':'Off','Owner renewal requests'=>$v['manual']?'On':'Off',
            'Renewal invoice calendar'=>$v['issue_days']===null?'Saved calendar invalid, new renewal invoices refused'
                :'Issued '.$v['issue_days'].' days before expiry, due '.$v['due_days'].' days before'.($v['calendar_saved']?'':' (defaults)')];
    }
    public static function save(StaffSettingsReview $r,#[\SensitiveParameter] array $data): void
    {
        $r->local(function()use($r,$data):void {
            if(($data['confirmed']??false)!==true){throw new \DomainException(self::CONFIRM_REQUIRED);}
            if(!is_bool($data['scheduled']??null)||!is_bool($data['manual']??null)){throw new \DomainException(self::INVALID_INPUT);}
            $issue=filter_var($data['issue_days']??null,FILTER_VALIDATE_INT);$due=filter_var($data['due_days']??null,FILTER_VALIDATE_INT);
            if($issue===false||$due===false){throw new \DomainException(BillingCalendar::INVALID_TIMING);}
            BillingCalendar::requireTiming($issue,$due);
            $s=Server::whereKey($r->serverId)->lockForUpdate()->firstOrFail();
            $rows=$s->settings()->whereIn('key',self::KEYS)->orderBy('id')->lockForUpdate()->get();
            $before=self::read($r->serverId,true);
            if([$before['scheduled'],$before['manual'],$before['issue_days'],$before['due_days']]===[$data['scheduled'],$data['manual'],$issue,$due]){throw new \DomainException(self::UNCHANGED);}
            foreach([self::SCHEDULED=>[$data['scheduled']?'1':'0','boolean'],self::MANUAL=>[$data['manual']?'1':'0','boolean'],self::ISSUE=>[(string)$issue,'integer'],self::DUE=>[(string)$due,'integer']] as $key=>[$value,$type]){
                $row=$rows->firstWhere('key',$key)??$s->settings()->make(['key'=>$key]);
                $row->value=$value;$row->type=$type;$row->encrypted=false;$row->save();
            }
        });
    }
    /** Either flag lets renewal invoices go out, so the Renewals switch reads On. */
    public static function anyOn(int $serverId): bool
    {$billing=self::read($serverId);return $billing['scheduled']||$billing['manual'];}
    /** The Enom Renewals switch writes this with its send permission, inside the caller's one transaction. Off clears every half. */
    public static function setSwitch(int $serverId,bool $on): void
    {
        if($on&&self::read($serverId,true)['issue_days']===null){throw new \DomainException('Fix the invoice days first.');}
        $s=Server::whereKey($serverId)->lockForUpdate()->firstOrFail();
        foreach([self::SCHEDULED,self::MANUAL] as $key){
            $row=$s->settings()->where('key',$key)->lockForUpdate()->first()??$s->settings()->make(['key'=>$key]);
            $row->value=$on?'1':'0';$row->type='boolean';$row->encrypted=false;$row->save();
        }
    }
    /** Read a switch from the caller's existing settings snapshot. */
    public static function enabled(\Illuminate\Support\Collection $values, bool $manual = false): bool
    {
        $key = $manual ? self::MANUAL : self::SCHEDULED;
        return filter_var($values->get($key, SettingsInventory::SERVER[$key]['default']), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }
}
