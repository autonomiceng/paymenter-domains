<?php
// Native command regression: Allow checkboxes are deliberate sales intent, including a stopped offer.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,Intent,OfferState,Projection,Query,StaffCatalogue,StaffCommands,Writer};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(commerceFixture());tldPanel();pinStaffClock($now);
$t=$tlds[0];$binding=AccountBindings::binding(Account::where('server_id',$t->server_id)->sole());
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$revision=static fn()=>$ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0]->revision;
$ports->apply(Edit::override($binding,'com',new Intent(sell:false,stops:['register','transfer'])),$revision());
$ports->apply(Edit::seller($binding,'com',[]),$revision());
$commands=new StaffCommands(new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true));
$r=new Review($actor->id,$t->server_id,$t->id,'seller',Review::ticket($actor->id,$t->server_id,$t->id,'seller',StaffCommands::stamp($t->server_id,$t->id)),'Resume sales on this registrar');
$commands->run($r,['seller'=>$t->server_id,'register'=>true,'transfer'=>true]);
foreach(['register','transfer'] as $action){
    $offer=$ports->readOffers(new Query($binding,['com'],$action),Context::Staff)[0];
    same(true,$offer->available,'Allow '.$action.' makes the stopped TLD purchasable: '.$offer->reason);
}
$registration=$ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0];
$nativePrice=$native->product($t->fresh(),'register')->plans()->where('billing_period',1)->sole()->prices()->where('currency_code','USD')->sole()->price;
same(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($registration->retail),\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($nativePrice),'The native order price matches the now-sellable offer');
// Replay the actual inherited-Off state, as well as the explicit stop above.
$defaults=Account::where('server_id',$t->server_id)->value('catalogue_defaults');
$ports->apply(Edit::override($binding,'com',new Intent(sell:null)),$revision());
$r=new Review($actor->id,$t->server_id,$t->id,'seller',Review::ticket($actor->id,$t->server_id,$t->id,'seller',StaffCommands::stamp($t->server_id,$t->id)),'Start inherited stopped sales');
$commands->run($r,['seller'=>$t->server_id,'register'=>false,'transfer'=>true]);
same(true,$ports->readOffers(new Query($binding,['com'],'transfer'),Context::Staff)[0]->available,'Allow transfers starts the inherited-Off TLD');
same(false,$ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0]->available,'Unchecked registrations stay off');
same($defaults,Account::where('server_id',$t->server_id)->value('catalogue_defaults'),'Starting one TLD never changes account defaults');
// Missing independent terms stay missing; this intent change must not invent sales evidence.
$enomFacts = OfferState::decode($t->fresh()->catalogue_facts);
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>null]);
$ports->apply(Edit::override($binding,'com',new Intent(sell:false)),$revision());
$r=new Review($actor->id,$t->server_id,$t->id,'seller',Review::ticket($actor->id,$t->server_id,$t->id,'seller',StaffCommands::stamp($t->server_id,$t->id)),'Start sales pending registrar terms');
$commands->run($r,['seller'=>$t->server_id,'register'=>true,'transfer'=>false]);
$decision=$ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0];
same([false,'unknown_facts'],[$decision->available,$decision->reason],'Sales waits on real registrar terms, rather than staying stopped or inventing evidence');
same(null,$t->fresh()->catalogue_facts,'Staff Allow cannot supply registrar facts');
// Enom still inherits Sell when NameSilo takes registration. A known requirement still blocks a switch back.
$other = $tlds[1];
// Keep the registrar cost but remove the published registration price, as on a never-selected account.
$plan = $native->annualPlan($native->product($other, 'register'));
$plan->prices()->where('currency_code', 'USD')->delete();
$catalogue = new StaffCatalogue($ports, $clock);
$registrationState = static fn () => TldFacts::priceState(TldFacts::snapshot($other->fresh(), catalogue: $catalogue), 'register', refresh: false);
$alternate = $registrationState();
$intent = OfferState::decode($other->fresh()->catalogue_intent);
DB::table('domains_tlds')->where('id', $other->id)->update(['catalogue_intent'=>OfferState::json([...$intent, 'pricing_rule'=>['mode'=>'invalid']])]);
$invalid = $registrationState();
DB::table('domains_tlds')->where('id', $other->id)->update(['catalogue_intent'=>OfferState::json($intent)]);
expect($invalid['missing'] && $invalid['cause'] !== null, 'An invalid rule still needs repair on the alternate registrar');
$moveReason = 'Change registration seller';
$moveCounts = static fn () => array_map(static fn ($row) => collect(TldFacts::history($row->server_id, $row->id))
    ->where('reason', $moveReason)->count(), [$t, $other]);
$reviewSeller = static fn () => new Review($actor->id, $t->server_id, $t->id, 'seller',
    Review::ticket($actor->id, $t->server_id, $t->id, 'seller', StaffCommands::stamp($t->server_id, $t->id)),
    $moveReason);
$commands->run($reviewSeller(), ['seller'=>$other->server_id, 'register'=>true, 'transfer'=>false]);
$policy = DB::table('domains_sales_policies')->where('tld', 'com');
$workingSeller = (array) $policy->sole();
same($other->server_id, $workingSeller['server_id'], 'The other registrar takes new registrations');
same([false, false, null, [1, 1]], [$alternate['money'], $alternate['missing'], $alternate['cause'], $moveCounts()],
    'An unpublished alternate needs no price repair and each account shows the move once');
same(true, $registrationState()['money'], 'Selecting the alternate publishes the registration price');
$enomFacts['requiresNameservers'] = true; // No site default nameservers can be sent.
DB::table('domains_tlds')->where('id', $t->id)->update(['catalogue_facts'=>OfferState::json($enomFacts)]);
$disabled = TldRegistrar::choices($t->id, true, false)[$t->server_id]['disabled'];
commerceReject(fn () => $commands->run($reviewSeller(), ['seller'=>$t->server_id, 'register'=>true, 'transfer'=>false]));
same([1, 1], $moveCounts(), 'A refused move adds no history');
same($workingSeller, (array) $policy->sole(), 'Refused change preserves the working registrar and actions');
same(true, $disabled, 'The restricted registrar cannot be selected for registration');
$refusal = new DomainException('Explicit verified widening required.');
$selection = ['seller'=>$t->server_id, 'register'=>true, 'transfer'=>false];
foreach ([true, false] as $canEditDns) {
    $actor->role->update(['permissions'=>array_values(array_diff(array_keys(Staff::permissions()), $canEditDns ? [] : [SiteDnsDefault::MANAGE]))]); nextRequest();
    $fix = SiteDnsDefault::fix($canEditDns);
    expect(str_contains(TldRegistrar::choices($t->id, true, false)[$t->server_id]['reason'], $fix), 'Registrar choice names the available nameserver template fix');
    expect(str_contains(TldRegistrar::refusal($refusal, $selection, $t->id), $fix), 'Refused seller change names the available nameserver template fix');
}
$actor->role->update(['permissions'=>array_keys(Staff::permissions())]);
$plan->prices()->where('currency_code', 'USD')->delete();
$missing = $registrationState();
expect($missing['missing'] && $missing['cause'] !== null, 'The same gap on the selected registrar needs repair');
// A newer observation lifts the nameserver hold and allows only transfers.
$enomFacts['requiresNameservers'] = false;
$enomFacts['terms']['register'] = [];
DB::table('domains_tlds')->where('id', $t->id)->update(['catalogue_facts'=>OfferState::json($enomFacts)]);
$choice = TldRegistrar::choices($t->id, false, true)[$t->server_id];
same(false, $choice['disabled'], 'Transfer-only terms allow a transfer-only switch');
same(null, $choice['reason'], 'Fresh acquisition terms need no optional longer-renewal approval');
$commands->run($reviewSeller(), ['seller'=>$t->server_id, 'register'=>false, 'transfer'=>true]);
same([2, 2], $moveCounts(), 'Switching back from the destination page records the move once on each account');
same(true, $ports->readOffers(new Query($binding,['com'],'transfer'),Context::Staff)[0]->available, 'Only the supported transfer goes on sale');
same(false, $ports->readOffers(new Query($binding,['com'],'register'),Context::Staff)[0]->available, 'Registration stays off');

// A current NameSilo price row without registration cannot be selected for new orders.
$siloFacts = OfferState::decode($other->fresh()->catalogue_facts);
$siloFacts['terms']['register'] = [];
DB::table('domains_tlds')->where('id', $other->id)->update(['catalogue_facts'=>OfferState::json($siloFacts)]);
same(true, TldRegistrar::choices($t->id, true, false)[$other->server_id]['disabled'], 'Missing registration terms prevent a sale');
commerceReject(fn () => $commands->run($reviewSeller(), ['seller'=>$other->server_id, 'register'=>true, 'transfer'=>false]));
same(0,$reads->calls,'Changing registrar makes no provider calls');
echo "TLD registrar sales passed.\n";$nativeSuccessful=true;
