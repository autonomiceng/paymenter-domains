<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\{ListTlds,ViewTld};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,FactsObserved,OfferState,PricedFeed,StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
extract(offerCommerceFixture());tldPanel();pinStaffClock($now);staffSalesFixture();
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);$t=$tlds[0]->fresh();
// Keep real catalogue snapshots while the synthetic fixture supplies local account readiness.
StaffCatalogue::routed();$routing=new ReflectionProperty(CallerRouting::class,'active');$active=$routing->getValue();
$originalActive=$active;
$feed=new class implements PricedFeed {
    public int $calls=0;
    public function priceReads():int{return 1;}
    public function factsReads():int{return 1;}
    public function prices(RequestContext $context):iterable {++$this->calls;throw new RuntimeException('Synthetic offline catalogue failure');yield;}
    public function facts(string $tld,RequestContext $context):FactsObserved {++$this->calls;throw new RuntimeException('Synthetic offline terms failure');}
};
$feedFactories=0;
$work=new OfferWork($ports->writer(),$clock,new AccountReadBudget($clock,25,25),static function()use($feed,&$feedFactories):PricedFeed{++$feedFactories;return $feed;},static fn()=>25);
$active[StaffCatalogue::class]=new StaffCatalogue($ports,$clock,$work,static fn()=>true);$routing->setValue(null,$active);
try {
$facts=$t->catalogue_facts;$queue=DB::table('domains_accounts')->where('server_id',$binding->serverId);
$state=['failed_at'=>$now->getTimestamp()-120,'failure'=>'read_failed','due_at'=>$now->getTimestamp()+120];
$save=static function(array $state)use($queue):void{$queue->update(['offer_work'=>OfferState::json(['facts'=>['com'=>$state]])]);};
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>null]);$save($state);
same(TldFacts::TERMS_FAILED,TldFacts::snapshot($t->fresh())['sales']['reason'],'A current failed terms read is named: '.json_encode(TldFacts::snapshot($t->fresh())['sales']));
Livewire::actingAs($actor)->test(ListTlds::class)->assertSee(TldFacts::TERMS_FAILED);
Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->assertSee(TldFacts::TERMS_FAILED);
// A successful read clears failure but deliberately retains the historical failed_at.
$state['failure']=null;$state['succeeded_at']=$now->getTimestamp();$save($state);
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>$facts]);
same(['For sale',null],[TldFacts::snapshot($t->fresh())['sales']['label'],TldFacts::snapshot($t->fresh())['sales']['reason']],'Recovered fresh terms restore sale availability without a reason');
$stale=OfferState::decode($facts);$stale['observedAt']=$now->modify('-2 days')->format(DATE_ATOM);$stale['freshUntil']=$now->modify('-1 day')->format(DATE_ATOM);
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>OfferState::json($stale)]);
same('Set to sell; checking registrar terms',TldFacts::snapshot($t->fresh())['sales']['reason'],'Later stale terms do not revive a resolved failure');
Livewire::actingAs($actor)->test(ListTlds::class)->assertSee('Set to sell; checking registrar terms')->assertDontSee(TldFacts::TERMS_FAILED);
// Expired terms are out of date, not unreadable: beside another sale reason the notice names a different cause than missing terms.
$termsNote=static function()use($actor,$t):string{$page=Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->instance();
    foreach(['sales'=>['label'=>'Not for sale','tone'=>'gray','reason'=>'Prices not published','invalid'=>false,'kind'=>null],'snap'=>['selected'=>true]] as $key=>$value){(new ReflectionProperty($page,$key))->setValue($page,$value);}
    return (string)(new ReflectionMethod($page,'saleReason'))->invoke($page);};
$staleNote=$termsNote();DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>null]);$missingNote=$termsNote();
$classify=static fn(string $notice):array=>[
    'prices_unpublished'=>str_starts_with($notice,'Prices not published. '),
    'terms_stale'=>str_contains($notice,'Registrar terms are out of date.'),
    'terms_unreadable'=>str_contains($notice,"Registrar terms couldn't be read."),
];
same(['prices_unpublished'=>true,'terms_stale'=>true,'terms_unreadable'=>false],$classify($staleNote),'Expired terms notice names the stale cause');
same(['prices_unpublished'=>true,'terms_stale'=>false,'terms_unreadable'=>true],$classify($missingNote),'Missing terms notice names the unreadable cause');
DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_facts'=>OfferState::json($stale)]);
Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->assertSee('Set to sell; checking registrar terms');
same(0,$reads->calls,'Staff guidance never resolves a registry reader');
same([0,0],[$feedFactories,$feed->calls],'Staff list and detail guidance never resolve or read the catalogue feed');
// The same production worker can reach the offline feed, so the zero-call control observes a live path.
$work->sync($binding);$work->accountTurn($binding->serverId);
expect($feedFactories>0&&$feed->calls>0,'The actual catalogue worker reaches the synthetic feed counter');
} finally {$routing->setValue(null,$originalActive);}
$nativeSuccessful=true;echo "Recovered terms do not revive old failures.\n";
