<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
require __DIR__.'/Support/installed.php';require __DIR__.'/Support/web-visit.php';
require_once app_path('Classes/helpers.php');

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

extract(commerceFixture(true));staffSalesFixture();pinStaffClock($now);
app()->offsetUnset(RuntimePorts::class);
(new Domains)->boot();
installedPanel();
$hot=storage_path('framework/domains-assets-hot');
file_put_contents($hot,'http://assets.example.test');
app(Vite::class)->useHotFile($hot);
[$enom,$namesilo]=$tlds;
\App\Models\Server::whereKey($enom->server_id)->update(['name'=>'Synthetic Enom']);
\App\Models\Server::whereKey($namesilo->server_id)->update(['name'=>'Synthetic NameSilo']);
$actor=staffUser([Staff::VIEW,Staff::COSTS,Staff::POLICY,StaffSettingsReview::permission('acceptance')]);
$viewer=staffUser([Staff::VIEW]);
$ungranted=staffUser([]);

$get=static function(string $url,\App\Models\User $user): \Symfony\Component\HttpFoundation\Response {
    $original=app('request');
    $path=parse_url($url,PHP_URL_PATH);
    $query=parse_url($url,PHP_URL_QUERY);
    try{
        $response=webVisit($user,$path.($query===null?'':'?'.$query));
        if ($response->getStatusCode()>=500 && ($response->exception??null) instanceof Throwable) {throw $response->exception;}
        return $response;
    }
    finally{app()->instance('request',$original);app('url')->setRequest($original);}
};
$index=TldResource::getUrl('index');

$all=$get($index,$actor);
same(200,$all->getStatusCode(),'Canonical catalogue renders, got HTTP '.$all->getStatusCode().' '.parse_url((string)$all->headers->get('Location'),PHP_URL_PATH));
same(403,$get($index,$ungranted)->getStatusCode(),'Catalogue requires Domains View');
// Each registrar's line prices from its own account: an unpriced three-year term does not borrow the sibling's cost.
$scope=['account'=>$namesilo->server_id,'tld'=>'com','years'=>3,'search'=>'com','filters'=>['for_sale'=>['isActive'=>0],'registrar_key'=>['value'=>'namesilo']]];
$scoped=Livewire::actingAs($actor)->withQueryParams($scope)->test(WhatYouSell::class)->assertCountTableRecords(1)->instance();
$scopedCosts=$scoped->getTable()->getColumn('register_cost')->record($scoped->getTableRecords()->first())->getState();
same([true,false],array_map(static fn($cost)=>str_contains((string)$cost,'$'),$scopedCosts),'An unpriced three-year term does not borrow the Enom cost');
$noCosts=Livewire::actingAs($viewer)->test(WhatYouSell::class)
    ->assertTableColumnHidden('register_cost')->assertTableColumnHidden('register_profit')->assertTableColumnVisible('renewal')
    ->assertActionHidden('csv');
$noCosts->call('downloadCsv')->assertForbidden();
// With nothing for sale, Choose on the account page opens the TLD list. Staff who may only look have no Choose, so they get View.
$none=static fn()=>\Paymenter\Extensions\Servers\Domains\Models\Tld::pluck('id')->mapWithKeys(static fn($id)=>[$id=>['acquisition'=>['register'=>false,'transfer'=>false],'selected'=>false]])->all();
$opens=static function(\App\Models\User $user)use($namesilo,$none):array{
    \Illuminate\Support\Facades\Auth::setUser($user);$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$namesilo->server_id)->sole();
    $rows=array_column(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::setup($account,['label'=>'Active','reason'=>null],null,$none),null,'label');
    return array_values(array_map(static fn($b)=>(string)$b->getLabel(),array_filter([...$rows['TLDs for sale']['buttons'],...$rows['TLD prices']['buttons']],static fn($b)=>$b->isVisible()&&$b->getUrl()!==null)));
};
same([['Choose'],['View']],[$opens(staffUser([Staff::VIEW,Staff::POLICY,StaffSettingsReview::permission('seller')])),$opens($viewer)],'Each role has one button to the TLD list');
same(0,$reads->calls,'Reading, filtering and redirecting never contact the registrar');
$nativeSuccessful=true;
