<?php
// Native dialog regression: accounts without this TLD must explain why they cannot take its orders.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\ViewTld;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Facts,OfferState,Query,StaffCatalogue,CatalogueActivation};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals;

extract(commerceFixture(ending:'abc'));staffSalesFixture();tldPanel();pinStaffClock($now);
[$enom,$silo]=$tlds;
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
DB::table('extensions')->where('id',$enom->server_id)->update(['name'=>'Demo Enom TEST']);
DB::table('extensions')->where('id',$silo->server_id)->update(['name'=>'Demo NameSilo OTE']);
// Replay the retained .abc picker. Enom requires automatic renewal; NameSilo has no .abc price or record.
$renameSilo=static function(string $from,string $to)use($silo):void {
    DB::table('domains_prices')->where('server_id',$silo->server_id)->where('tld',$from)->update(['tld'=>$to]);
    DB::table('domains_tlds')->where('id',$silo->id)->update(['tld'=>$to]);
};
$renameSilo('abc','net');
DB::table('domains_tlds')->where('id',$enom->id)->update(['catalogue_facts'=>OfferState::encodeFacts(
    new Facts(['register'=>[1],'renew'=>[1],'transfer'=>[1]],[],true,false,true,'synthetic',$now,$now->modify('+1 day')))]);
$feed=static function(array $work=[],array $result=[])use($silo,$now):void {
    DB::table('domains_accounts')->where(['server_id'=>$silo->server_id])->update(['offer_work'=>OfferState::json(['catalogue_generation'=>CatalogueActivation::generation(),'feed_due'=>$now->modify('+1 day')->getTimestamp(),...$work]),
        'offer_feed_succeeded_at'=>null,'offer_feed_failed_at'=>null,'offer_feed_failure'=>null,...$result]);
};
$feed();
$open=static fn($user)=>Livewire::actingAs($user)->test(ViewTld::class,['record'=>$enom->id])->assertSuccessful();
$picker=static fn($page)=>$page->mountAction('seller')->call('$refresh')->assertSuccessful();
$modal=static fn($page)=>$page->effects['partials']['action-modals.0']??'';
$link='href="'.e(RegistrarAccount::getUrl(['account'=>$silo->server_id])).'"';
$blocked=$open($actor)->assertActionHidden('start_selling');
$rule=PricingRule::validate(['mode'=>'fixed','round_up'=>'none','fixed'=>['register'=>'5','renew'=>'10','transfer'=>'5']]);
$held=collect(StaffCatalogue::routed()->preview($enom->fresh(),$rule))->firstWhere('action','register');
same(['5.00','unsupported_facts'],[$held['new'],$held['hold']],'Enom terms keep a below-cost registration off sale');
$page=$picker($blocked);
$field=static fn($page)=>$page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getComponentByStatePath('seller');
$submit=static fn($page)=>$page->instance()->getMountedAction()->getModalSubmitAction();
same(null,$field($page),'With no registrar to choose, the dialog asks for none');
same([false,'danger'],[$submit($page)->isDisabled(),$submit($page)->getColor()],'Removing the registrar is ready at once and marked as a stop');
$page->set('mountedActions.0.data.seller',(string)$enom->server_id);
expect($submit($page)->isDisabled(),'The blocked stored seller cannot be resubmitted');
// The title and the button name the same action, and each registrar that can't be chosen says why.
$words=static function($page):array {$action=$page->instance()->getMountedAction();return [rtrim($action->getModalHeading(),'?'),$action->getModalSubmitActionLabel(),$action->getLabel()];};
[$title,$button,$menu]=$words($page);same([$title,false],[$button,$title===$menu],'With nothing to choose, the title and the button both name the removal');
$explained=static function(string $html)use($enom):array {
    $text=html_entity_decode(strip_tags($html),ENT_QUOTES);
    return array_values(array_map(static fn(array $choice):bool=>str_contains($text,$choice['label'])&&str_contains($text,$choice['reason']??''),
        \Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldRegistrar::choices((int)$enom->id)));
};
same([true,true],$explained($modal($page)),'Both registrars say why');

// A stale or forged selection reaches the command guard, not ModelNotFoundException or a generic toast.
$commands=new Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands(
    new Paymenter\Extensions\Servers\Domains\Catalogue\Writer(new Paymenter\Extensions\Servers\Domains\Catalogue\Projection($native),$clock,static fn()=>null,static fn()=>true));
$reviewClass=Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
$r=new $reviewClass($actor->id,$enom->server_id,$enom->id,'seller',$reviewClass::ticket($actor->id,$enom->server_id,$enom->id,'seller',
    Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::stamp($enom->server_id,$enom->id)),'Choose another registrar');
try{$commands->run($r,['seller'=>$silo->server_id,'register'=>true,'transfer'=>true]);expect(false,'Missing offer selection must refuse');}
catch(DomainException $error){
    same('Seller offer missing.',$error->getMessage(),'The writer refuses a forged seller with no offer');
    expect(!str_contains(SettingsRefusals::refusal($error,'seller',['seller'=>$silo->server_id],$enom->server_id,$enom->id),'could not be saved'),'The refusal names its cause, not the general step');
}
// An unrecognized registrar refusal on a TLD that still exists gives the safe next step, never its private text.
foreach([new DomainException('Unrecognized private seller detail'),new RuntimeException('Unrecognized private seller detail')] as $error){
    foreach([$silo->server_id,$enom->server_id,0] as $seller){
        $text=\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals::refusal($error,'seller',['seller'=>$seller],$enom->server_id,$enom->id);
        same('The registrar change could not be saved. Reopen Change registrar and try again.',$text,'Unknown seller refusal on an existing TLD: '.get_class($error).' '.$seller);
        expect(!str_contains($text,'private'),'Unknown seller refusal hides its private text');
    }
}
// The alternate must offer the selected actions in its current terms.
$renameSilo('net','abc');
$savedSilo=$silo->fresh();
$account=Account::where('server_id',$silo->server_id)->sole();
$siloDefaults=$account->catalogue_defaults;
DB::table('domains_accounts')->where('id',$account->id)->update(['catalogue_defaults'=>OfferState::json(['defaultSell'=>false,'defaultLongest'=>1])]);
DB::table('domains_tlds')->where('id',$silo->id)->update(['catalogue_intent'=>OfferState::json([
    ...OfferState::decode($savedSilo->catalogue_intent),'sell'=>null,'longest'=>null,
])]);
$binding=AccountBindings::binding($account);
$terms=static function(array $register)use($binding,$silo,$now):void{
    $facts=new Facts(['register'=>$register,'renew'=>[1],'transfer'=>[]],
        [],true,false,false,'synthetic',$now,$now->modify('+1 day'));
    DB::table('domains_tlds')->where('id',$silo->id)->update(['catalogue_facts'=>OfferState::encodeFacts($facts)]);
};
$option=static function($page)use($silo):bool{
    $livewire=$page->instance();
    $select=$livewire->getSchema($livewire->getMountedActionSchemaName())->getComponentByStatePath('seller');
    return $select->isOptionDisabled($silo->server_id,$select->getOptions()[$silo->server_id]);
};
$terms([]);
$ineligible=$open($actor);
expect(!collect($ineligible->instance()->getCachedHeaderActions())->contains(fn($action)=>$action instanceof \Filament\Actions\Action&&$action->getName()==='seller'),
    'Unavailable acquisition terms do not promote Change registrar to the header');
same(null,$field($picker($ineligible)),'An account with no acquisition path is not offered as a choice');
$terms([1]);
$registrationOnly=$picker($open($actor));
expect($option($registrationOnly),'A registration-only registrar cannot take the proposed transfers');
$registrationOnly->set('mountedActions.0.data.transfer',false);
expect(!$option($registrationOnly),'Turning off transfers makes the one-year registration path selectable');
DB::table('domains_accounts')->where('id',$account->id)->update(['catalogue_defaults'=>$siloDefaults]);
DB::table('domains_tlds')->where('id',$silo->id)->update([
    'catalogue_facts'=>$savedSilo->catalogue_facts,'catalogue_intent'=>$savedSilo->catalogue_intent,
]);
$renameSilo('abc','net');

// The blocked dialog clears the saved seller with no choice to make. Only the reason is asked for.
$remove=$picker($open($actor))->callMountedAction()->assertHasActionErrors(['reason']);
same($enom->server_id,TldFacts::sellerId('abc'),'A removal without a reason changes nothing');
$remove->set('mountedActions.0.data.reason','Remove the blocked seller')->callMountedAction()->assertHasNoActionErrors();
same(null,TldFacts::sellerId('abc'),'The removal clears the seller policy for new orders');
$noSeller=$picker($open($actor)->assertActionDisabled('start_selling'));
same(null,$noSeller->instance()->getMountedAction()->getModalSubmitAction(),'No seller and no eligible account leaves an informational dialog');
same([true,true],$explained($modal($noSeller)),'The informational dialog still says why');

// A valid price path with pending terms can still record a reviewed choice.
$renameSilo('net','abc');
DB::table('domains_tlds')->where('id',$silo->id)->update(['catalogue_facts'=>null]);
$pick=$picker($open($actor)->assertActionVisible('seller'));
$schema=$pick->instance()->getSchema($pick->instance()->getMountedActionSchemaName());
$select=$schema->getComponentByStatePath('seller');
expect(!$select->isOptionDisabled($silo->server_id,$select->getOptions()[$silo->server_id]),'NameSilo with eligible saved prices is selectable');
[$title,$button,$menu]=$words($pick);same([$menu,$menu],[$title,$button],'With a registrar to choose, the dialog says what its menu item says');
same([true,false],$explained($field($pick)->getChildSchema(\Filament\Forms\Components\Field::BELOW_CONTENT_SCHEMA_KEY)->toHtml()),'Only the registrar that cannot be chosen says why');
same('primary',$submit($pick)->getColor(),'Choosing a registrar is no stop');
$pick->set('mountedActions.0.data.seller',(string)$silo->server_id)
    ->set('mountedActions.0.data.register',true)->set('mountedActions.0.data.transfer',false)
    ->set('mountedActions.0.data.reason','Select the alternate registrar')->callMountedAction()->assertHasNoActionErrors()
    ->assertRedirect(TldResource::getUrl('view',['record'=>$silo->id]));
same($silo->server_id,TldFacts::sellerId('abc'),'The alternate becomes the seller for new orders');
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
$decision=$ports->readOffers(new Query($binding,['abc'],'register'),Context::Staff)[0];
same([false,'unknown_facts'],[$decision->available,$decision->reason],'Choosing a registrar with saved prices leaves registration pending independent terms');
same(0,$reads->calls,'Viewing the picker and changing the seller make no provider calls');
echo "TLD registrar options passed.\n";$nativeSuccessful=true;
