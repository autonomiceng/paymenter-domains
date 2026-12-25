<?php
// The annual renewal cost read refuses a missing or stale observation; MIT.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Models\{Price,Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,OfferState,Query};
extract(commerceFixture(true));tldPanel();Carbon\Carbon::setTestNow($now);$t=$tlds[0];
Illuminate\Support\Facades\Auth::setUser(staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]));
$base=Price::where('server_id',$t->server_id)->where('tld','com')->orderBy('id')->get();
$seed=static function(string $ending,?callable $change=null)use($t,$base):Tld{
    $next=$t->replicate();$next->tld=$ending;$next->save();
    foreach($base as $price){
        $copy=$price->replicate();$copy->tld=$ending;$cost=OfferState::decode(costEvidence($copy));
        if($change!==null&&!$change($cost)){continue;}
        $copy->forceFill(costColumns(OfferState::json($cost)));$copy->save();
    }
    return $next;
};
$seed('stale',static function(array &$cost)use($now):bool{$cost['observed_at']=$now->modify('-1 day')->format(DATE_ATOM);$cost['fresh_until']=$now->format(DATE_ATOM);return true;});
$seed('missing',static fn(array $cost):bool=>false);
$b=AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$t->server_id)->sole());
$requireCost=static fn(Tld $row)=>$ports->loadBatch([new Query($b,[$row->tld],'renew',1)],Context::Holder)[0][0]->costPrice($now);
same('8.0000',$requireCost($t)->wholesale,'Normal reads require the real annual renewal observation');
$missing=Tld::where('server_id',$t->server_id)->where('tld','missing')->sole();
tldRefusal(fn()=>$requireCost($missing),'No current normalized cost.');
tldRefusal(fn()=>$requireCost(Tld::where('server_id',$t->server_id)->where('tld','stale')->sole()),'No current normalized cost.');
echo "Renewal cost reads refuse missing and stale observations.\n";$nativeSuccessful=true;
