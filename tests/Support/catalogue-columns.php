<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Synthetic fixture adapters for the columns this cutover changes. No runtime compatibility writes.
/** Current price columns. */
function costEvidence(?object $row): ?string
{
    if($row===null||$row->cost_enabled===null){return null;}
    $utc=new DateTimeZone('UTC');
    return json_encode(['action'=>$row->action,'term'=>(int)$row->term,'enabled'=>(bool)$row->cost_enabled,
        'total'=>$row->wholesale===null?null:\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::money((string)$row->wholesale,4),
        'currency'=>$row->currency,'source_unit'=>$row->cost_source_unit,'source'=>$row->source,
        'observed_at'=>(new DateTimeImmutable((string)$row->observed_at,$utc))->format(DATE_ATOM),
        'fresh_until'=>(new DateTimeImmutable((string)$row->fresh_until,$utc))->format(DATE_ATOM)],JSON_THROW_ON_ERROR);
}
function costColumns(mixed $json): array
{
    if($json===null){return ['cost_enabled'=>null];}
    try{return \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CurrentCost::values(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::cost(\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($json)));}
    catch(\Throwable){return ['cost_enabled'=>true,'cost_source_unit'=>'invalid'];}
}
/** Arrange the same synthetic intent after removal of the old TLD flags. */
function tldColumns(array $values,?\Paymenter\Extensions\Servers\Domains\Models\Tld $row=null): array
{
    if(\Illuminate\Support\Facades\Schema::hasColumn('domains_tlds','enabled')){return $values;}
    $keys=['enabled','register_enabled','renew_enabled','transfer_enabled','min_years','max_years'];
    if(!array_intersect(array_keys($values),$keys)){return $values;}
    $intent=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($row?->catalogue_intent);
    $stops=$intent['stops']??[];
    if(isset($values['enabled'])){$stops=$values['enabled']?[]:['register','renew','transfer'];}
    foreach(['register','renew','transfer'] as $action){
        if(array_key_exists($action.'_enabled',$values)&&(!isset($values['enabled'])||$values['enabled'])){
            $stops=array_values(array_diff($stops,[$action]));if(!$values[$action.'_enabled']){$stops[]=$action;}
        }
    }
    $intent['stops']=$stops;
    if(isset($values['max_years'])){$intent['longest']=(int)$values['max_years'];}
    return [...array_diff_key($values,array_flip($keys)),'catalogue_intent'=>$values['catalogue_intent']??json_encode($intent,JSON_THROW_ON_ERROR)];
}
/** Copy an offer's native registration and transfer products, plans and prices, the one store of their retail, to a
 * cloned offer row. $to carries the clone's id, server_id, registrar_key and tld. */
function copyNativeOffer(object $from,object $to): void { copyNativeOffers($from,[$to]); }
/** The same copy for many clones: each template row is read once and the copies are inserted in batches. */
function copyNativeOffers(object $from,array $clones): void
{
    $table=static fn(string $name)=>\Illuminate\Support\Facades\DB::table($name);
    $copy=static fn(object $row,array $values)=>[...(array)$row,...$values];
    $slug=static fn(object $tld,string $action)=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::slug($tld instanceof \Paymenter\Extensions\Servers\Domains\Models\Tld?$tld:(new \Paymenter\Extensions\Servers\Domains\Models\Tld)->forceFill((array)$tld),$action);
    $morph=(new \App\Models\Product)->getMorphClass();$templates=[];
    foreach(['register','transfer'] as $action){
        foreach($table('products')->where('slug',$slug($from,$action))->get() as $product){
            $plans=$table('plans')->where('priceable_type',$morph)->where('priceable_id',$product->id)->get();
            $templates[]=[$action,$product,$table('settings')->where('settingable_type',$morph)->where('settingable_id',$product->id)->get(),
                $plans->map(static fn($plan)=>[$plan,$table('prices')->where('plan_id',$plan->id)->get()])];
        }
    }
    $productId=(int)$table('products')->max('id');$planId=(int)$table('plans')->max('id');
    foreach(array_chunk($clones,100) as $batch){
        $rows=['products'=>[],'settings'=>[],'plans'=>[],'prices'=>[]];
        foreach($batch as $to){foreach($templates as [$action,$product,$settings,$plans]){
            $rows['products'][]=$copy($product,['id'=>++$productId,'slug'=>$slug($to,$action),'server_id'=>$to->server_id]);
            foreach($settings as $setting){
                $rows['settings'][]=array_diff_key($copy($setting,['settingable_id'=>$productId,'value'=>match($setting->key){'domains_tld_id'=>(string)$to->id,'domains_registrar'=>$to->registrar_key,default=>$setting->value}]),['id'=>true]);
            }
            foreach($plans as [$plan,$prices]){
                $rows['plans'][]=$copy($plan,['id'=>++$planId,'priceable_id'=>$productId]);
                foreach($prices as $price){$rows['prices'][]=array_diff_key($copy($price,['plan_id'=>$planId]),['id'=>true]);}
            }
        }}
        foreach($rows as $name=>$copies){foreach(array_chunk($copies,100) as $chunk){$table($name)->insert($chunk);}}
    }
}
