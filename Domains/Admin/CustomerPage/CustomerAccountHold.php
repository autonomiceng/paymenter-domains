<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\CustomerPage;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** The customer's open account holds under the native customer page head, in the domain Billing notice's words, each with
 * Release hold. A public, page-scoped render hook only; the native editor is untouched. */
final class CustomerAccountHold extends Component implements HasActions,HasSchemas
{
    use InteractsWithActions,InteractsWithSchemas;
    public const NAME='domains-customer-account-hold';
    #[Locked] public int $customer;
    public static function boot(): void
    {
        if(!HookRegistration::claim(FilamentView::getFacadeRoot(),self::class)){return;}
        Livewire::component(self::NAME,self::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,static function():string {
            $page=Livewire::current();
            if(!$page instanceof \App\Admin\Resources\UserResource\Pages\EditUser||!Staff::can()){return '';}
            $id=(int)$page->getRecord()->getKey();
            return AccountMoneyHoldActions::customerHeld($id)?Livewire::mount(self::NAME,['customer'=>$id],self::NAME.'-'.$id):'';
        },scopes:[\App\Admin\Resources\UserResource::class]);
    }
    /** Release hold for each open hold, cached on every request so its confirm can run here. */
    public function cacheInteractsWithActions(): void
    { foreach(AccountMoneyHoldActions::customerActions($this->customer) as $action){$this->cacheAction(Sheet::button($action));} }
    public function content(Schema $schema): Schema
    {
        $rows=Staff::can()?AccountMoneyHoldActions::customerNotices($this->customer,fn(string $name)=>($a=$this->cachedActions[$name]??null)?->isVisible()?$a:null):[];
        // The page form of a notice: one edge in the state's tone around the hold notice and any later holds.
        return $schema->components($rows===[]?[]:[Group::make($rows)->extraAttributes(['class'=>'domains-page-notice','data-piece'=>'page-notice','role'=>'status'])]);
    }
    /** Read the holds again after Release hold, so a released hold leaves the page in the same request. */
    public function render(): View { $this->cacheSchema('content'); return view('domains::admin.customer-account-hold'); }
}
