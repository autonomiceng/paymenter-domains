<?php
// Real native pages and stored catalogue facts are the affected boundaries; a pure codec stub cannot prove page safety.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PricingRule, PricingRules};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\{ListTlds,ViewTld};
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Models\{Price,SalesPolicy,Tld};
extract(commerceFixture());tldPanel();pinStaffClock($now);$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);$t=$tlds[0];
$failures=[];$case=static function(string $name,Closure $check)use(&$failures):void{try{$check();}catch(Throwable $e){$failures[]=$name.': '.substr($e->getMessage(),0,220);echo 'FAIL '.$name.': '.substr($e->getMessage(),0,220)."\n";}};
$original=$t->getRawOriginal();
$case('malformed intent renders safely',function()use($t,$actor){
    DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_intent'=>'{"sell":']);
    $fact=TldFacts::snapshot($t->fresh());expect($fact['unreadable'],'Malformed row is unreadable');
    Livewire::actingAs($actor)->test(ListTlds::class)->assertSee('.com');
    Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->assertSee('Not set');
    $own=TldFacts::accounts($t->fresh(),Staff::requireView())[0];expect(($own['register']['value']??null)==='Missing','The account prices render the malformed row');
});
DB::table('domains_tlds')->where('id',$t->id)->update($original);
$case('unread feed retains real account cause',function()use($t,$now){
    DB::table('domains_prices')->where('server_id',$t->server_id)->delete();
    DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_retained_annual_retail'=>null,'updated_at'=>$now->modify('-1 hour'),'created_at'=>$now->modify('-1 hour')]);
    DB::table('domains_sales_policies')->where('tld',$t->tld)->update(['updated_at'=>$now->modify('-1 hour'),'created_at'=>$now->modify('-1 hour')]);
    $queue=['server_id'=>$t->server_id,'account_fingerprint'=>$t->account_fingerprint];
    foreach(['read_deadline','catalogue_call_capacity','account_unavailable'] as $failure){
        DB::table('domains_accounts')->where($queue)->update(['offer_work'=>OfferState::json(['feed_due'=>$now->getTimestamp()+3600]),'offer_feed_succeeded_at'=>null,'offer_feed_failure'=>$failure]);
        $fact=TldFacts::snapshot($t->fresh());$state=TldFacts::priceState($fact);
        expect(str_contains($state['cause'],'Price feed not read yet: '.TldFacts::syncCause($failure)),'Unread feed names '.$failure.': '.$state['cause']);
        same('danger',$state['tone'],'Selected unread cost stays red');
        same('Check registrar account',$fact['sales']['reason'],'Account blocker is not overridden');
    }
    DB::table('domains_accounts')->where($queue)->update(['offer_feed_succeeded_at'=>$now->getTimestamp()-7200]);
    $fact=TldFacts::snapshot($t->fresh());expect(!str_contains(TldFacts::priceState($fact)['cause'],"Not in the registrar's price feed"),'Success before selection is not proof of absence');
    DB::table('domains_accounts')->where($queue)->update(['offer_feed_succeeded_at'=>$now->getTimestamp(),'offer_feed_failure'=>null]);
    $fact=TldFacts::snapshot($t->fresh());expect(str_contains(TldFacts::priceState($fact)['cause'],"Not in the registrar's price feed; not for sale"),'Success after selection proves a feed gap');
    DB::table('domains_sales_policies')->where('tld',$t->tld)->update(['updated_at'=>null,'created_at'=>null]);
    $fact=TldFacts::snapshot($t->fresh());expect(str_starts_with(TldFacts::priceState($fact)['cause'],'Price feed not read yet: Check registrar account.'),'A missing legacy selection timestamp cannot prove a feed gap');expect(!str_contains($fact['sales']['reason']??'',"Not in the registrar's price feed"),'Legacy sales status does not claim an unproved feed gap');
});
DB::table('domains_tlds')->where('id',$t->id)->update($original);
foreach(['markup_percent','fixed','default'] as $kind){$case('invalid '.$kind.' wording',function()use($t,$kind,$actor){
    $rule=[...PricingRule::DEFAULT,'mode'=>$kind==='fixed'?'fixed':'markup_percent','markup'=>'invalid'];
    if($kind==='fixed'){$rule['fixed']=['register'=>'0','renew'=>'0','transfer'=>'0'];}
    if($kind==='default'){fixtureBusinessChoice(PricingRules::KEY,$rule);$intent=[];}
    else{$intent=['pricing_rule'=>$rule];}
    DB::table('domains_tlds')->where('id',$t->id)->update(['catalogue_intent'=>OfferState::json($intent)]);
    $fact=TldFacts::snapshot($t->fresh());$cause=TldFacts::priceState($fact)['cause'];
    $want=$kind==='markup_percent'?'markup':$kind;$fixed=TldFacts::ruleProblem(['invalid_rule_kind'=>'fixed']);
    same([$want,true],[$fact['invalid_rule_kind']??null,str_starts_with($cause,TldFacts::ruleProblem(['invalid_rule_kind'=>$want]))],'Correct rule kind: '.$cause);
    if($kind!=='fixed'){expect(!str_contains($cause,$fixed)&&!str_contains($fact['sales']['reason'],$fixed),'Markup/default do not pretend to be fixed');}
    $own=TldFacts::accounts($t->fresh(),Staff::requireView())[0];expect(($own['register']['value']??null)==='Missing'&&($own['fix']['url']??'')!==''&&($own['fix']['label']??null)===($kind==='default'?'Edit default pricing':'Edit prices'),'Invalid rule keeps a repair link');
    $page=Livewire::actingAs($actor)->test(ViewTld::class,['record'=>$t->id])->mountAction('override')->call('$refresh');
    $modal=$page->effects['partials']['action-modals.0']??'';expect(str_contains(html_entity_decode($modal,ENT_QUOTES|ENT_HTML5),TldFacts::ruleProblem(['invalid_rule_kind'=>$want],'override')),'Modal names its actual invalid rule');
});DB::table('domains_tlds')->where('id',$t->id)->update($original);fixtureBusinessChoice(PricingRules::KEY,PricingRule::DEFAULT);}
expect($failures===[],implode("\n",$failures));$nativeSuccessful=true;echo "Independent review state regressions passed.\n";
