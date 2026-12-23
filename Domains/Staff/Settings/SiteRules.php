<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidHoldSetting;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
/** The rules every registrar account follows, by the staff action that saves each one: one value, one writer, one wording. */
final class SiteRules
{
    public const CHOICES=['price_freshness'=>SettingsInventory::PRICE_AGE,'unpaid_hold'=>SettingsInventory::UNPAID_MINUTES,'renewal_billing'=>SettingsInventory::INVOICE_DAYS,
        'early_renewal'=>SettingsInventory::EARLY_RENEWAL,'late_renewal'=>SettingsInventory::LATE_RENEWAL,'reminders'=>SettingsInventory::REMINDERS];
    public const LABELS=['price_freshness'=>'Maximum price age','unpaid_hold'=>'Unpaid orders','renewal_billing'=>'Renewal invoices',
        'early_renewal'=>'Early renewal','late_renewal'=>'Late renewal','reminders'=>'Reminder emails'];
    public const UNCHANGED='This is already saved. Nothing changed.';
    /** The saved value, or null when it can't be read. */
    public static function read(string $rule): mixed
    {
        return match($rule){'price_freshness'=>CatalogueFreshness::readable()?->hours,'unpaid_hold'=>UnpaidHoldSetting::minutes(),
            'renewal_billing'=>rescue(BillingCalendar::timing(...),null,false),'reminders'=>ReminderSchedules::read(),default=>BusinessSetting::value(self::CHOICES[$rule])===true};
    }
    /** Whether a rule with a switch is on. */
    public static function on(string $rule): bool
    { $value=self::read($rule);return ($rule==='reminders'?$value['enabled']??null:$value)===true; }
    /** The value as staff read it, on Settings and in History. */
    public static function describe(string $rule,mixed $value): ?string
    {
        return match(true){$value===null=>null,is_bool($value)=>$value?'On':'Off',$rule==='price_freshness'=>$value.' hours',$rule==='unpaid_hold'=>'Close after '.$value.' minutes',
            $rule==='renewal_billing'=>'Issued '.$value['issue'].' days before expiry, due '.$value['due'].' days before',
            default=>preg_replace('/ (before|after)/',' $1 expiry',ReminderSchedules::describe($value['before'],$value['after'])??'No days set',1)};
    }
    /** Every account is locked, the page must show the last saved value, and each account's History records the change. */
    public static function save(StaffSettingsReview $r,array $data): void
    {
        $value=self::value($r->action,$data);$choice=self::CHOICES[$r->action];
        $r->local(static function()use($r,$value,$choice):void {
            if(BusinessSetting::value($choice,true)===$value){throw new \DomainException(self::UNCHANGED);}
            BusinessSetting::saveLocked($choice,$value);
            // Saved costs age differently now, so every account's offers publish again.
            if($r->action==='price_freshness'){Tld::query()->increment('catalogue_revision');StorefrontCatalogueCache::invalidateAfterCommit();}
        });
    }
    private static function value(string $rule,array $data): mixed
    {
        $number=static function(string $field,int $min,int $max,string $refusal)use($data):int {
            $n=filter_var($data[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
            return $n===false?throw new \DomainException($refusal):$n;
        };
        if(in_array($rule,['early_renewal','late_renewal'],true)){return is_bool($data['on']??null)?$data['on']:throw new \DomainException('Choose on or off.');}
        if($rule==='price_freshness'){return $number('hours',CatalogueFreshness::MIN,CatalogueFreshness::MAX,'Enter '.CatalogueFreshness::MIN.' to '.CatalogueFreshness::MAX.' hours.');}
        if($rule==='unpaid_hold'){return $number('minutes',UnpaidHoldSetting::MIN,UnpaidHoldSetting::MAX,'Enter '.UnpaidHoldSetting::MIN.' to '.UnpaidHoldSetting::MAX.' minutes.');}
        if($rule==='renewal_billing'){
            $days=['issue'=>$number('issue_days',0,BillingCalendar::MAX_ISSUE,BillingCalendar::INVALID_TIMING),'due'=>$number('due_days',0,BillingCalendar::MAX_ISSUE,BillingCalendar::INVALID_TIMING)];
            BillingCalendar::requireTiming(...$days);return $days;
        }
        // The switch and the form each send their own half; the other half stays as saved.
        $saved=ReminderSchedules::read();
        return ['enabled'=>$data['on']??$saved['enabled']??false,'before'=>isset($data['before'])?ReminderSchedules::offsets((string)$data['before']):$saved['before']??[],
            'after'=>isset($data['after'])?ReminderSchedules::offsets((string)$data['after']):$saved['after']??[]];
    }
    /** What a saved change did, for History. @return array{string,?string}|null */
    public static function change(array $entry): ?array
    {
        $rule=array_search($entry['action'],array_intersect_key(StaffSettingsReview::ACTIONS,self::CHOICES),true);
        if($rule===false){return null;}
        [$old,$new]=[$entry['before'][$rule]??null,$entry['after'][$rule]??null];$label=self::LABELS[$rule];
        $on=$rule==='reminders'&&($old['enabled']??null)!==($new['enabled']??null)?$new['enabled']??null:$new;
        return is_bool($on)?[$label.' turned '.($on?'on':'off'),null]
            :[$label.' changed',(self::describe($rule,$old)??'Couldn’t read').' → '.(self::describe($rule,$new)??'Couldn’t read')];
    }
}
