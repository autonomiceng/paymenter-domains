<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
require_once __DIR__.'/Support/money-receipt.php';

use App\Models\{BillingAgreement, Credit, Gateway, Invoice, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Facts, OfferState};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, Reads};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;

class PlannedCard extends MoneyReceiptGateway
{
    public static string $when = 'due';
    public static int $reads = 0;
    public function savedCards(User $user, iterable $agreements): array
    {
        self::$reads++;
        $out = [];
        foreach ($agreements as $a) { $out[$a->id] = ['usable'=>true, 'identity'=>self::$when === 'unverified' ? null : 'verified']; }
        return $out;
    }
    public function supportsBillingAgreements(): bool { return Gateway::where('enabled',true)->exists() && self::$when !== 'paused'; }
    public function autoPayTiming(Invoice $invoice): ?array
    {
        $day = $invoice->due_at->format('Y-m-d');
        return match (self::$when) {
            'immediate' => null,
            'unknown' => throw new DomainException,
            'late' => ['day'=>'2027-10-17', 'zone'=>'UTC', 'first_at'=>strtotime('2027-10-17 09:00 UTC')],
            default => ['day'=>$day, 'zone'=>'UTC', 'first_at'=>strtotime($day.' 09:00 UTC')],
        };
    }
}
class_alias(PlannedCard::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
[$d,$binding] = $holder(placeholderComFixtureName('planned-first-placeholder.com'));
[$second] = $holder(placeholderComFixtureName('planned-second-placeholder.com'));
$clock->instant = new DateTimeImmutable('2027-09-23T12:00:00Z');
activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$one = static fn() => Reads::plannedRenewals($user, [$d->id])[$d->id];
$dates = static fn() => array_intersect_key($one(), array_flip(['planned_issue','planned_due','planned_charge']));
$plan = static fn($issue,$due,$charge) => ['planned_issue'=>$issue,'planned_due'=>$due,'planned_charge'=>$charge];
same([], Reads::plannedRenewals($other, [$d->id]), 'Other owners cannot read a plan');
$order = DB::table('orders')->where('id',$d->service->order_id);
$order->update(['user_id'=>$other->id]);
same([], Reads::plannedRenewals($user, [$d->id]), 'The native order must still belong to the same owner');
$order->update(['user_id'=>$user->id]);
same($plan('2027-09-27','2027-10-11',null), $dates(), 'No card attached to the service');
$gateway = Gateway::create(['name'=>'Synthetic', 'extension'=>'AeStripe', 'type'=>'gateway', 'enabled'=>true]);
$card = BillingAgreement::create(['user_id'=>$user->id,'gateway_id'=>$gateway->id,'name'=>'Synthetic','external_reference'=>'fixture']);
foreach ([$d,$second] as $domain) { $domain->service->update(['billing_agreement_id'=>$card->id]); }
$before = Invoice::count();
same($plan('2027-09-27','2027-10-11','2027-10-11'), $dates(), 'domain.planned-renewal: The bill and card follow the current calendar before issue');
PlannedCard::$when = 'immediate';
same('2027-09-27', $one()['planned_charge'], 'A gateway collecting at issue uses the issue day');
PlannedCard::$when = 'paused';
same(['none',null], [$one()['charge_state'],$one()['planned_charge']], 'The gateway takes no payments');
PlannedCard::$when = 'unknown';
same(['unknown',null], [$one()['charge_state'],$one()['planned_charge']], 'An unreadable card calendar cannot name a day');
PlannedCard::$when = 'late';
same(['none',null], [$one()['charge_state'],$one()['planned_charge']], 'A first attempt beyond the collection cutoff is suppressed');
PlannedCard::$when = 'unverified';
same(['unknown',null], [$one()['charge_state'],$one()['planned_charge']], 'A calendar cannot confirm an unverified method');
PlannedCard::$when = 'due';
config(['settings.credits_auto_use'=>true]);
$credit = Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'10.40']);
$cover = ['currency'=>'USD','balance_minor'=>1040,'invoice_minor'=>1040,'charge_without_credit'=>'2027-10-11'];
PlannedCard::$reads = 0;
foreach (Reads::plannedRenewals($user, [$d->id,$second->id]) as $row) {
    same(['none',null,$cover], [$row['charge_state'],$row['planned_charge'],$row['credit_cover']],
        'The same balance can cover either bill, with a card day if another bill spends it first');
}
same(1, PlannedCard::$reads, 'The gateway checks the whole page together');
$second->service->update(['billing_agreement_id'=>null]);
$noCard = Reads::plannedRenewals($user, [$second->id])[$second->id];
same(['none',null], [$noCard['charge_state'],$noCard['credit_cover']], 'Without a saved method credit hides no card day');
$second->service->update(['billing_agreement_id'=>$card->id]);
$credit->update(['amount'=>'10.39']);
same(null, $one()['credit_cover'], 'Partial credit does not suppress collection');
fixtureRules($server, ['issue_days'=>24,'due_days'=>9]);
same($plan('2027-09-24','2027-10-09','2027-10-09'), $dates(), 'A settings change moves the unissued bill and short credit leaves the charge');
$queries = static function ($ids) use ($user) {
    DB::enableQueryLog(); DB::flushQueryLog();
    $rows = Reads::plannedRenewals($user, $ids);
    $count = count(DB::getQueryLog()); DB::disableQueryLog();
    same($ids, array_keys($rows), 'One plan per holding');
    foreach ($rows as $row) { same('2027-10-09', $row['planned_charge'], 'Every card is in the batch'); }
    return $count;
};
same($queries([$d->id]), $queries([$d->id,$second->id]), 'Listing another service and card adds no queries');
[$another] = seedCommerceCatalogue($bindings, $fixturePorts, $clock->now(), \Paymenter\Extensions\Servers\Domains\Data\Environment::Test, 'com', null, ['namesilo'], []);
$fields = ['server_id','registrar_key','account_fingerprint'];
DB::table('domains_domains')->where('id',$second->id)->update($another->only($fields));
// NameSilo TEST checks its local enrollment and credential revision once for the account.
same(true, $queries([$d->id,$second->id]) <= $queries([$d->id]) + 4, 'Processing checks reuse the loaded server and settings on a second registrar');
DB::table('domains_domains')->where('id',$second->id)->update($second->only($fields));
same($before, Invoice::count(), 'Reading creates no invoice');
same([], PlannedCard::$renewalDispatches, 'Forecasting cannot start collection');
$clock->instant = new DateTimeImmutable('2027-10-05T12:00:00Z');
same($plan('2027-10-05','2027-10-12','2027-10-12'), $dates(), 'A late scan preserves the notice period');
$predicted = $one();
$issued = $billing->invoice($d->id);
same($predicted['planned_due'], $issued->due_at->format('Y-m-d'), 'The writer issues with the planned due date');
same($predicted['planned_charge'], Operation::where('invoice_id',$issued->id)->sole()->policy['renewal_auto_pay']['timing']['day'],
    'The writer authorizes the same first charge day');
same('existing_renewal', $one()['reason'], 'An issued invoice has its own payment schedule');
same($plan(null,null,null), $dates(), 'No second invoice for that expiry');

$read = static fn() => Reads::plannedRenewals($user, [$second->id])[$second->id];
$clock->instant = new DateTimeImmutable('2027-10-15T12:00:00Z');
same('too_late', $read()['reason'], 'Too late to issue with notice');
$clock->instant = new DateTimeImmutable('2027-09-25T12:00:00Z');
$change = static fn(array $fields) => DB::table('domains_domains')->where('id',$second->id)->update($fields);
$second->observation = ['renewal_ownership'=>['identity'=>ObservationRecords::identity($second),'owned'=>false]];
$change(['observation'=>$second->getAttributes()['observation']]);
same('departure_review', $read()['reason'], 'A missing registration pauses billing pending confirmation');
$change(['observation'=>$second->getRawOriginal('observation')]);
fixtureRules($server, ['due_days'=>1]);
same('unknown', $read()['state'], 'An unreadable calendar cannot fall back to defaults');
fixtureRules($server, ['due_days'=>9]);
$ending = DB::table('domains_tlds')->where(['server_id'=>$second->server_id,'tld'=>$second->tld]);
$ending->update(['catalogue_facts'=>OfferState::encodeFacts(new Facts(['renew'=>[]], [], true, false, false,
    'synthetic',$clock->now(),$clock->now()->modify('+30 days')))]);
same('term_unavailable', $read()['reason'], 'A fresh observation missing the annual term gives no forecast');
activeCommerceFacts($clock->now()->modify('-3 days'), $clock->now()->modify('-1 day'), $fixturePorts);
same(['unknown',null,null,null], [$read()['state'],$read()['planned_issue'],$read()['planned_due'],$read()['planned_charge']], 'Stale facts give no dates');
$preference->set($user, $second->id, false);
same('auto_renew_off', $read()['reason'], 'A known stop still explains why there is no bill');
activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $fixturePorts);
$change(['renewal_policy'=>$second->getRawOriginal('renewal_policy'),'price_mode'=>'complimentary']);
same('complimentary', $read()['reason'], 'A free renewal has no customer bill');
$change(['price_mode'=>'standard','provider_expires_at'=>null]);
same('unknown', $read()['state'], 'No confirmed term');
foreach (['other_registrar'=>'transferred_away','deleted'=>'deleted'] as $reason=>$expected) {
    $second->renewal_policy = ['departure'=>['reason'=>$reason]];
    $change(['status'=>'departed','renewal_policy'=>$second->getAttributes()['renewal_policy']]);
    same($expected, $read()['reason'], 'A confirmed departure explains why billing ended');
}
$nativeSuccessful = true;
echo "Planned renewals passed.\n";
