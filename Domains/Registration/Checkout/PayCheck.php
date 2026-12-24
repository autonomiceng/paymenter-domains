<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationClaims};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{HookRegistration, Runtime};
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveReservations, WriteMoney};
use App\Livewire\Invoices\Show;
use App\Models\{Invoice,User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Auth,Cache,Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Action,Disposition,DriverResult,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
/** The check when a customer starts to pay, before any money moves: a live name check for new orders, our own records for
 * renewals. Scoped to the native invoice pay call.
 * Local Live acceptance always precedes reads. A read that fails lets payment go: the after-payment preflight still guards the send. */
class PayCheck
{
    protected function catalogue(): AcquisitionOffers
    { return CallerRouting::resolve(AcquisitionOffers::class) ?? throw new \DomainException(FreshInstallation::MESSAGE); }

    /** States of an order nobody has sent or set aside. */
    public const OPEN=['waiting','queued'];
    private const CACHE_SECONDS=60;
    private const READ_SECONDS=5;
    private const CLEAR='clear';
    private const UNKNOWN='unknown';
    private const TAKEN='taken';
    private const NOT_TRANSFERABLE='not_transferable';
    private const CHANGED='changed';
    private const TERM='term_unavailable';
    private const UNAVAILABLE = ['why' => 'unavailable', 'text' => 'Domains can’t be ordered right now. Please try again later.'];
    public function __construct(private readonly AccountBindings $bindings,private readonly Clock $clock){}
    public static function boot(): void
    {
        if(!HookRegistration::claim(app('livewire'),self::class)){return;}
        Livewire::listen('call',static function($component,$method,$params,$context,$returnEarly): void {
            if($component::class!==Show::class||$method!=='processPayment'||$component->selectedMethod===null){return;}
            $closed=app(self::class)->stop($component->invoice);if(!$closed){return;}
            $returnEarly();self::send($component,$closed);
        });
        // Opening a closed order's invoice shows it, with the notice (NativePresenter::closedOrder). Coming to pay it, or
        // back from paying it, goes to search. The hook runs before the native mount, so closedOrder checks the owner.
        Livewire::listen('mount',static function($component,$params): void {
            if($component::class!==Show::class||!($params['invoice']??null) instanceof Invoice||!request()->hasAny(['pay','checkPayment'])){return;}
            $closed=self::closedOrder(Auth::user(),$params['invoice']);if($closed){self::send($component,$closed);}
        });
    }
    /** The same words for customers and staff. 'expired' names no domain because one invoice can hold several. */
    public static function notice(string $why,string $name=''): array
    {
        return ['why'=>$why,...match($why){
            self::TAKEN=>['text'=>"Someone else registered {$name}. You have not been charged.",'link'=>'Search again'],
            self::NOT_TRANSFERABLE=>['text'=>"{$name} cannot be transferred now. You have not been charged.",'link'=>'Search again'],
            self::CHANGED=>['text'=>"The price of {$name} changed.",'link'=>'Search again to see the new price.'],
            self::TERM=>['text'=>"{$name} can no longer be registered for this many years. You have not been charged.",'link'=>'Search again'],
            'expired'=>['text'=>'This order expired.','link'=>'Search again'],
            'cancelled'=>['text'=>'This order was cancelled.','link'=>'Search again'],
            'paid_late'=>['text'=>'This order was cancelled. Check your payment return on the Domains page, or contact support.','link'=>'Search again'],
        }];
    }
    /** Why a renewal on this open invoice can't be paid now, for its page and for stop(). */
    public function held(Invoice $invoice): ?array
    { return $this->heldAmong([$invoice])[$invoice->id] ?? null; }
    /** The same for a list, by invoice: the first held domain's answer. A list shows `short`, staff read `reason`, the customer
     * `text`; `domain` is its record id. Reads our own records only: no registrar call, and it closes nothing. */
    public function heldAmong(iterable $invoices): array
    {
        $open = collect($invoices)->where('status', 'pending')->pluck('id'); $held = [];
        if ($open->isEmpty()) { return []; }
        foreach (Operation::with('domain')->whereIn('invoice_id', $open)->where(['action' => 'renew', 'state' => 'waiting'])->orderBy('id')->get() as $op) {
            $why = isset($held[$op->invoice_id]) ? null : DomainStates::renewalHold($op, $op->domain, $this->clock->now());
            if ($why === null) { continue; }
            $name = $op->domain->domain;
            [$short, $reason, $ask] = match ($why) {
                'late_renewal_paused' => ['Renewal paused', 'Renewal paused.', 'Open a ticket for help.'],
                'departure_suspected' => ['Renewal paused', "Renewal is paused while we check whether {$name} moved.", 'Open a ticket for help.'],
                'redemption' => ['Redemption', "{$name} can’t be renewed.", 'Open a ticket to ask if we can restore it.'],
                'deadline' => ['Renewal deadline passed', "The renewal deadline for {$name} has passed.", 'Open a ticket.'],
            };
            $held[$op->invoice_id] = ['why' => $why, 'domain' => (int) $op->domain->id, 'name' => $name, 'short' => $short, 'reason' => $reason, 'text' => "{$reason} {$ask}"];
        }
        return $held;
    }
    /** Stops payment for a held renewal or a temporary Live opt-out; closes an unavailable name. Null lets payment go. */
    public function stop(Invoice $invoice): ?array
    {
        try {
            if ($invoice->status !== 'pending' || InvoiceMoney::status((int)$invoice->id) !== 'pending') { return null; }
            if ($held = $this->held($invoice)) { self::refused($invoice, $held['why']); return $held; }
            $ops = $this->orders($invoice);
            $checkouts = [];
            // Check every open purchase before attempt filtering or the shortcut for partial payment.
            foreach ($ops as $op) { $checkouts[$op->id] = CheckoutEvidence::require($op, $op->domain); }
            $ops = $ops->filter(AcquisitionRetryProof::virgin(...));
        } catch (\Throwable $e) {
            self::refused($invoice, 'unavailable', $e);
            return self::UNAVAILABLE;
        }
        if ($ops->isEmpty()) { return null; }
        $unavailable = self::UNAVAILABLE;
        try {
            // Local evidence fails closed. Unknown provider answers still go through paid preflight.
            $offers = $this->catalogue()->forIssuedInvoice();
            // A partial receipt freezes money; it does not authorize collecting more after a Live opt-out.
            foreach ($ops as $op) { if (self::sellingStopped($op)) { self::refused($invoice, 'selling_stopped'); return $unavailable; } }
            if (InvoiceMoney::moving((int)$invoice->id)) { return null; }
            $selections = $ops->map(static function ($op) use ($offers, $checkouts) {
                $receipt = $checkouts[$op->id]['catalogue'] ?? throw new \DomainException('No catalogue receipt.');
                $s = new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\SaleSelection(...$receipt);
                if ($s->serverId !== (int)$op->server_id || $s->fingerprint !== $op->account_fingerprint
                    || $s->action !== $op->action || $s->term !== (int)$op->term || $s->tld !== $op->domain->tld) {
                    throw new \DomainException('Frozen catalogue binding changed.');
                }
                // Staff saves move offer revisions; the issued invoice stands while the same sale still fits it.
                return $offers->paymentSelection($s, $op->domain->domain, $op->cost['estimated'], (string)$op->amount);
            })->values()->all();
            foreach ($selections as $s) { $offers->validate($s); }
            $deadline = $this->clock->now()->modify('+'.self::READ_SECONDS.' seconds');
            foreach ($ops->values() as $i => $op) {
                if (!in_array($op->state, self::OPEN, true)) { continue; }
                $stamp = hash('sha256', json_encode(get_object_vars($selections[$i]), JSON_THROW_ON_ERROR));
                $answer = $this->answer($op, $deadline, $stamp);
                // A cached clear/taken answer has exactly the same local post-read guard.
                foreach ($selections as $s) { $offers->validate($s); }
                if (in_array($answer, [self::CLEAR, self::UNKNOWN], true)) { continue; }
                $notice = self::notice($answer, $op->domain->domain);
                $guard = static function () use ($offers, $selections): void {
                    try { $offers->admit($selections); }
                    catch (\Throwable) { throw new \RuntimeException('Local catalogue evidence changed.'); }
                };
                $closed = app(AcquisitionRetirement::class)->closeUnpaid((int)$invoice->id, $notice, $guard);
                if (!in_array($op->domain->domain, $closed['also'], true)) { self::refused($invoice, 'close_failed'); return $unavailable; }
                self::refused($invoice, $answer);
                return [...$notice, ...$closed, 'name' => $op->domain->domain,
                    'also' => array_values(array_diff($closed['also'], [$op->domain->domain]))];
            }
            return null;
        } catch (PaymentPriceChanged $e) {
            self::refused($invoice, 'price_changed', $e);
            return [...$unavailable, 'text' => "The price of {$e->name} went up after this invoice was issued. You have not been charged. Try again later, or contact us for a new invoice."];
        } catch (\Throwable $e) { self::refused($invoice, 'unavailable', $e); return $unavailable; }
    }
    /** Every refusal leaves a reason. Only local refusal messages are logged; other exceptions log their class. */
    private static function refused(Invoice $invoice, string $reason, ?\Throwable $e = null): void
    {
        Log::warning('Domains pay refused.', ['invoice_id' => (int)$invoice->id, 'reason' => $reason,
            ...($e === null ? [] : ['exception_class' => $e::class]), ...($e instanceof \DomainException ? ['detail' => $e->getMessage()] : [])]);
    }

    private function orders(Invoice $invoice): Collection
    {
        return Operation::with('domain')->withAcquisitionStep()->where('invoice_id',$invoice->id)->whereIn('action',['register','transfer'])->whereIn('state',[...self::OPEN,'held'])
            ->orderBy('id')->get();
    }
    /** A temporary Live opt-out stops payment without cancelling an invoice or a retained attempt. */
    private static function sellingStopped(Operation $op): bool
    {
        $account=Account::where('server_id',$op->server_id)->first();
        if($account?->environment!=='live'){return false;}
        try{$b=AccountBindings::binding($account);return $b->fingerprint!==$op->account_fingerprint||!Offers::salesFeature($b,$op->action,false);}
        catch(\Throwable){return true;}
    }
    /** One read per order per minute. Unknown is cached too, so a registrar outage costs each click nothing. */
    private function answer(Operation $op,\DateTimeImmutable $deadline, string $stamp): string
    {
        $key='domains.pay-check.'.$op->id.':'.$stamp;
        $cached=fn()=>Cache::get($key);
        $read=function()use($key,$op,$deadline,$cached):string {
            $known=$cached();if(is_string($known)){return $known;}
            $answer=LiveReservations::forConsumer(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Cart, fn () => $this->read($op,$deadline));Cache::put($key,$answer,self::CACHE_SECONDS);return $answer;
        };
        try{return Cache::lock($key.'.lock',self::READ_SECONDS+5)->block(self::READ_SECONDS,$read);}
        catch(\Throwable){return self::UNKNOWN;}
    }
    private function read(Operation $op,\DateTimeImmutable $deadline): string
    {
        try{
            $reader = $this->bindings->reader((int) $op->server_id);
            $binding = $reader->binding();
            if ($binding->fingerprint !== $op->account_fingerprint) { return self::UNKNOWN; }
            $driver = $this->bindings->acquisitionPreflightReader($binding, reader: $reader);
            $query=OperationClaims::query($op,$op->domain);$started=$this->clock->now();
            $context=new RequestContext($binding,RequestOrigin::Interactive,$deadline,new RequestBudget(2),$this->clock,Runtime::limiter());
            $availability=$driver->availability($query,$context);
            if(!self::answered($binding,$availability)){return self::UNKNOWN;}
            $facts=$availability->evidence();
            if($query->action===Action::Register&&!$facts->allowsRegistrationTerm($query->years)){return self::TERM;}
            if($facts->available===false){return $op->action==='transfer'?self::NOT_TRANSFERABLE:self::TAKEN;}
            if($facts->premium===true){return self::CHANGED;}
            if($facts->available===null){return self::UNKNOWN;}
            $quote=$driver->quote($query,$context);
            if(!self::answered($binding,$quote)){return self::UNKNOWN;}
            $cost=WriteMoney::cost($quote->evidence()->quote,$query,$started,$this->clock->now());
            if(!$cost){return self::UNKNOWN;}
            // The live quote must fit both the issued debt and its frozen registrar spending authority.
            return WriteMoney::compare($cost->amount,(string)$op->amount)>0
                || WriteMoney::compare($cost->amount,$op->cost['estimated'])>0?self::CHANGED:self::CLEAR;
        }catch(\Throwable){return self::UNKNOWN;}
    }
    private static function answered(AccountBinding $binding,DriverResult $result): bool
    {$binding->requireMatch($result->binding);return $result->disposition===Disposition::Accepted;}
    /** The notice for the owner's cancelled invoice whose domain order closed, as the search page shows it. */
    public static function closedOrder(?User $owner,Invoice $invoice): ?array
    { return $owner&&$invoice->status==='cancelled'&&(int)$invoice->user_id===(int)$owner->id?self::returning($invoice):null; }
    private static function returning(Invoice $invoice): ?array
    {
        $op=Operation::with('domain')->where('invoice_id',$invoice->id)->where('safe_code',UnpaidAcquisitionProof::CODE)->orderBy('id')->get()
            ->first(fn($op)=>AcquisitionRetirement::notice($op->policy['unpaid_retirement']??null)!==null);
        if(!$op){return null;}
        $audit=$op->policy['unpaid_retirement'];
        $paid=InvoiceMoney::succeeded((int)$invoice->id);
        return [...($paid?self::notice('paid_late'):AcquisitionRetirement::notice($audit)),'name'=>$op->domain->domain,'invoice'=>$audit['reissued_invoice']??null,'also'=>[]];
    }
    private static function send($component,array $closed): void
    {
        // Only a closed order has a link to search again. Any other refusal leaves the invoice open and says why here.
        if(!isset($closed['link'])){$component->notify($closed['text'],'error');return;}
        session()->flash('domains.closed',$closed);
        $component->redirect(route('domains.domains.search',['name'=>$closed['name']]));
    }
}
