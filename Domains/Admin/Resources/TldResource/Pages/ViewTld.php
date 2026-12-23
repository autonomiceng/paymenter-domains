<?php
// Enom 444f31c TLD pricing layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Filament\Pages\Enums\SubNavigationPosition;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Sheet, TldRows};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Reader,State};
/** A TLD on one registrar account: what it sells and for how much, with the Activity rail. The head actions, sales
 * words and tab bar are shared with the History tab (Concerns\TldSalesPage). */
class ViewTld extends RecordDetailPage
{
    use Concerns\TldSalesPage;
    protected static string $resource=TldResource::class;
    protected static ?SubNavigationPosition $subNavigationPosition=SubNavigationPosition::Top;
    public const CHOOSE_SELLER='Use More → Change registrar.';
    protected function actions(): array
    {
        return [
            Action::make('set_up_sales')->label('Set up sales')->color('gray')->visible(SetUpSales::canAccess(...))
                ->url(fn() => TldResource::getUrl('sales-setup', ['record' => $this->getRecord()->getKey()]))
                ->extraAttributes(SetUpSales::openerAttributes()),
            ...$this->tldActions(sellerRow:true),
        ];
    }
    protected function sections(): array
    {
        $grants=Staff::requireView();$t=$this->getRecord();$staff=Reader::Staff;$snapshot=$this->snap();
        $sellerId=$snapshot['seller']??null;$seller=$sellerId===null?null:Account::where('server_id',$sellerId)->first();
        $reason=$snapshot['sales']['reason']===TldFacts::NO_SELLER?null:$this->saleReason();
        $choose=match(true){
            $seller!==null,$this->headFix()==='seller'=>null,
            $this->registrarBlocked()=>TldRegistrar::none(),
            default=>$this->settings()['seller']->isVisible()?self::CHOOSE_SELLER:TldFacts::ASK_SELLER};
        $dns=TldFacts::needsNameservers($snapshot['sales']['reason']) && Staff::canEditDefaultDns()
            ?Sheet::button(Sheet::link('choose_dns_template','Choose a DNS template',DomainSettings::at(DomainSettings::NAMESERVERS)))
                ->extraAttributes(['class'=>'domains-choose-dns']):null;
        $sales=[...($reason===null?[]:[Row::noticeText('sales',Value::fact(Fact::entered($reason)),$dns)]),
            Row::make('Registrar for new orders',$seller?Value::fact(Fact::entered((string)\App\Models\Server::whereKey($sellerId)->value('name'))??Fact::count((int)$sellerId)):Value::state(State::NotSet,$staff,$choose))
                ->actions(...($this->headFix()==='seller'?[Sheet::button($this->sellerAction())]:[])),
            Row::make('Terms',$snapshot['unreadable']?Value::state(State::CouldntRead,$staff,"Saved settings can't be read."):Value::fact(Fact::entered(TldFacts::terms($t))))];
        if($this->registrarBlocked()){
            foreach(TldRegistrar::priceRecovery($this->registrarChoices()) as $id=>$price){
                $row=Row::make($price['label'],Value::fact(Fact::entered($price['reason']),$price['updated']?'Prices updated':null,$price['updated']))->key('registrar-price-'.$id);
                if($price['url']!==null){$row->actions(Sheet::link('recheck_registrar_prices_'.$id,'Open '.$price['label'],$price['url']));}
                $sales[]=$row;
            }
        }
        $refresh=$snapshot['refresh']??[];
        $schedule=isset($refresh['due_at'])?null:'No update scheduled. Check Site setup on the Registrar account page, and the background worker.';
        $sync=[Row::make('Last updated',isset($refresh['succeeded_at'])?Value::fact(Fact::date((int)$refresh['succeeded_at'],$staff),$schedule):Value::state(State::NotReadYet,$staff,$schedule))
            ->actions(Sheet::button($this->syncPricesAction()->label('Sync prices')))];
        if(isset($refresh['due_at'])){$sync[]=Row::make('Next update',Value::fact(Fact::date((int)$refresh['due_at'],$staff)));}
        if($failure=TldFacts::syncFailure((int)$t->server_id)){
            $failed=Value::state(State::Failed,$staff,(string)$failure['cause']);
            $sync[]=Row::make('Last refresh failure',isset($failure['timestamp'])?$failed->when((int)$failure['timestamp']):$failed);
        }
        return [Section::make('Sales',$sales),Section::make('Price sync',$sync),...TldRows::accounts(TldFacts::accounts($t,$grants),(bool)$grants->costs)];
    }
    protected function rail(): array {return [TldRows::activity($this->getRecord())];}
}
