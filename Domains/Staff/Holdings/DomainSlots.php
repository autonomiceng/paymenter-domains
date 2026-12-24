<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainSheet, StaffTime};
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
/** The slots under a staff domain page's title, by the customer's keys (DomainSheet::SLOTS). */
final class DomainSlots
{
    /** Each slot's row in the facts (DomainDecisions::for). */
    public const ROWS=['expires'=>'Expires','renewal_price'=>'Renewal price','restore_fee'=>'Restore fee','invoice'=>'Open invoice','due'=>'Next invoice','auto_pay'=>'Auto Pay'];
    /** The slots the head shows. One that needs staff, with no value or something to add, stays a row.
     * @param array<string,array> $facts @param list<string> $keys the sheet's slots @return array<string,array> */
    public static function of(Domain $d, array $facts, array $keys): array
    {
        $slots=[];
        foreach ($keys as $slot) {
            $fact=$facts[self::ROWS[$slot]??'']??null;
            if (!is_string($fact['value']??null)||($fact['tone']??null)!==null||$slot!=='invoice'&&($fact['sub']??null)!==null||$slot==='due'&&!isset($fact['due'])) { continue; }
            $expiry=$d->provider_expires_at?->format('Y-m-d');$past=isset($fact['due'])&&StaffTime::pastDue($fact['due'],app(Clock::class)->now());
            $slots[$slot]=['url'=>$fact['url']??null,'label'=>$slot==='expires'?DomainPage::expiryLabel(BillingCalendar::daysLeft($expiry,app(Clock::class)->now())):DomainSheet::SLOTS[$slot],
                'state'=>match ($slot) { 'invoice'=>$fact['state'],'due'=>$past?'past_due':null,'auto_pay'=>$facts['Open invoice']['covers']?'on':'off',default=>null },'date'=>$slot==='expires'?$expiry:$fact['due']??null,'value'=>match ($slot) {
                'invoice'=>$fact['value'].' ('.$fact['sub'].')',
                'due'=>StaffTime::day($fact['due']).($past?', Past due':''),
                default=>$fact['value'],
            }];
        }
        return $slots;
    }
}
