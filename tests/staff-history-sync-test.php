<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real encrypted models and native Filament rendering are the affected boundaries.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/offer-commerce.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{StaffCatalogue,StaffCommands,Writer,Projection,OfferState};
use Paymenter\Extensions\Servers\Domains\Models\{Tld,Price};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(offerCommerceFixture());tldPanel();pinStaffClock($now);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$source=new StaffCatalogue($ports,$clock);$t=$tlds[0]->fresh();

$commands=new StaffCommands(new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true));
$review=new Review($actor->id,$binding->serverId,$t->id,'override',Review::ticket($actor->id,$binding->serverId,$t->id,'override',StaffCommands::stamp($binding->serverId,$t->id)),'Keep this staff price edit');
$commands->run($review,['mode'=>'fixed','fixed_register'=>'12.00','fixed_renew'=>'14.00','fixed_transfer'=>'13.00']);
$server=App\Models\Server::findOrFail($binding->serverId);
// A completed reviewed sync is a staff action, separate from its per-TLD feed rows.
DB::transaction(function()use($server,$now):void {
    Review::append($server,['key'=>'reviewed-sync','actor_id'=>null,'at'=>$now->format(DATE_ATOM),'action'=>Review::ACTIONS['import'],'phase'=>'completed','input'=>['endings'=>['com']],'before'=>[],'after'=>[]]);
});
// A bulk sync crosses several encrypted archive batches, as hundreds of TLDs do in the demo.
DB::transaction(function()use($server,$now):void {
    for($i=0;$i<300;$i++){
        Review::append($server,['key'=>'sync-'.$i,'actor_id'=>null,'at'=>$now->modify('+1 minute')->format(DATE_ATOM),'action'=>'catalogue_feed','phase'=>'completed','tld'=>'sync'.$i,'before'=>[],'after'=>[],'input'=>['observations'=>str_repeat('synthetic cost ',30)]]);
    }
});
$history=TldFacts::history($server->id,$t->id);
expect(is_array($history)&&in_array('Keep this staff price edit',array_column($history,'reason'),true),'A staff price save stays in its TLD History after bulk sync archive rollover');
Livewire\Livewire::actingAs($actor)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld::class,['record'=>$t->id])->assertSee('Keep this staff price edit');
// Both clocks describe real instants; their offset spellings must not decide order.
$entry=collect(Review::historyRows($server))->first(fn($row)=>$row['action']===Review::ACTIONS['override']);
DB::transaction(function()use($server,$entry):void {
    Review::append($server,[...$entry,'key'=>'offset-newer','at'=>'2026-11-05T03:00:00-07:00','reason'=>'Newer offset entry']);
    Review::append($server,[...$entry,'key'=>'utc-older','at'=>'2026-11-05T09:00:00+00:00','reason'=>'Older UTC entry']);
});
$ordered=array_values(array_filter(TldFacts::history($server->id,$t->id),fn($row)=>in_array($row['reason'],['Newer offset entry','Older UTC entry'],true)));
same(['Newer offset entry','Older UTC entry'],array_slice(array_column($ordered,'reason'),0,2),'History orders different offsets by their actual instants');
foreach([null,$t->id] as $scope){
    expect(collect(TldFacts::history($server->id,$scope))->contains(fn($row)=>$row['change']==='Prices synced'&&$row['reason']===''),'Reviewed price sync remains in staff History after later feed entries');
}
// A price read keeps how many costs it saw and only the costs it changed. One that changed none writes nothing.
$read=static function(array $totals)use($ports,$binding,$clock,$server):?array {
    $clock->instant=$clock->instant->modify('+1 minute');$costs=[];$last=Illuminate\Support\Facades\DB::table('domains_events')->max('id');
    foreach($totals as $action=>$total){$costs[]=new Paymenter\Extensions\Servers\Domains\Catalogue\Cost($action,1,true,$total,Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->instant,$clock->instant->modify('+1 day'));}
    $q=new Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['net'],'register');
    $ports->apply(new Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'net',$costs),$ports->readOffers($q,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
    $rows=DB::table('domains_events')->where('id','>',$last)->get();same(true,$rows->count()<2,'One read writes at most one entry');
    return $rows->isEmpty()?null:Paymenter\Extensions\Servers\Domains\Audit\Audit::details($rows[0])['input'];
};
$totals=['register'=>'8.0000','renew'=>'8.0000','transfer'=>'8.0000'];
$first=$read($totals);same([3,3],[$first['observed'],count($first['observations'])],'The first read keeps every cost');
same(null,$read($totals),'A read that repeats every cost keeps nothing');
$second=$read([...$totals,'renew'=>'9.0000']);
same([3,['renew:1'=>'9.0000']],[$second['observed'],array_map(static fn($cost)=>$cost['total'],$second['observations'])],'A later read keeps only the cost that changed');
$nativeSuccessful=true;echo "Staff edit survives syncs in History and Activity.\n";
