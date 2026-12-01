<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real reviewed staff save and native publication: a rule-only unit test cannot prove recovery.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Edit,OfferState,Pricing,Query,StaffCommands};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Services\StaffSettingsReview as Review;

extract(offerCommerceFixture());tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$t=Tld::findOrFail($tlds[0]->id);$intent=OfferState::decode($t->catalogue_intent);unset($intent['pricing_rule']);
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_intent'=>OfferState::json([...$intent,'pricing_rule'=>['mode'=>'fixed','round_up'=>'none']]),
    'catalogue_published_revision'=>null]);
try{Pricing::rule($t->fresh());expect(false,'Missing fixed prices must be refused');}
catch(InvalidArgumentException $error){same('Enter all three prices, at least $0.01 each.',$error->getMessage(),'The fixture reaches the fixed price refusal');}
// Saving retained renewal retail must not reopen stale acquisition retail under an unreadable own rule.
$query=new Query($binding,[$t->tld],'register');
$revision=$ports->readOffers($query,Context::Staff)[0]->revision;
$ports->apply(Edit::retainRenewal($binding,$t->tld,'15.00'),$revision);
same(null,$t->fresh()->catalogue_published_revision,'Retained renewal edits keep unreadable custom pricing unpublished');
foreach(['register','transfer'] as $action){
    same(false,$ports->readOffers(new Query($binding,[$t->tld],$action),Context::Public)[0]->available,
        'Retained renewal edits cannot reopen '.$action.' under an unreadable rule');
}
same('15.00',OfferState::money($t->fresh()->catalogue_retained_annual_retail,2),'The retained renewal edit still saves');
$staff=new StaffCommands($ports->writer(),$bindings,static fn()=>null);
$review=static fn()=>new Review($actor->id,$binding->serverId,$t->id,'override',
    Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id)),
    'Replace unreadable fixed pricing with reviewed fixed prices');
$prices=['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed_register'=>'12.00','fixed_renew'=>'14.00','fixed_transfer'=>'13.00'];
$before=StaffCommands::stamp($binding->serverId,$t->id);
try{$staff->run($review(),[...$prices,'fixed_register'=>null]);expect(false,'Replacement must still validate all three new prices');}
catch(DomainException|InvalidArgumentException){}
same($before,StaffCommands::stamp($binding->serverId,$t->id),'An invalid replacement changes no rule, publication or review state');
$result=$staff->run($review(),$prices);
same(1,$result['published'],'A staff save replaces the unreadable fixed rule and publishes');
same([],$result['failed'],'Recovery has no failed TLD');
same(['register'=>'12.00','renew'=>'14.00','transfer'=>'13.00'],Pricing::rule($t->fresh())['fixed'],'The new three prices replace the unreadable rule');
same($intent,array_diff_key(OfferState::decode($t->fresh()->catalogue_intent),['pricing_rule'=>true]),'Repair preserves sales intent and term stops');
$published=OfferState::decode($t->fresh()->catalogue_published_revision);
same(get_object_vars($ports->readOffers(new Query($binding,[$t->tld],'register'),Context::Staff)[0]->revision),$published,'The repaired offer has a current publication revision');
same('$12.00',$storefront->offer('com','register',1)['price'],'A previously sold TLD resumes at the reviewed registration price');
same('14.00',OfferState::money($t->fresh()->catalogue_retained_annual_retail,2),'The valid save also publishes annual renewal pricing');
same(0,$reads->calls,'Repair and publication resolve no provider');
echo "Reviewed Edit prices replaces unreadable fixed pricing and restores publication.\n";
$nativeSuccessful=true;
