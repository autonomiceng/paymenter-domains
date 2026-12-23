<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Models\Product;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, TermSupport};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
/** Persistent consequences before and after edits, including Paymenter's native plan repeater. */
final class PricingEditorNotice
{
    private const PRICE_STEP='Open this TLD in TLDs & pricing, use Edit prices and save.';
    /** Only the native product editor. The TLD page head already says whether the TLD is for sale and what fixes it. */
    private const SCOPES=[\App\Admin\Resources\ProductResource\Pages\EditProduct::class=>'getRecord'];
    public static function boot(): void
    {
        $paused=self::missingScopes();$scopes=[];
        foreach(self::SCOPES as$scope=>$method){
            $missing=$paused[$scope]??null;
            if($missing!==null){logger()->warning('Domain pricing notice paused: '.$scope.' (missing '.$missing.')');continue;}
            $scopes[]=$scope;
        }
        if($scopes===[]||!HookRegistration::claim(FilamentView::getFacadeRoot(),self::class)){return;}
        // Domains publishes these plans, so the native plan editor reads only: no edit can be typed and then refused.
        \Filament\Forms\Components\Repeater::configureUsing(static fn($repeater)=>$repeater->disabled(static fn($component,$record)=>$component->getRelationshipName()==='plans'&&self::managed($record)));
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,static function():string {
            $page=\Livewire\Livewire::current();
            if($page instanceof \App\Admin\Resources\ProductResource\Pages\EditProduct){return self::render($page->getRecord());}
            return '';
        },scopes:$scopes);
    }
    public static function missing(): ?string
    {
        $missing=array_unique(array_values(self::missingScopes()));
        return $missing===[]?null:implode(', ',$missing);
    }
    /** @return array<class-string,string> */
    private static function missingScopes(): array
    {
        $shared=self::sharedMissing();$paused=[];
        foreach(self::SCOPES as$scope=>$method){
            $missing=$shared??(!class_exists($scope)?$scope:($method!==null&&!method_exists($scope,$method)?$scope.'::'.$method:null));
            if($missing!==null){$paused[$scope]=$missing;}
        }
        return $paused;
    }
    private static function sharedMissing(): ?string
    {
        foreach([\Filament\Support\View\ViewManager::class=>'registerRenderHook',\Livewire\LivewireManager::class=>'current']as$class=>$method){
            if(!class_exists($class)||!method_exists($class,$method)){return $class.'::'.$method;}
        }
        return defined(PanelsRenderHook::class.'::PAGE_HEADER_WIDGETS_BEFORE')?null:PanelsRenderHook::class.'::PAGE_HEADER_WIDGETS_BEFORE';
    }
    public static function priceStep(): string
    {
        return StaffGrants::step(self::PRICE_STEP,Staff::VIEW,Staff::POLICY,
            StaffSettingsReview::permission('publish'),[StaffSettingsReview::permission('override'),StaffSettingsReview::permission('remove_override')]);
    }
    /** @var array<int,bool> */
    private static array $managed=[];
    private static function managed(mixed $record): bool
    { return $record instanceof Product&&(self::$managed[(int)$record->getKey()]??=NativeIdentity::productRows(NativeIdentity::rows($record))); }
    public static function render(mixed $record): string
    {
        if(!self::managed($record)){return '';}
        $id=$record->settings()->where('key',SettingsInventory::TLD_ID)->value('value');
        $tld=Tld::where('server_id',$record->server_id)->find($id);
        $status=[];$recovery=null;
        if($tld){
            // Never use the 30-second customer display cache after a native price save.
            try {
                $display=CallerRouting::resolve(AcquisitionOffers::class)?->display([$tld->tld])[$tld->tld]??[];
            } catch (\Throwable $error) { $display=null; $recovery=DomainDecisions::nextStep(DomainDecisions::unreadable($error,(int)$tld->id)); }
            foreach(['register'=>'Registration','transfer'=>'Transfer'] as $action=>$label){
                $available=false;
                foreach(TermSupport::publicYears($action) as $term){
                    if(isset($display[$action.':'.$term])){$available=true;break;}
                }
                $status[$label]=$display===null?null:$available;
            }
            if(!($status['Registration']??true)&&Staff::can(Staff::VIEW)
                &&($catalogue=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed())!==null){
                $key=$tld->server_id.':'.$tld->tld;
                $step=$catalogue->recovery(collect([$tld]),'register',1)[$key];
                $recovery=$step['next']?:null;
            }
        }
        // Anyone who can view the TLD gets its link; only staff who can't change its prices are told whom to ask.
        $open=$tld&&TldResource::canView($tld)?Sheet::link('open_tld','Open .'.$tld->tld,TldResource::getUrl('view',['record'=>$tld->id]))->toHtml():null;
        $ask=($fix=self::priceStep())===self::PRICE_STEP?null:$fix;
        return view('domains::admin.pricing-editor-notice',['status'=>$status,'recovery'=>$recovery,'ask'=>$ask,'open'=>$open])->render();
    }
}
