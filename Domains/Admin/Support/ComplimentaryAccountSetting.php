<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use App\Admin\Resources\UserResource\Pages\EditUser;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Livewire as SchemaLivewire;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Facades\FilamentView;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
/**
 * Complimentary domains, a toggle under Email verified in the native customer form, through Filament's public field
 * configuration (Toggle::configureUsing and the field's belowContent) only; all writes stay extension-owned. The form is
 * the resource's, so a store page that replaces the native editor with a subclass shows the toggle too.
 */
final class ComplimentaryAccountSetting extends Component implements HasActions,HasSchemas
{
    use InteractsWithActions,InteractsWithSchemas;
    public const NAME='domains-complimentary-account';
    #[Locked] public int $customer;
    /** What the toggle shows: the stored setting, or the change staff asked for while its confirm is open. */
    public bool $on=false;
    public static function boot():void
    {
        if(!HookRegistration::claim(FilamentView::getFacadeRoot(),self::class)){return;}
        Livewire::component(self::NAME,self::class);
        Toggle::configureUsing(static function(Toggle $toggle):void {
            if($toggle->getName()!=='email_verified_at'){return;}
            $toggle->belowContent(static fn($livewire)=>$livewire instanceof EditUser&&self::allowed()
                ?[SchemaLivewire::make(self::NAME,['customer'=>(int)$livewire->getRecord()->id])->key(self::NAME)]:null);
        });
    }
    public static function allowed():bool {return Auth::user() instanceof User&&(bool)User::with('role')->find(Auth::id())?->hasPermission('admin.domains.fund');}
    /** Permission first, then the customer: staff without it learn nothing about who exists. */
    private static function ready(int $customer):bool {return self::allowed()&&User::whereKey($customer)->exists();}
    /** The customer's edit page, which holds the toggle, for staff who may change it and open that page. */
    public static function url(User $customer):?string {return self::allowed()?Facts::customerUrl($customer):null;}
    public function render():View
    {
        $allowed=self::ready($this->customer);
        // Cancel, a refusal and a finished change all end with no open confirm, and the toggle back on the stored setting.
        if($allowed&&!$this->mountedActions){$this->on=(bool)(ComplimentaryAccounts::current($this->customer)['enabled']??false);}
        return view('domains::admin.complimentary-account',['allowed'=>$allowed]);
    }
    public function toggle(Schema $schema):Schema
    {
        return $schema->components([Toggle::make('on')->label('Complimentary domains')
            ->hintAction(HelpHint::make('This customer pays nothing for domain registrations, transfers and renewals.','About Complimentary domains'))->live()->afterStateUpdated(fn(bool $state)=>$this->mountAction($state?'turnOn':'turnOff'))]);
    }
    public function turnOnAction():Action
    {
        return $this->change('turnOn',true)->modalHeading('Turn on complimentary domains?')->modalSubmitActionLabel('Turn on')
            ->modalDescription(fn():HtmlString=>self::withLast(self::payer().' for new registrations, transfers and renewals. Hosting is billed as usual.',$this->customer));
    }
    public function turnOffAction():Action
    {
        return $this->change('turnOff',false)->modalHeading('Turn off complimentary domains?')->modalSubmitActionLabel('Turn off')
            ->modalDescription(fn():HtmlString=>self::withLast('Existing orders and renewals stay covered. New registrations, transfers and renewals use standard prices.',$this->customer));
    }
    private function change(string $name,bool $enabled):Action
    {
        // The confirm opens inside the customer form, and a form cannot hold another: no form element of its own, and Enter in
        // Reason confirms instead of saving the customer.
        return Action::make($name)->color('gray')->modalWidth('md')->formWrapper(false)->modalFooterActionsAlignment(Alignment::End)->authorize(fn()=>self::allowed())
            ->visible(fn()=>self::ready($this->customer)&&ComplimentaryAccounts::changes(ComplimentaryAccounts::current($this->customer),$enabled))
            ->schema([TextInput::make('reason')->label('Reason')->extraInputAttributes(['x-on:keydown.enter.prevent'=>'$wire.callMountedAction()'])->required()->minLength(5)->maxLength(500)->helperText(fn()=>ComplimentaryAccounts::nativeAuditAvailable()?'Saved in the audit log.':'Native audit logging is off. The reason is kept in Domains history.'),
                // The setting revision this confirm showed, so its submit only applies over what staff saw.
                Hidden::make('seen')])
            ->mountUsing(function(?Schema $schema):void {$schema?->fill(['seen'=>(int)(ComplimentaryAccounts::current($this->customer)['revision']??0)]);})
            ->action(function(array $data)use($enabled):void {
                try{ComplimentaryAccounts::set($this->customer,Auth::user(),$enabled,$data['reason'],app(Clock::class),(int)($data['seen']??0));if(!ComplimentaryAccounts::nativeAuditAvailable()){Notification::make()->warning()->title('Domain pricing saved')->body('Native audit logging is off. The change and reason are retained in Domains history.')->send();}}
                catch(\DomainException $e){Notification::make()->danger()->title($e->getMessage())->send();}
            });
    }
    /** The confirm's sentence, then the last change on its own line when there is one. */
    private static function withLast(string $text,int $customer):HtmlString
    {
        $setting=ComplimentaryAccounts::current($customer);
        return new HtmlString(e($text).($setting?'<span class="domains-comp-last">'.self::lastChange($setting)->toHtml().'</span>':''));
    }
    /** "Example Hosting pays", from the store's company name in settings; "We pay" when the store has none. */
    private static function payer():string
    {
        $company=CompanyLabels::company();return $company!==''?$company.' pays':'We pay';
    }
    /** "Turned on by X, <time>. Reason: Y"; the actor's current display name, or Staff once they are gone. */
    private static function lastChange(array $setting):HtmlString
    {
        $by=User::find($setting['actor'])?->name?:'Staff';
        $at=view('domains::partials.moment',['at'=>ComplimentaryAccounts::changedAt($setting)])->render();
        return new HtmlString(e(($setting['enabled']?'Turned on by ':'Turned off by ').$by.', ').$at.e('. Reason: '.$setting['reason']));
    }
}
