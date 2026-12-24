<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidHoldSetting;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
/** The rules every registrar account follows, by the staff action that saves each one: one value, one writer, one wording. */
final class SiteRules
{
    public const CHOICES=['price_freshness'=>SettingsInventory::PRICE_AGE,'unpaid_hold'=>SettingsInventory::UNPAID_MINUTES,'renewal_billing'=>SettingsInventory::INVOICE_DAYS,
        'early_renewal'=>SettingsInventory::EARLY_RENEWAL,'late_renewal'=>SettingsInventory::LATE_RENEWAL,'reminders'=>SettingsInventory::REMINDERS,'registrar_privacy'=>SettingsInventory::PRIVACY];
    public const LABELS=['price_freshness'=>'Registrar prices','unpaid_hold'=>'Unpaid orders','renewal_billing'=>'Auto-renew invoices',
        'early_renewal'=>'Early renewal','late_renewal'=>'Late renewal','reminders'=>'Expiry reminder emails','registrar_privacy'=>'WHOIS privacy'];
    public const INCLUDED='included', NOT_OFFERED='not_offered';
    public const PRIVACY=[self::NOT_OFFERED=>'Not offered',self::INCLUDED=>'Included for eligible TLDs'];

    public static function privacy(string $registrar): string
    { return self::privacyChoice($registrar,BusinessSetting::value(SettingsInventory::PRIVACY)); }
    private static function privacyChoice(string $registrar,mixed $choices): string
    {
        $profile=Profiles::of($registrar);
        if ($profile?->privacy!==PrivacyMode::Free || !is_array($choices)) { return self::NOT_OFFERED; }
        $included=array_key_exists($registrar,$choices)?$choices[$registrar]===self::INCLUDED:$profile->privacyIncluded;
        return $included?self::INCLUDED:self::NOT_OFFERED;
    }
    private static function privacyChoices(): array
    {
        $saved=BusinessSetting::value(SettingsInventory::PRIVACY);
        $choices=[];
        foreach (array_keys(Profiles::all()) as $key) { $choices[$key]=self::privacyChoice($key,$saved); }
        return $choices;
    }
    public static function allowsPrivacy(string $registrar,string $tld): bool
    {
        $profile=Profiles::of($registrar);
        return $profile && !in_array(last(explode('.',$tld)),$profile->privacyClosed,true);
    }
    public static function included(string $registrar,string $tld): bool
    { return self::allowsPrivacy($registrar,$tld) && self::privacy($registrar)===self::INCLUDED; }

    public const UNCHANGED='This is already saved. Nothing changed.';
    /** The saved value, or null when it can't be read. */
    public static function read(string $rule): mixed
    {
        return match($rule){'registrar_privacy'=>self::privacyChoices(),'price_freshness'=>CatalogueFreshness::readable()?->hours,'unpaid_hold'=>UnpaidHoldSetting::minutes(),
            'renewal_billing'=>rescue(BillingCalendar::timing(...),null,false),'reminders'=>ReminderSchedules::read(),default=>BusinessSetting::value(self::CHOICES[$rule])===true};
    }
    /** Whether a rule with a switch is on. */
    public static function on(string $rule): bool
    { $value=self::read($rule);return ($rule==='reminders'?$value['enabled']??null:$value)===true; }
    /** The value as staff read it, on Settings and in History. */
    public static function describe(string $rule,mixed $value): ?string
    {
        if ($rule==='registrar_privacy' && is_array($value)) {
            $rows=[];
            foreach ($value as $key=>$choice) { $rows[]=Profiles::of($key)->name.' '.self::PRIVACY[$choice]; }
            return implode(', ',$rows);
        }
        return match(true){$value===null=>null,$rule==='registrar_privacy'=>self::PRIVACY[$value]??null,is_bool($value)=>$value?'On':'Off',$rule==='price_freshness'=>'Block new orders if synced prices are over '.$value.' hours old',$rule==='unpaid_hold'=>'Close after '.$value.' minutes',
            $rule==='renewal_billing'=>'Issued '.$value['issue'].' days before expiry, due '.$value['due'].' days before',
            default=>self::schedule($value['before'],$value['after'])};
    }
    /** "60, 30 and 7 days before expiry, 1 day before and 3 days after": the single day reads apart from the days. */
    private static function schedule(array $before,array $after): string
    {
        $parts=array_filter([ReminderSchedules::describe(array_diff($before,[1]),[]),in_array(1,$before,true)?'1 day before':null,ReminderSchedules::describe([],$after)]);
        $last=array_pop($parts)??'No days set';
        return preg_replace('/ (before|after)/',' $1 expiry',($parts?implode(', ',$parts).' and ':'').$last,1);
    }
    /** Every account is locked, the page must show the last saved value, and each account's History records the change. */
    public static function save(StaffSettingsReview $r,array $data): void
    {
        $value=self::value($r->action,$data);$choice=self::CHOICES[$r->action];
        $r->local(static function()use($r,$value,$choice,$data):void {
            $current=BusinessSetting::value($choice,true);
            $saved=$choice===SettingsInventory::PRIVACY?self::privacyChoice($data['registrar'],$current):$current;
            if ($saved===$value) { throw new \DomainException(self::UNCHANGED); }
            if ($choice===SettingsInventory::PRIVACY) { $value=[$data['registrar']=>$value]+(is_array($current)?$current:[]); }
            BusinessSetting::saveLocked($choice,$value);
            // Saved costs age differently now, so every account's offers publish again.
            if($r->action==='price_freshness'){Tld::query()->increment('catalogue_revision');StorefrontCatalogueCache::invalidateAfterCommit();}
        });
    }
    private static function value(string $rule,array $data): mixed
    {
        if($rule==='registrar_privacy'){
            $choice=$data['privacy']??null;
            $key=$data['registrar']??null;
            return is_string($key)&&Profiles::of($key)?->privacy===PrivacyMode::Free&&is_string($choice)&&isset(self::PRIVACY[$choice])?$choice:throw new \DomainException('Choose a privacy setting.');
        }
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
        if ($rule==='registrar_privacy') {
            $key=array_key_first(array_diff_assoc($new,$old));
            if ($key===null) { return null; }
            $label=Profiles::of($key)->name.' '.$label;
            [$old,$new]=[$old[$key],$new[$key]];
        }
        $on=$rule==='reminders'&&($old['enabled']??null)!==($new['enabled']??null)?$new['enabled']??null:$new;
        return is_bool($on)?[$label.' turned '.($on?'on':'off'),null]
            :[$label.' changed',(self::describe($rule,$old)??'Couldn’t read').' → '.(self::describe($rule,$new)??'Couldn’t read')];
    }
}
