<?php
// Native observations, publication revisions and retained native prices require the real writer and database.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState,Projection,Retail,Writer};
use Paymenter\Extensions\Servers\Domains\Models\{Price,SalesPolicy,Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(commerceFixture(registrars:['enom']));tldPanel();$target=$tlds[0];
$followers=[$target];
$targetPrices=Price::where('server_id',$target->server_id)->where('tld',$target->tld)->get();
$targetPolicy=SalesPolicy::where('tld',$target->tld)->sole();
foreach(['net','org','biz'] as $ending){
    $sibling=$target->replicate();$sibling->tld=$ending;$sibling->save();$followers[]=$sibling;
    foreach($targetPrices as $price){$copy=$price->replicate();$copy->tld=$ending;$copy->save();}
    $policy=$targetPolicy->replicate();$policy->tld=$ending;
    SalesPolicy::withPolicyWrite(static fn()=>$policy->save());
}
$siblings=array_slice($followers,1);
$actor=staffUser([...array_keys(Staff::permissions()),...array_map(Review::permission(...),array_keys(Review::ACTIONS))]);Auth::setUser($actor);
$writer=new Writer(new Projection($native),$clock,static fn()=>null,static fn()=>true);
$rule=PricingRule::validate(['mode'=>'markup_percent','markup'=>'40','round_up'=>'none']);
$save=static fn()=>$writer->defaultPricing(pricingReview($actor->id),$rule,CardFee::NONE);
$priceRows=static fn(Tld $t)=>DB::table('domains_prices')->where('server_id',$t->server_id)->where('tld',$t->tld)->orderBy('id')->get()->toJson();
$state=static fn(Tld $t)=>[$priceRows($t),$t->fresh()->catalogue_revision,$t->fresh()->catalogue_published_revision];
same(['published'=>4,'failed'=>[],'skipped'=>[]],$save(),'Start with current publications');
$review=pricingReview($actor->id);
DB::flushQueryLog();DB::enableQueryLog();
try{
    $caughtUp=$writer->defaultPricing($review,$rule,CardFee::NONE);
    $queries=DB::getQueryLog();
}finally{DB::disableQueryLog();DB::flushQueryLog();}
same(['published'=>0,'failed'=>[],'skipped'=>[]],$caughtUp,'Caught-up followers need no publication');
$policySelects=count(array_filter($queries,static fn(array $query): bool =>
    str_starts_with(strtolower($query['query']),'select ')&&str_contains($query['query'],'domains_sales_policies')));
echo "Sales policy SELECTs during caught-up save with four followers: $policySelects\n";
foreach(['extra key','stale version','legacy',
    'null','true','1','"invalid"','{broken','{}','{"offer":1}','{"retailRule":'.Retail::VERSION.'}'] as $marker){
    $current=OfferState::decode($target->fresh()->catalogue_published_revision);
    $marker=match($marker){
        'extra key'=>OfferState::json([...$current,'extra'=>1]),
        'stale version'=>OfferState::json([...$current,'retailRule'=>Retail::VERSION-1]),
        'legacy'=>OfferState::json(array_diff_key($current,['retailRule'=>true])),
        default=>$marker,
    };
    DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_published_revision'=>$marker]);
    $siblingsBefore=array_map($state,$siblings);
    // A single-TLD read takes the bad marker as a publication still to come, as the batch read does.
    $single=$ports->readOffers(new \Paymenter\Extensions\Servers\Domains\Catalogue\Query(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$target->server_id)->sole()),[$target->tld],'register'),\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0];
    same([false,'publication_pending'],[$single->available,$single->reason],'A single-TLD read reads a bad marker as publication pending: '.$marker);
    same(['published'=>1,'failed'=>[],'skipped'=>[]],$save(),'An invalid retained marker is repaired by the repeated pricing save: '.$marker);
    $t=$target->fresh();$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$t->server_id)->sole();
    $policy=DB::table('domains_sales_policies')->where('tld',$t->tld)->first();
    same(get_object_vars(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::revision($t,\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($account->catalogue_defaults),$policy)),
        \Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($t->catalogue_published_revision),'The repaired marker contains the complete current revision');
    same($siblingsBefore,array_map($state,$siblings),'Repair leaves healthy siblings unchanged');
    same('8.40',$prices->current($target->server_id,$target->account_fingerprint,'com','register',1,'USD',$now)->retail,'Repair publishes the exact saved default');
}
// The review check, before and after audit snapshots and outcome audit each read policies once.
same(5,$policySelects,'The caught-up save adds one policy SELECT for discovery');
// A marker that names only the current retail version is incomplete. Repair still fixes a paused TLD's kept native
// price before the marker is replaced; a repeated save then has nothing to do and issued invoices stay as they were.
$nativePrice=static fn()=>$native->product($target,'register')->plans()->where('billing_period',1)->sole()->prices()->sole();
$invoices=static fn()=>[DB::table('invoices')->orderBy('id')->get()->toJson(),DB::table('invoice_items')->orderBy('id')->get()->toJson()];
// An issued, unpaid invoice for this TLD's native product at the old price must keep its amounts.
$customer=App\Models\User::create(['first_name'=>'Test','last_name'=>'Owner','email'=>'marker-owner@example.com','password'=>'test-password']);
$product=$native->product($target,'register');$plan=$product->plans()->where('billing_period',1)->sole();
$order=App\Models\Order::withoutEvents(fn()=>App\Models\Order::create(['user_id'=>$customer->id,'currency_code'=>'USD']));
$service=App\Models\Service::withoutEvents(fn()=>App\Models\Service::create(['order_id'=>$order->id,'product_id'=>$product->id,'plan_id'=>$plan->id,'user_id'=>$customer->id,'currency_code'=>'USD','quantity'=>1,'price'=>'12.00','status'=>'pending']));
$issued=App\Models\Invoice::withoutEvents(fn()=>App\Models\Invoice::create(['user_id'=>$customer->id,'currency_code'=>'USD','status'=>'pending','due_at'=>'2026-11-20']));
$issued->items()->create(['description'=>'Domain registration','price'=>'12.00','quantity'=>1,'reference_type'=>$service->getMorphClass(),'reference_id'=>$service->id]);
$invoicesBefore=$invoices();
same([1,1],[DB::table('invoices')->count(),DB::table('invoice_items')->count()],'The invoice check starts from an issued invoice and item');
$issuedRow=static fn()=>[PricingRule::minor((string)DB::table('invoice_items')->where('invoice_id',$issued->id)->value('price')),DB::table('invoices')->where('id',$issued->id)->value('status')];
same([1200,'pending'],$issuedRow(),'The issued item keeps the old price');
$intent=json_decode($target->fresh()->catalogue_intent,true);
DB::table('domains_tlds')->where('id',$target->id)->update(['catalogue_intent'=>json_encode([...$intent,'salesPaused'=>true]),
    'catalogue_published_revision'=>json_encode(['retailRule'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Retail::VERSION])]);
DB::table('prices')->where('id',$nativePrice()->id)->update(['price'=>'0.01']);
same(['published'=>1,'failed'=>[],'skipped'=>[]],$save(),'An incomplete current-version marker on a paused TLD is repaired');
same(840,PricingRule::minor((string)$nativePrice()->getRawOriginal('price')),'Repair fixes the paused TLD kept native price');
expect(isset(json_decode($target->fresh()->catalogue_published_revision,true)['offer']),'The repaired paused marker is complete');
$repaired=$state($target);
same(['published'=>0,'failed'=>[],'skipped'=>[]],$save(),'A repeated save leaves the repaired paused TLD alone');
same($repaired,$state($target),'Repeated repair changes nothing');
same(840,PricingRule::minor((string)$nativePrice()->getRawOriginal('price')),'Repeated repair keeps the native price');
same(true,json_decode($target->fresh()->catalogue_intent,true)['salesPaused']??null,'Repair keeps sales paused');
same($invoicesBefore,$invoices(),'Repair leaves invoices unchanged');
same([1200,'pending'],$issuedRow(),'Repair keeps the issued invoice amount and status');
same(0,$reads->calls,'Marker repair uses only local evidence');
$nativeSuccessful=true;echo "Default pricing repairs invalid retained publication markers.\n";
