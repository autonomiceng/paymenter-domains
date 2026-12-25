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
    /** Each slot's row in the facts (DomainDecisions::for). A slot that shows takes its row's place. */
    public const ROWS=['expires'=>'Expires','renewal_price'=>'Renewal price','restore_fee'=>'Restore fee','invoice'=>'Open invoice','due'=>'Next invoice','customer'=>'Customer'];
    /** With Status and Customer the head holds five. The price gives way first, then the due day, which its invoice opens. */
    private const GIVE_WAY=['renewal_price','restore_fee','due'];
    /** An invoice is the renewal's once issued, else the order's; its row says the same when it stays a row. */
    public static function invoiceLabel(array $fact): string { return ($fact['renewal']??true)?DomainSheet::SLOTS['invoice']:'Invoice'; }
    /** The slots the head shows, the customer last. One that needs staff, with no value or something to add, stays a row.
     * @param array<string,array> $facts @param list<string> $keys the sheet's slots @param ?string $verifyBy the day the registrar suspends an unverified email @return array<string,array> */
    public static function of(Domain $d, array $facts, array $keys, ?string $verifyBy=null): array
    {
        $slots=[];
        foreach ($keys as $slot) {
            $fact=$facts[self::ROWS[$slot]??'']??null;
            if (!is_string($fact['value']??null)||($fact['tone']??null)!==null||$slot!=='invoice'&&($fact['sub']??null)!==null||$slot==='due'&&!isset($fact['due'])) { continue; }
            $expiry=$d->provider_expires_at?->format('Y-m-d');$past=isset($fact['due'])&&StaffTime::pastDue($fact['due'],app(Clock::class)->now());
            $slots[$slot]=['url'=>$fact['url']??null,'label'=>match ($slot) { 'expires'=>DomainPage::expiryLabel(BillingCalendar::daysLeft($expiry,app(Clock::class)->now())),'invoice'=>self::invoiceLabel($fact),default=>DomainSheet::SLOTS[$slot] },
                'state'=>match ($slot) { 'invoice'=>$fact['state'],'due'=>$past?'past_due':null,default=>null },'date'=>$slot==='expires'?$expiry:$fact['due']??null,'value'=>match ($slot) {
                'invoice'=>$fact['value'].' ('.$fact['sub'].')',
                'due'=>StaffTime::day($fact['due']).($past?', Past due':''),
                default=>$fact['value'],
            }];
        }
        if (($day=StaffTime::calendarDay($verifyBy))!==null) { $slots['verify_by']=['url'=>null,'label'=>DomainPage::VERIFY_BY,'state'=>null,'date'=>$day->format('Y-m-d'),'value'=>StaffTime::day($day)]; }
        foreach (self::GIVE_WAY as $slot) { if (count($slots)>3) { unset($slots[$slot]); } }
        $customer=$facts['Customer']??null;
        return is_string($customer['value']??null)?[...$slots,'customer'=>['url'=>$customer['url'],'label'=>self::ROWS['customer'],'state'=>null,'date'=>null,'value'=>$customer['value']]]:$slots;
    }
}
