<?php
// Native events, rollback and retained queue claims need the installed fixture. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/commerce.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost,OfferState,Projection,CatalogueActivation,Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee,NativeCatalogue};
extract(commerceFixture());$server=(int)$tlds[0]->server_id;$budget=new AccountReadBudget($clock,48);
require __DIR__.'/Support/runtime-health-publication.php';
$first=$unpublished($tlds[0],'guardaa');$later=$unpublished($tlds[0],'guardab');
$current=true;$tripped=false;$generation=CatalogueActivation::generation();
$guard=static function()use(&$current,$generation):void {
    if(!$current||CatalogueActivation::generation()!==$generation){throw new DomainException('Synthetic obsolete publication authority.');}
};
$worker=new OfferWork(new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true),
    $clock,$budget,static fn()=>$feed,static fn()=>0,generation:$generation,guard:$guard);
App\Models\Product::creating(static function($product)use($first,&$current,&$tripped):void {
    if(!$tripped&&$product->slug===NativeCatalogue::slug($first,'register')){
        $tripped=true;$current=false;throw new RuntimeException('Synthetic failed publication.');
    }
});
$products=DB::table('products')->orderBy('id')->get()->toJson();$prices=DB::table('domains_prices')->orderBy('id')->get()->toJson();
try{$worker->accountTurn($server);expect(false,'Obsolete authority must stop the publication turn');}
catch(DomainException $error){same('Synthetic obsolete publication authority.',$error->getMessage(),'A projection failure cannot swallow the current authority refusal');}
expect($tripped,'The authority change occurs inside a real failed native publication');
same($products,DB::table('products')->orderBy('id')->get()->toJson(),'Failed native publication and later rows write no products');
same($prices,DB::table('domains_prices')->orderBy('id')->get()->toJson(),'Refused turn preserves every observed price byte');
$queue=DB::table('domains_accounts')->where('server_id',$server)->sole();
same([null,0],[$queue->offer_claim,(int)$queue->offer_lease],'Refused work releases only its owned claim');
same(null,$native->product($later,'register'),'No later TLD publishes after authority changes');
$current=true;$clock->instant=$clock->now()->modify('+61 seconds');$worker->accountTurn($server);$worker->accountTurn($server);
expect($native->product($first,'register')!==null,'A later authorized turn retries the rolled-back TLD');
expect($native->product($later,'register')!==null,'A later authorized turn publishes the remaining TLD');
// A saved publication marker that can't be read is republished, not a stop for the account's whole scan.
foreach(['{broken','null'] as $marker){
    DB::table('domains_tlds')->where('id',$first->id)->update(['catalogue_published_revision'=>$marker]);
    $clock->instant=$clock->now()->modify('+61 seconds');$worker->accountTurn($server);
    expect(OfferState::currentPublication(DB::table('domains_tlds')->where('id',$first->id)->value('catalogue_published_revision')),'A later turn republishes the TLD with an unreadable marker: '.$marker);
}
// A native plan changed in the database refuses one saved feed row. The next TLD still gets its prices.
$plan=DB::table('plans')->where('id',$native->product($first,'register')->plans()->orderBy('id')->value('id'));$plan->update(['type'=>'one-time']);
$observed=$clock->now();
$row=static fn(string $tld)=>OfferState::json(['tld'=>$tld,'costs'=>[OfferState::encodeCost(new Cost('register',1,true,'9.1200',
    Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$observed,$observed->modify('+1 day')))]]);
$binding=Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server)->sole());
$account=static fn()=>DB::table('domains_accounts')->where('server_id',$server);
$cost=static fn($t)=>OfferState::savedCost(OfferState::query('domains_prices')->where(['server_id'=>$server,'tld'=>$t->tld,'action'=>'register','term'=>1])->first())?->total;
$account()->update(['offer_work'=>OfferState::json([...OfferState::decode($account()->value('offer_work')),'catalogue_generation'=>$generation,'pending'=>[$row('guardaa'),$row('guardab')]])]);
$turn=static fn():string=>$worker->accountTurn($server);
$turn();
same('9.1200',(string)$cost($later),'A refused TLD does not keep the next one from its saved prices');
expect((string)$cost($first)!=='9.1200','The refused TLD keeps its earlier cost');
$status=$worker->status($binding);
same([0,['guardaa']],[$status['remaining'],$status['tlds']],'The account names the TLD whose prices were not saved');
expect(!empty($status['failure'])&&empty($worker->status($binding,'guardab')['failure']),'Only the refused TLD reports the failure');
// A failure that stops the whole account shows on every TLD, also while one TLD waits for its own retry.
fixtureBusinessChoice(CardFee::KEY,[]);
try{$turn();$stopped=null;}catch(InvalidArgumentException $e){$stopped=$e;}
expect($stopped!==null&&!empty($worker->status($binding,'guardab')['failure'])&&!empty($worker->status($binding,'guardaa')['failure']),'Every TLD reports the account failure');
fixtureClearBusinessChoice(CardFee::KEY);$turn();
expect(empty($worker->status($binding,'guardab')['failure'])&&!empty($worker->status($binding,'guardaa')['failure']),'After a good turn only the refused TLD still waits');
$plan->update(['type'=>'recurring']);$turn();
expect((string)$cost($first)!=='9.1200','The refused TLD waits before its next try');
$clock->instant=$clock->now()->modify('+11 minutes');$turn();
same('9.1200',(string)$cost($first),'The refused TLD is saved from the same read once its plan is repaired');
expect(empty($worker->status($binding)['failure']),'A saved retry clears the failure');
$nativeSuccessful=true;echo "Local publication failures preserve account authority and durable recovery\n";
