<?php
// Enom 444f31c DomainController/DomainManager owner projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, Operations};
use App\Models\{Invoice,User};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Capabilities,Support};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Money\Returns\ReturnOutcome, Presentation\OwnedDomain, Presentation\RequestStatus, Presentation\StaffTime, Presentation\StatusPill};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Contract\RegistrarProfile, Dispatch\Accounts, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, UnpaidAcquisitionProof};
use Paymenter\Extensions\Servers\Domains\Renewal\{BillingCalendar, Execution\RenewalRepeatWait};
use Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry;
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    DomainManagement, ManagementEvidence, ManagementNameservers, ManagementProgress, ManagementSequence, OwnerPorts,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    AcquisitionSetup, ContactRecovery, NewDomainDns, RegistrationDns,
};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{DisputeRecoveries, ReceiptReturns};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, OwnerAutoRenew, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalAutoPay, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
final readonly class OwnedDomains
{
    /** History change label for each management request action. */
    private const CHANGES = ['nameservers'=>'Nameservers','contacts'=>'Contacts','contact_profile'=>'Contacts','lock'=>'Transfer lock',
        'forwarding'=>'Forwarding','privacy_enable'=>'WHOIS privacy','privacy_disable'=>'WHOIS privacy',
        'auto_renew_off'=>'Auto-renew','auth_code_email'=>'Auth code','dns'=>'DNS records','srv'=>'DNS records',
        'ds_add'=>'DNSSEC','ds_delete'=>'DNSSEC','glue_add'=>'Glue records','glue_update'=>'Glue records','glue_delete'=>'Glue records'];
    /** Holds only the owner can clear. */
    private const OWNER_HOLDS = ['contact_details_required','nameservers_required','transfer_setup_review_required'];
    public function __construct(private Clock $clock, private OwnerPorts $ports, private ?DomainManagement $engine = null, private ?DomainBilling $billing = null) {}
    /** Always query current native AND ledger ownership; IDs are locators, never authority. */
    public function owned(User $user, int $id): Domain
    {
        return Domain::whereKey($id)->where('user_id',$user->id)->nativeOwner($user->id)->firstOrFail();
    }
    public function operation(Domain $domain): ?Operation
    {
        return self::acquisition($domain->operations()->whereIn('action',['register','transfer'])->where('authority_generation',$domain->authority_generation)->where('account_fingerprint',$domain->account_fingerprint)->orderByDesc('id')->limit(1)->get(),$domain);
    }
    public static function acquisition($operations, Domain $d): ?Operation
    { return $operations->filter(fn($op)=>in_array($op->action,['register','transfer'],true)&&$op->authority_generation===$d->authority_generation&&$op->account_fingerprint===$d->account_fingerprint)->sortByDesc('id')->first(); }
    public static function readsOrderMoney(Operation $op): bool
    {
        return $op->moneyRecorded() && ($op->state === 'rejected' || $op->safe_code === UnpaidAcquisitionProof::CODE);
    }
    /** Where a pending order stands for its owner: unpaid with the invoice link, paid, cancelled (money: where the payment went, as ReceiptReturns::status, and what is still on its way), or failed. Empty otherwise. Paid says what's still the owner's in next: setup_required, awaiting_code, or null for nothing.
     * $closed: the service is cancelled, so payment can no longer start an order that hasn't been sent (InvoiceFunding::requireInitialFacts). */
    public static function order(Domain $d, ?Operation $op, ?Invoice $invoice, bool $closed=false, ?array $paying=null, ?\Closure $moneyFor=null): array
    {
        if (!$op) { return []; }
        $kind=$op->action==='transfer'?'transfer':'registration';
        $moneyFor ??= static fn (int $id): array => InvoiceMoney::project($id);
        if($op->state==='rejected' && self::readsOrderMoney($op)){
            try{$money=$moneyFor((int)$op->invoice_id);$returned=ReceiptReturns::status($op,$money);$open=($returned[0]??'review')==='review'?0:ReturnOutcome::of($op,$money)->pending();}
            catch(\Throwable){[$returned,$open]=[['review',0,0],0];}
            if(($returned[0]??'zero')!=='zero'){return ['state'=>'cancelled','kind'=>$kind,'money'=>[...$returned,$open]];} // A zero return has no customer words.
        }
        $approved=$op->state==='rejected'&&($op->safe_code==='refund_approved'||$op->returnDecided()&&in_array($op->safe_code,[...WriteHeld::FINAL_REFUSALS,TransferRejections::CODE],true))&&in_array($d->status,['registration_pending','transfer_pending',$kind.'_rejected'],true);
        $late=$op->safe_code===UnpaidAcquisitionProof::CODE&&$op->moneyRecorded();
        // Account credit has no return status, so its recorded amount is read here. Unreadable or blocked invoice money still keeps it in review.
        $credit=null;
        if($approved&&$op->returnDecided()||$late){
            try{$money??=$moneyFor((int)$op->invoice_id);$credit=self::creditUnsafe($op,$money)?null:ReturnOutcome::of($op,$money)->amount();}catch(\Throwable){}
            if($credit===null){return ['state'=>'cancelled','kind'=>$kind,'money'=>['review',0,0,0]];}
        }
        $added=$credit?['money'=>['credited',0,$credit,0]]:[];
        // Applying the credit closes the domain row too. The order still reads Cancelled, as its request does. Approval alone adds no money: the credit can fail and retry. A paid order's close authority comes only from staff Cancel and refund.
        if ($approved) {
            $pending=$op->funding_basis==='paid_invoice'&&!$op->returnDecided()&&$op->closeAuthority()!==null;
            return ['state'=>'cancelled','kind'=>$kind,...($pending?['money'=>['pending',0,0,PricingRule::minor($op->amount)]]:$added)];
        }
        if ($late) { return ['state'=>'cancelled','kind'=>$kind,...$added]; }
        if (!in_array($d->status,['registration_pending','transfer_pending'],true)) { return []; }
        if ($op->state==='rejected') { return RequestStatus::closed($op->state,$op->safe_code)?[]:['state'=>'failed','kind'=>$kind]; }
        // A closed service cancels work nobody has picked up; a worker's claim is still being finished.
        if ($closed && Operations::unclaimed($op)) { return ['state'=>'cancelled','kind'=>$kind,...self::unpaidCancel($op,$invoice,$paying)]; }
        if (Operations::waitsForPayment($op) && $invoice?->status==='pending') { return ['state'=>'unpaid','kind'=>$kind,'invoice'=>route('invoices.show',$invoice)]; }
        if (Operations::waitsForPayment($op) && $invoice?->status==='cancelled') { return ['state'=>'cancelled','kind'=>$kind,...self::unpaidCancel($op,$invoice,$paying)]; }
        // A lost reply keeps its answer deadline on the page even while another read is scheduled.
        $retrying=RegistrarCheck::nextAt($op)!==null&&($op->policy['status_check']['outcome']??null)!=='awaiting_answer';
        $next=match (true) {
            $op->state==='held'&&in_array($op->safe_code,self::OWNER_HOLDS,true) => 'setup_required',
            $op->action==='transfer'&&!TransferInputs::validCode($op->payload['epp']??null) => 'awaiting_code',
            // With default nameservers the registration goes ahead without the owner: choosing them is optional, never Action required.
            !Profiles::of($d->registrar_key)?->implicitNameservers&&!isset($op->policy['owner_setup'])&&in_array($op->state,['waiting','queued'],true)&&AcquisitionRetryProof::virgin($op) => self::defaultNameservers($op) ? 'setup_optional' : 'setup_required',
            default => null,
        };
        return $invoice?->status==='paid'&&in_array($op->state,['waiting','queued','pending','held','uncertain'],true)?['state'=>'paid','kind'=>$kind,'next'=>$next,'progress'=>$op->state,'retrying'=>$retrying,...($op->safe_code==='new_account_review_required'?['confirmation'=>true]:[]),...($op->funding_basis==='complimentary'?['complimentary'=>true]:[]),...(isset($op->policy['status_check'])&&!$retrying?['check'=>RegistrarCheck::forCustomer($op)]:[])]:[];
    }
    /** Credit a lost dispute removed from this order's receipt cannot be spent, even when another order recorded the removal. */
    private static function creditUnsafe(Operation $op, array $money): bool
    { return DisputeRecoveries::creditRemoved($op,$money)||$money['N']+$money['recoveredElsewhere']<0; }
    private static function defaultNameservers(Operation $op): bool
    { try { return NewDomainDns::forOperation($op) !== []; } catch (\Exception) { return false; } }
    /** A cancelled order nobody paid or is paying: a normal cancel with nothing to review.
     * $paying: invoice ids with a payment that succeeded or is processing, from the caller's batch (DomainStateInputs::paying). Null reads this invoice. */
    private static function unpaidCancel(Operation $op, ?Invoice $invoice, ?array $paying): array
    {
        if (!Operations::waitsForPayment($op) || $invoice?->status==='paid') { return []; }
        $id=$op->invoice_id===null?null:(int)$op->invoice_id;
        $moving=$id!==null&&($paying===null?InvoiceMoney::moving($id):in_array($id,$paying,true));
        return $moving ? [] : ['unpaid'=>true];
    }
    /** The service is gone, or a cancellation or native intent stops it. */
    public static function closed(?string $serviceStatus, bool $stopped): bool
    { return !in_array($serviceStatus,['pending','active'],true)||$stopped; }
    /** The status from current payment and saved inputs: the request can still await payment or a code until it is picked up. */
    public static function orderStatus(array $state, Domain $d, array $order): array
    {
        return match (true) {
            ($order['state']??null)==='cancelled' => ($order['unpaid']??false)||in_array($order['money'][0]??null,['refunded','credited','returned'],true)?['cancelled',null]:['needs_review','Order cancelled'],
            ($order['state']??null)==='failed' => [$order['kind']==='transfer'?'transfer_rejected':'registration_rejected',null],
            ($order['state']??null)==='paid'&&in_array($state[0],['awaiting_payment','awaiting_code'],true) => [in_array($order['next']??null,['setup_required','awaiting_code'],true)?$order['next']:$d->status,null],
            default => $state,
        };
    }
    /** Why a History change failed, in owner words. A test call cap stops the change before it is sent. */
    public const ASK_US=' Contact support to make this change.';
    /** A failed change the customer can't redo asks them to contact us, not to try again. */
    public static function askUs(?array $row, bool $canEdit): ?array
    {
        if ($row===null || $canEdit) { return $row; }
        return ['text'=>preg_replace('/(?:'.preg_quote(ManagementProgress::TRY_AGAIN,'/').'|'.preg_quote(ManagementProgress::CHECK_FIRST,'/').')$/D',self::ASK_US,$row['text'])]+$row;
    }
    private static function failure(Operation $entry): string
    {
        if ($entry->action==='auth_code_email' && ManagementEvidence::staffFailed($entry)) { return RequestStatus::EMAIL_NOT_CONFIRMED; }
        return ManagementEvidence::outcome($entry) ?? RequestStatus::NOT_MADE;
    }
    /** Where the auth code email goes: the saved address, with whose it is when $whose, or whose alone when none is saved. */
    public static function authCodeRecipient(Domain $d, bool $whose = false): string
    {
        $role=Profiles::of($d->registrar_key)?->authCodeTo??'registrant'; $admin=$role==='admin';
        try { $address=self::contacts($d)[$role]['email_address']??null; } catch (\Throwable) { $address=null; }
        if (!filled($address)) { return $admin?'the admin contact’s email address':'the domain owner’s email address'; }
        return $address.($whose?($admin?', the domain’s admin contact':', the domain owner’s address'):'');
    }
    /** The staff line: the registrar's own mail brings the code, and none from us follows. */
    public static function authCodeRoute(Domain $d): string
    { return self::authCodeSender($d).' emails the auth code to '.self::authCodeRecipient($d,true).'.'; }
    /** The line under Transfer lock or Auth code while a completed acquisition is in the 60-day window. */
    public static function transferOutFrom(?Operation $op, \DateTimeImmutable $now): ?string
    {
        return self::transferOutWindow($op, $now)['transferFrom'] ?? null;
    }

    /** @return array{transferFrom: string, transferOutDate: string}|null */
    private static function transferOutWindow(?Operation $op, \DateTimeImmutable $now): ?array
    {
        if (!$op || $op->state!=='succeeded' || !in_array($op->action,['register','transfer'],true) || !$op->completed_at) { return null; }
        $at=$op->completed_at; $from=(new \DateTimeImmutable($at instanceof \DateTimeInterface ? $at->format(DATE_ATOM) : (string) $at))->setTimezone(new \DateTimeZone('UTC'))->modify('+60 days');
        if ($from<=$now) { return null; }

        $date = StaffTime::day($from);
        return [
            'transferFrom' => 'You can transfer out from '.$date.'.',
            'transferOutDate' => $date,
        ];
    }
    /** Who sends it: the registrar mails the code itself, so no mail from us follows. */
    public static function authCodeSender(Domain $d): string
    { return Accounts::displayName($d->registrar_key)??'Enom'; }
    /** The domain and registrar take this change at all, whatever a switch says right now. */
    private static function supported(Domain $d, ?Capabilities $caps, string $cap): bool
    { return $d->status==='active' && $d->service?->status==='active' && $caps?->get($cap==='srv'?'dns':$cap)->support===Support::Supported; }
    public function offersAuthCode(Domain $d): bool
    { try { return self::supported($d,$this->ports->forDomain($d)->capabilities(),'auth_code_email'); } catch (\Exception) { return false; } }
    /** $in: the page's own reader of this domain. */
    public function present(Domain $d, bool $forms = true, ?DomainStateInputs $in = null): OwnedDomain
    { return $this->pages([$d], $forms, $in)[$d->id]; }
    /** A customer's domains, read together: one domain is a list of one. @param iterable<Domain> $domains @return array<int,OwnedDomain> by domain id */
    public function pages(iterable $domains, bool $forms = false, ?DomainStateInputs $in = null): array
    {
        $domains = collect($domains);
        if ($domains->isEmpty()) { return []; }
        return AccountPageReads::during(function () use ($domains, $forms, $in): array {
            $in ??= DomainStateInputs::of($domains); $pages = [];
            foreach ($domains as $d) { $pages[$d->id] = $this->page($d, $forms, $in); }
            return $pages;
        });
    }
    private function page(Domain $d, bool $forms, DomainStateInputs $in): OwnedDomain
    {
        if ($d->adoptionPending()) {
            $pill=StatusPill::of('adoption_pending');
            return new OwnedDomain($d->domain, $pill['label'], $pill['tone'], null, 'Paused during setup', null,
                ['show'=>route('domains.domains.show',$d->id)], [], ['required'=>false,'contacts'=>false], [], [],
                $in->account($d)?->environment==='test', setupPending:true, statusReasonKey:'adoption_pending', statusReason:$pill['reason'], demo:DemoData::is($d));
        }
        // Status, order and renewal come from the projection the Domains list also reads.
        $entries=$in->requests($d);$state=DomainStates::project($d,$in,$this->clock->now());
        $op=$state->acquisition; $obs=$d->observation??[]; $service=$d->service;
        $renewalState=$state->stops;$policy=$renewalState['policy'];$order=$state->order;$pill=StatusPill::of(...$state->status);
        $actions=['show'=>route('domains.domains.show',$d->id),'setupSave'=>route('domains.domains.setup-save',$d->id),'contactsSave'=>route('domains.domains.contacts-save',$d->id),'codeSave'=>route('domains.domains.code-save',$d->id)]; $management=[]; $caps=null;
        try { $caps=$this->ports->forDomain($d)->capabilities(); } catch (\Throwable) {}
        $profile=Profiles::of($d->registrar_key);
        $setup=['contacts'=>false,'required'=>false,'nameservers'=>false,'defaults'=>$profile?->implicitNameservers??false,'defaultNameservers'=>[]];
        if ($caps && $op && ($op->state!=='held'||in_array($op->safe_code,['contact_details_required','transfer_setup_review_required','nameservers_required'],true))
            && in_array($op->state,['waiting','queued','held'],true) && AcquisitionRetryProof::virgin($op)
            && $op->completed_at===null
            && in_array($service?->status,['pending','active'],true) && !$service->cancellation
            && in_array($d->status,['registration_pending','transfer_pending'],true)) {
            try { $defaults=NewDomainDns::forOperation($op); } catch (\Throwable) { $defaults=[]; }
            $setup['defaults']=AcquisitionSetup::ownerDefaults($d,$op,$defaults);$setup['defaultNameservers']=$defaults;
            $setup['nameservers']=$op->action==='register'||$profile?->transferCustomNameservers;
            $setup['required']=!isset($op->policy['owner_setup']) && $setup['nameservers'];
        }
        if ($caps && $op?->state==='held' && $op->safe_code==='contact_details_required' && ContactRecovery::provenUnsent($op)
            && in_array($service?->status,['pending','active'],true) && !$service->cancellation
            && in_array($d->status,['registration_pending','transfer_pending'],true)) { $setup['contacts']=true; }
        if ($setup['required']||$setup['contacts']) { $actions['setup']=route('domains.domains.setup',$d->id); }
        $transfer=['open'=>false,'received'=>false,'paid'=>false,'deadline'=>null,'held'=>false,'unchecked'=>false,'phase'=>'held'];
        if ($op?->action==='transfer' && $d->status==='transfer_pending') {
            $transfer['notice']=\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::for($op,$this->clock->now()->getTimestamp());
            $transfer['received']=TransferInputs::validCode($op->payload['epp']??null);
            $transfer['paid']=$in->invoice($op->invoice_id,$d)?->status==='paid';
            $deadline=TransferInputs::deadline($op,$this->clock->now());
            $transfer['deadline']=$deadline?TransferInputs::lastDay($deadline,$this->clock->now()):null;
            $transfer['open']=in_array($op->state,['waiting','queued','held'],true)
                && AcquisitionRetryProof::virgin($op)
                && (!$transfer['paid']||$deadline!==null&&$this->clock->now()<$deadline)
                && ($op->state!=='held'||TransferInputs::holdTakesCode($op));
            $transfer['held']=!$transfer['open'];
            $transfer['phase']=$transfer['open']?'editing':match(true) {
                $op->state==='pending'||Operations::worker($op)!==null=>'pending', $op->state==='uncertain'=>'review',
                $deadline!==null&&$this->clock->now()>=$deadline=>'cutoff',
                $transfer['paid']&&$deadline===null=>'payment',default=>'held' };
            if (!$transfer['open']) {
                $setup['required']=false;
                $setup['contacts']=$setup['contacts'] && $transfer['paid'] && TransferInputs::contactsEditable($op,$this->clock->now());
                if (!$setup['contacts']) { unset($actions['setup']); }
            }
            if ($op->state==='held' && $op->safe_code==='transfer_setup_review_required') { $transfer['phase']='setup_review'; }
            $transfer['unchecked']=($op->acquisitionAttempt()?->transferAdmission()['rdap_unchecked']??null)===true;
            $actions['code']=route('domains.domains.code',$d->id);
        }
        $progress=$d->provenance === 'adopted' ? [['label' => 'Imported', 'state' => 'Completed']] : [];
        // A confirmed departure's own rows say what happened to the requests it closed.
        $departed=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DepartedHistory::closed($d);
        $moneyFor=$in->money();$bill=$in->invoice($op?->invoice_id,$d);$events=OwnerEvents::order($op,$bill);
        if ($state->status[0]==='needs_review' && in_array($order['state']??null,['cancelled','failed'],true)) { $order['reviewInvoice']=OwnerEvents::link($bill); }
        foreach ($entries->take(100) as $entry) {
            try {
                $invoice=$entry->action==='renew'?$in->invoice($entry->invoice_id,$d):null;
                if (($late=RenewalCycles::lateNote($entry,moneyFor:$moneyFor))!==null) { $progress[]=['label'=>'Renewal','state'=>'Cancelled','date'=>$entry->updated_at?->toIso8601String(),'note'=>$late,'invoice'=>OwnerEvents::link($invoice)]; continue; }
                // Only the generic row goes; a late payment's return status above stays.
                if (in_array((int)$entry->id,$departed,true)) { continue; }
                if ($entry->action==='renew') {
                    if (($told=OwnerEvents::renewal($entry,$invoice,$in))!==null) { array_push($events,...$told); continue; }
                    $progress[]=['label'=>'Renewal','state'=>RequestStatus::SET[RequestStatus::key(RequestStatus::readsAs($entry->state,$entry->safe_code))][0],'date'=>$entry->updated_at?->toIso8601String(),'note'=>null,'invoice'=>OwnerEvents::link($invoice)];
                    continue;
                }
                // One row per request: a planned change's steps are told by the one that decides it.
                $changed=[];
                if (ManagementSequence::index($entry->policy['management']??null)!==null) {
                    if (ManagementSequence::parentKey($entry->policy['management'])!==null) { continue; }
                    if (in_array($entry->action,['dns','srv'],true)) { $changed=OwnerRecords::changes($entry,$d,$entries); } $entry=ManagementSequence::deciding($entry,$entries);
                }
                $key=ManagementProgress::statusKey($entry,$d);
                $label=self::CHANGES[$entry->action]??null;
                if ($key===null || !$label) { continue; }
                $locked=$entry->policy['management']['input']['locked']??null;
                if ($entry->action==='lock' && is_bool($locked)) { $label.=$locked?' On':' Off'; }
                if (ManagementProgress::setting($entry->action)==='privacy') { $label.=$entry->action==='privacy_enable'?' On':' Off'; }
                // The same word staff read on the domain's Activity rail. A forward under way says what its settings row says.
                $word=RequestStatus::SET[$key][0];
                $row=$entry->action==='forwarding' && $key==='in_progress'?ManagementProgress::for($d)['forwarding']??null:null;
                $progress[]=['label'=>$label,'state'=>$word,'says'=>($row['id']??null)===(int)$entry->id?$row['text']:null,'date'=>$entry->updated_at?->toIso8601String(),'note'=>$word==='Failed'?self::failure($entry):null,'changed'=>$changed,
                    'noteComplete'=>$entry->action==='nameservers' && $entry->safe_code==='management_provider_refused' || $entry->action==='auth_code_email' && ManagementEvidence::staffFailed($entry),
                    'by'=>(int)$entry->authorized_by!==(int)$d->user_id?'Staff':null,'setting'=>ManagementProgress::setting($entry->action)];
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                if ($label=self::CHANGES[$entry->action]??null) {
                    $progress[]=['label'=>$label,'state'=>'Unreadable','date'=>$entry->updated_at?->toIso8601String(),'note'=>ManagementProgress::UNREADABLE];
                }
            }
        }
        foreach (array_slice($obs['corrections']??[],0,100) as $row) {
            if(($row['section']??null)==='nameservers' && $op?->action==='register' && ($row['original_key']??null)===$op->operation_key){continue;}
            $label=['contacts'=>'Contacts','nameservers'=>'Nameservers','privacy'=>'WHOIS privacy','auto_renew'=>'Auto-renew'][$row['section']??'']??null;
            if ($label) { $progress[]=['label'=>$label,'state'=>'Under review','date'=>$entries->firstWhere('operation_key',$row['operation_key']??null)?->updated_at?->toIso8601String()]; }
        }
        if ($caps) { $setup['maxNameservers']=$profile?->maxNameservers??Profiles::MAX_NAMESERVERS; }
        try { $contactOperations=$forms?self::pageContactOperations($d,$entries):collect(); $contacts=self::contacts($d,$contactOperations); } catch (\Throwable) { $contacts=null; }
        $progressBySetting=$forms?ManagementProgress::forCustomer($d):[];
        if ($forms) {
            $labels=['glue'=>'Glue records','nameservers'=>'Nameservers','contacts'=>'Contacts','lock'=>'Transfer lock','privacy'=>'WHOIS privacy','auto_renew_off'=>'Renewal settings','auth_code_email'=>'Auth code'];
            $labels+=['dns'=>'DNS records',...(($profile?->separateSrv??true)?['srv'=>'SRV records']:[]),'ds'=>'DNSSEC'];
            $dnsStopped=DepartureChecks::dnsStopped($d)!==null;
            foreach ($labels as $cap=>$label) {
                // Even without an editor or an active registrar connection, keep the saved records for copying.
                if ($dnsStopped && in_array($cap,['dns','srv'],true)) {
                    $management[$cap]=['label'=>$label,'unavailable'=>true];
                    continue;
                }
                if ($cap==='privacy') {
                    if (!self::offersPrivacy($d)) { continue; }
                    if (!SiteRules::allowsPrivacy($d->registrar_key,$d->tld)) {
                        $management[$cap]=['label'=>$label,'excluded'=>$d->tld,'unavailable'=>true];
                        continue;
                    }
                }
                $supported=self::supported($d,$caps,$cap);
                if ($policy!==null && ($cap!=='contacts'||$contacts!==null) && $supported && !RenewalStop::blocksExisting($renewalState) && !($policy['automatic_spend_paused']??false)) { $management[$cap]=['label'=>$label]; }
            }
            $inUse=RegistrationDns::registrarDns($d);
            if ($caps) {
                if (isset($management['nameservers'])) { $management['nameservers']['max']=$setup['maxNameservers']; $management['nameservers']['letterEnding']=$profile?->letterEnding??false; $choice=ManagementNameservers::choice($d,$this->ports);$management['nameservers']['defaultServers']=$choice['servers'];$management['nameservers']['defaultError']=$choice['error'];
                    $management['nameservers']['defaults']=$management['nameservers']['defaultServers']!==[];
                    $management['nameservers']['registrar']=ManagementNameservers::registrar($d);$management['nameservers']['own']=$profile?->nameservers??[];
                    // Only a confirmed readback supplies current nameservers; otherwise the form starts empty.
                    $management['nameservers']['current']=$now=self::storedNameservers($d);$site=$choice['servers'];
                    // The set that answers now: the registrar's own, the site's, or the customer's.
                    $management['nameservers']['inUse']=match(true){$inUse===true=>'registrar',!$now=>null,!array_diff($now,$site)&&!array_diff($site,$now)=>'site',default=>'custom'}; }
                if (isset($management['contacts'])) { $management['contacts']+=self::contactForm($d,$contacts)+['digest'=>self::contactsFormDigest($d,$contactOperations)]; }
                if (isset($management['auth_code_email'])) { $to=self::authCodeRecipient($d); $management['auth_code_email']['route']=self::authCodeSender($d).' emails it to '.$to.'.'; $management['auth_code_email']['recipient']='By email to '.$to; }
                if ($window = self::transferOutWindow($op, $this->clock->now())) {
                    // Show the notice in the first available row.
                    foreach (['lock', 'auth_code_email'] as $cap) {
                        if (isset($management[$cap])) {
                            $management[$cap] += $window;
                            break;
                        }
                    }
                }
                // Lock and privacy as last read from the registrar, null until read.
                foreach (['lock'=>'locked','privacy'=>'privacy'] as $cap=>$fact) { if (isset($management[$cap])) { $management[$cap]['state']=self::storedFlag($d,$cap,$fact); } }
            }
            // The registrar keeps a list whatever the nameservers. While others answer it is only saved.
            if ($inUse===null) { unset($management['dns'],$management['srv']); }
            elseif (isset($management['dns'])) { $management['dns']['saved']=!$inUse; }
            try {
                $sections=$forms&&array_intersect(array_keys($management),['dns','srv','ds','glue'])?ObservationProjection::sections($d):[];
                $records=$sections?OwnerRecords::forDomain($d,$sections):[];
            } catch (\Illuminate\Contracts\Encryption\DecryptException) { $sections=$records=[]; }
            $recordCheckHeld=$forms&&$management&&ObservationRecords::stopped($d)&&!DepartureChecks::suspected($d);
            foreach ($management as &$section) { $section['recordCheckHeld']=$recordCheckHeld; } unset($section);
            foreach (['dns','srv','ds','glue'] as $kind) {
                if (isset($management[$kind])) { $management[$kind]['records']=$records[$kind]??null; $management[$kind]['asOf']=$kind==='glue'?GlueRecords::asOf($d,$sections):($sections[$kind]['at']??null); if ($kind==='glue') { $management[$kind]['ipv4Only']=$profile?->ipv4GlueOnly??false; } }
                if (isset($management[$kind],$records[$kind.'_digest'])) { $management[$kind]['digest']=$records[$kind.'_digest']; }
            }
            // The types the page offers, and the rows we can only show.
            if (isset($management['dns'])) { $management['dns']+=['fixed'=>$records['dns_fixed']??[],'types'=>$profile?->dnsTypes??array_keys(DnsRecord::TYPES)]; }
            $forward=OwnerRecords::forwarding($d,$records,$progressBySetting['forwarding']['stopped']??false);
            if ($forward && isset($management['dns'])) {
                $management['dns']['blocked']=$forward['blocked'];
                if (isset($management['nameservers'])) { $management['nameservers']['risk']=$forward['risk']; }
                if ($forward['show']) { $management['forwarding']=['label'=>'Forwarding','redirecting'=>$progressBySetting['forwarding']['redirecting']??false]+$forward; }
            }
            if (isset($management['ds'])) { $management['ds']['types']=$profile?->dsTypes??RegistrarProfile::COMMON_DS; }
        }
        $renewal=$state->renewal; $price=null;
        try { if($service?->currency_code==='USD'){$price=MoneyDisplay::charge($in->price($d,$service,$this->clock->now()));} } catch(\Throwable){}
        foreach ($management as $key=>&$section) {
            // DNS records have a page of their own for every type.
            $url=static fn(string $form)=>in_array($form,['dns','srv'],true)?route('domains.domains.dns',$d->id):route('domains.domains.manage',[$d->id,$form]);
            $section['url']=$url($key); $section['actions']=[];
            if (!empty($section['unavailable'])) { continue; }
            $intents=match($key) { 'contacts'=>['contacts'],
                'ds'=>['ds_add','ds_delete'],'glue'=>['glue_add','glue_update','glue_delete'],
                'privacy'=>['privacy_enable','privacy_disable'],default=>[$key] };
            foreach ($intents as $form) { $section['actions'][$form]=$url($form); }
        } unset($section);
        $unavailable=$forms && $d->status==='active' && $service?->status==='active'; $refused=null;
        if ($management && $forms) {
            $all=array_merge(...array_values(array_map(fn($section)=>array_keys($section['actions']),$management)));
            try { $allowed=Runtime::management($d,$this->engine)?->available($d->service->user,$d,$this->ports->forDomain($d),$all,$refused)??[]; } catch (\Throwable) { $allowed=[]; }
            // While one change runs the registrar takes no other (DomainManagement::available refuses with its id), so the rows
            // the registrar supports keep their values alone, and the running change says when they open.
            $forwardPending=$progressBySetting['forwarding']['pending']??false;
            $busy=is_int($refused)?array_key_first(array_filter($progressBySetting,fn($row)=>$row['pending'])):null;
            $busyLabel=$busy===null?null:self::lowerKeepingAcronyms(collect($management)->first(fn($section,$key)=>ManagementProgress::setting($key)===$busy)['label']??str_replace('_',' ',$busy));
            foreach ($management as $key=>&$section) {
                $wanted=array_keys($section['actions']);
                $section['actions']=array_intersect_key($section['actions'],array_flip($allowed));
                if (DepartureChecks::suspected($d)&&in_array($key,['ds','glue',...DepartureChecks::REGISTRAR],true)) { $section['departurePaused']=true;continue; }
                $own=$progressBySetting[ManagementProgress::setting($key)]??null;
                if ($key==='forwarding' || $forwardPending || !empty($section['unavailable']) || $section['actions'] || ($own['pending']??false)) { continue; }
                $supported=$caps!==null&&collect($wanted)->contains(fn($action)=>$caps->get(DomainManagement::capability($action))->support===Support::Supported);
                if ($busyLabel!==null && $supported) { $section['waiting']=true; } elseif ($own===null) { unset($management[$key]); }
            } unset($section);
            foreach ($management as $key=>$section) { if (ManagementProgress::setting($key)===$busy && array_column($management,'waiting')) { $management[$key]['resumes']='Other changes can resume when the '.$busyLabel.($busy==='auth_code_email'?' request':' change').' finishes.';break; } }
            $unavailable=!array_filter($management,fn($section)=>$section['actions']) && !array_filter($progressBySetting,fn($row)=>$row['pending']);
        }
        // DNS and SRV records share one setting and one row, so both follow its newest change. A blocked row shows its value and nothing else; History tells how its last change ended.
        foreach ($management as $key=>&$section) { $row=$progressBySetting[ManagementProgress::setting($key)]??null; $section['progress']=($row['settled']??false)||isset($section['waiting'])?null:self::askUs($row,(bool)$section['actions']); } unset($section);
        // Try again only where the customer can make the change, now or once another change is complete; otherwise they ask us.
        $editable=[]; foreach ($management as $key=>$section) { $editable[ManagementProgress::setting($key)]=($editable[ManagementProgress::setting($key)]??false)||$section['actions']||isset($section['waiting']); }
        foreach ($progress as &$row) { if (isset($row['setting'])) { $row['retry']=$editable[$row['setting']]??false; unset($row['setting']); } } unset($row);
        // Only the exact retained issued renewal invoice supplies a due date.
        $renewalDue=isset($state->cycle['invoice'])?$state->due:null;
        $adopted = $d->provenance === 'adopted'; $history = []; $renewalInvoice = [];
        $renewNow = $this->renewNow($d, $forms, $state, $in);
        if ($adopted) {
            if (isset($renewNow['invoice'])) { $renewalInvoice = ['state' => 'pending', 'due' => $renewalDue]; }
            elseif (isset($renewNow['status'])) { $renewalInvoice = ['state' => $renewNow['status'], ...array_intersect_key($renewNow, ['goes' => true,'check'=>true,'note'=>true])]; }
            elseif ($state->imported) { $renewalInvoice = ['state' => 'review']; }
        }
        if ($adopted && $forms) {
            $history = Invoice::where('user_id', $d->user_id)->whereHas('items', fn ($items) => $items->where(fn ($match) => $match
                ->where(fn ($q) => $q->where('reference_type', (new \App\Models\Service)->getMorphClass())->where('reference_id', $d->service_id))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('domains_operations')->where('domain_id', $d->id)
                    ->where('service_id', $d->service_id)->where('action', 'renew')->whereColumn('invoice_id', 'invoice_items.invoice_id')
                    ->whereColumn('invoice_item_id', 'invoice_items.id'))))->withMax(['transactions as succeeded_at' => fn ($q) => $q->where('status', 'succeeded')], 'created_at')->orderBy('id')->get()
                ->map(fn ($i) => ['number' => $i->number ?? (string) $i->id, 'status' => $i->status === 'pending' ? 'Unpaid' : ucfirst($i->status), 'url' => route('invoices.show', $i),
                    'date' => substr((string) ($i->status === 'paid' && $i->succeeded_at ? $i->succeeded_at : $i->created_at), 0, 10)])->all();
        }
        $test=$in->account($d)?->environment==='test';
        // Auto Pay is one account setting on the native Payment methods page.
        if ($service) { $actions['autoPay']=route('account.payment-methods'); }
        if (OwnerAutoRenew::canKeep($renewalState,$state->calendar,$this->clock->now())) { $actions['keep']=route('domains.domains.keep',$d->id); }
        // Nothing but a restore helps in redemption: every row keeps its value and loses its change and its transfer date.
        if ($redemption=$state->status[0]==='redemption') { foreach ($management as &$section) { $section['actions']=[];unset($section['waiting'],$section['resumes'],$section['transferFrom']); } unset($section,$actions['keep']); }
        try { $dnsCorrection=RegistrationDns::pending($op,$d); } catch (\Throwable) { $dnsCorrection=false; }
        if($d->price_mode==='complimentary'){$price=ComplimentaryAccounts::LABEL;}
        $last=$renewal!==''&&BillingCalendar::expiryWarning($state->daysLeft)?BillingCalendar::lastDay($d,$this->clock->now()->getTimezone()):null;
        $invoiceLink=$state->invoiceLink;
        if ($forms&&($order['state']??null)==='unpaid') {
            $invoiceLink=['id'=>$bill->id,'name'=>OwnerEvents::link($bill)[0],'url'=>$order['invoice'],'status'=>$order['processing']?'processing':'pending','action'=>$order['processing']?'open':'pay'];
            $renewalDue=$bill->due_at?->format('Y-m-d');
            if (!$order['processing']) { $invoiceLink['left']=$in->left($bill);$invoiceLink['shared']=AcquisitionRetirement::shared($bill); }
            if (!in_array($bill->id,$in->paying(),true)) { $actions['cancel']=route('domains.domains.cancel-order',$d->id); }
        } elseif ($forms&&($invoiceLink['action']??null)==='pay') { $invoiceLink['left']=$in->left($in->invoice($invoiceLink['id'],$d)); }
        $rejected=$op?->state==='rejected'&&in_array($d->status,['registration_rejected','transfer_rejected'],true)?$op->action:null;
        $page=new OwnedDomain($d->domain,$pill['label'],$pill['tone'],$d->provider_expires_at?->format('Y-m-d'),$renewal,$price,
            $actions,$progress,$setup,$transfer,$management,$test,$unavailable,$renewalDue, changesRefused:$unavailable?$refused:null, history:$history, events:$forms?[...$events,...OwnerEvents::autoRenew($d)]:$events, renewalInvoice:$renewalInvoice, renewalPastDue:StaffTime::pastDue($renewalDue,$this->clock->now()),
            invoicesScheduled:DomainStates::invoicesScheduled($d), autoPayCovers:$forms?DomainStates::autoPay($d,$state,$this->clock):null, autoPayMethod:$policy!==null&&RenewalAutoPay::ready($service)?$service->billingAgreement->name:null, order:$order, autoPay:$policy!==null&&RenewalAutoPay::ready($service), autoPayAccount:$policy!==null&&$service!==null&&RenewalAutoPay::account($service->user), renewNow:$policy===null?[]:$renewNow,
            renewalOff:$renewal==='Off'?RenewalStop::offReason($renewalState):null,
            autoRenew:$forms&&OwnerAutoRenew::available($renewalState)?['url'=>route('domains.domains.auto-renew',$d->id),'enabled'=>!RenewalStop::ownerOff($renewalState),'invoice'=>($state->invoiceLink['open']??false)?rescue(fn()=>RenewalCycles::offEffect($in->cycle($d),$in->ledger($d,collect([$in->cycle($d)]))),null,false):null]:[],
            verification:$forms && in_array($state->status[0],['verify_email','suspended'],true)?ObservationRecords::verification($d):[],
            dnsCorrection:$dnsCorrection, statusReason:$pill['reason'], rejectedAcquisition:$rejected, statusReasonKey:DomainStates::reasonKey($state->status[0],$order,$rejected), demo:DemoData::is($d), syncPaused:DemoData::syncPaused($d), owner:self::owner($contacts??[]),
            departureSuspected:DepartureChecks::suspected($d), restoreFee:$forms?AfterExpiry::fee($d):null, redemption:$redemption, invoiceLink:$invoiceLink, registrar:$renewal===''?null:Accounts::displayName($d->registrar_key), renewBy:BillingCalendar::passed($last,$this->clock->now())?null:$last, complimentary:$d->price_mode==='complimentary', dnsNotice:DepartureChecks::dnsNote($d), daysLeft:$state->daysLeft);
        return \Paymenter\Extensions\Servers\Domains\Presentation\DsState::owner($page,$d,$forms&&$caps!==null);
    }
    /** The requests contacts() reads, and how many of them: the newest by id. */
    public const CONTACT_ACTIONS = ['register', 'transfer', 'contacts'];
    public const CONTACT_LIMIT = 100;
    private static function contactOperations(Domain $d): \Illuminate\Support\Collection
    { return $d->operations()->whereIn('action', self::CONTACT_ACTIONS)->where('authority_generation', $d->authority_generation)->where('account_fingerprint', $d->account_fingerprint)->orderByDesc('id')->limit(self::CONTACT_LIMIT)->get(); }
    /** The same requests from the page's own, which are the last changed ones: at the limit those can be others than the newest, so they are read again. */
    private static function pageContactOperations(Domain $d, \Illuminate\Support\Collection $entries): \Illuminate\Support\Collection
    { return $entries->whereIn('action', self::CONTACT_ACTIONS)->count() < self::CONTACT_LIMIT ? $entries : self::contactOperations($d); }
    /** Details by role as last stored: the registration request, then confirmed contact changes in order. Throws on unreadable data. Shared by the customer and staff domain pages. */
    public static function contacts(Domain $d, ?\Illuminate\Support\Collection $operations = null): array
    {
        $ops = $operations ?? self::contactOperations($d);
        $ops = $ops->filter(fn($op) => in_array($op->action, self::CONTACT_ACTIONS, true) && $op->authority_generation === $d->authority_generation && $op->account_fingerprint === $d->account_fingerprint)->sortByDesc('id')->take(self::CONTACT_LIMIT);
        $saved = array_intersect_key(self::acquisition($ops, $d)?->payload['contacts'] ?? [], array_flip(ContactDetails::ROLES));
        foreach ($ops->where('action', 'contacts')->where('state', 'succeeded')->sortBy('id') as $change) {
            $role = $change->payload['role'] ?? null;
            foreach ($role === 'all' ? ContactDetails::ROLES : array_intersect([$role], ContactDetails::ROLES) as $target) { $saved[$target] = $change->payload['contact'] ?? null; }
        }
        return array_filter($saved, 'is_array');
    }
    /** The saved details a contacts form opened on. The customer and staff editors refuse a save when it no longer matches. */
    public static function contactsDigest(array $contacts): string
    { return hash('sha256', json_encode($contacts, JSON_THROW_ON_ERROR)); }
    /** Includes the latest intent so another tab cannot replace a save that has not reached the registrar yet. */
    public static function contactsFormDigest(Domain $d, ?\Illuminate\Support\Collection $operations = null): string
    {
        $operations ??= self::contactOperations($d);
        $latest = $operations->filter(fn($op) => $op->action === 'contacts' && isset($op->policy['management'])
            && $op->authority_generation === $d->authority_generation && $op->account_fingerprint === $d->account_fingerprint)->sortByDesc('id')->first();
        return hash('sha256', json_encode([self::contactsDigest(self::contacts($d, $operations)), $latest?->id], JSON_THROW_ON_ERROR));
    }
    /** The editor: one form for the whole domain, prefilled from the owner, the role every registrar reads back. */
    private static function contactForm(Domain $d, array $saved): array
    {
        return ['staged' => Profiles::of($d->registrar_key)?->stateRequired??false, 'limits' => ContactDetails::limits($d->registrar_key), 'saved' => $saved['registrant'] ?? []];
    }
    /** The owner's name and email from contacts(), or null. */
    public static function owner(array $contacts): ?array
    {
        $contact = $contacts['registrant'] ?? null;
        if (!is_array($contact) || !filled($contact['email_address'] ?? null)) { return null; }
        $name = trim(($contact['first_name'] ?? '').' '.($contact['last_name'] ?? ''));
        return ['name' => $name !== '' ? $name : (string) ($contact['organization_name'] ?? ''), 'email' => (string) $contact['email_address']];
    }
    /** Existing cycle visibility is independent of eligibility to request a new invoice. The form replaces a settled invoice's status. */
    private function renewNow(Domain $d, bool $forms, DomainState $state, DomainStateInputs $in): array
    {
        if ($state->cycle !== null) { return $state->cycle; }
        if (!$d->provider_expires_at || !$forms) { return $state->retained ?? []; }
        try {
            $in->choices[$d->id] = ($this->billing ?? app(DomainBilling::class))->renewalChoices($d);
            $options = ['url' => route('domains.domains.renew', $d->id), ...array_intersect_key($in->choices[$d->id], ['terms' => 1, 'order_by' => 1, 'late' => 1])];
            // A renewal that would wait out the registrar's 24-hour limit says so before an invoice is made.
            if ($repeat = RenewalRepeatWait::forDomain($d, $this->clock->now())) { $options['repeat_at'] = $repeat->format(DATE_ATOM); }
            return $options;
        }
        catch (\Throwable) { return $state->retained ?? []; }
    }
    /** Nameservers from the last confirmed registrar readback, in order, or null. Shared by the customer and staff domain pages. */
    public static function storedNameservers(Domain $d): ?array
    {
        $evidence=ObservationProjection::nameservers($d);
        return $evidence?->state==='observed'?$evidence->nameservers:null;
    }
    private static function importedPrivacy(Domain $d): ?bool
    {
        if ($d->provenance!=='adopted') { return null; }
        try { $value=$d->snapshot['holding']['settings']['privacy']??null; }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return null; }
        return is_bool($value)?$value:null;
    }
    public static function offersPrivacy(Domain $d, ?string $registrar=null): bool
    {
        return SiteRules::privacy($registrar??$d->registrar_key)===SiteRules::INCLUDED
            || $d->provenance==='adopted' && (self::importedPrivacy($d)===true || self::storedFlag($d,'privacy','privacy')===true)
            || ($d->observation['sections']['privacy']['facts']['exists']??false);
    }
    /** Privacy includes sync and refusal readbacks. Registration supplies no flags. */
    public static function storedFlag(Domain $d, string $section, string $fact): ?bool
    {
        $read=$d->observation['sections'][$section]??null;
        $value=null;
        if (is_array($read) && ObservationProjection::matches($d,$read)) {
            $facts=$read['facts']??[];
            if ($section!=='privacy' || Accounts::known($d->registrar_key)) {
                $value=$facts[$section==='privacy'?'enabled':$fact]??null;
            }
        }
        $snapshot=$d->observation['facts']??null;
        if ($value===null && is_array($snapshot) && ObservationProjection::matches($d,$snapshot)) { $value=$snapshot[$fact]??null; }
        if ($value===null && $section==='privacy') { $value=self::importedPrivacy($d); }
        return is_bool($value)?$value:null;
    }
    /** This cycle as billing sees it: null while a new request is possible, else its pending invoice or an owner status.
     * $retained: a settled invoice's status when nothing replaces it. Shares DomainStates::cycle with the list and the page. */
    public static function renewalCycle(Domain $d, bool $retained = false, ?\DateTimeImmutable $now = null): ?array
    {
        if (!$d->provider_expires_at) { throw new \DomainException('A renewal cycle needs a confirmed expiry.'); }
        $cycle = DomainStates::cycle($d, DomainStateInputs::one($d), $now ?? app(Clock::class)->now());
        return $cycle['current'] ?? ($retained ? ($cycle['retained'] ?? null) : null);
    }

    /** Lowercase a row label for mid-sentence use, keeping acronyms such as DNS, WHOIS and DNSSEC. */
    private static function lowerKeepingAcronyms(string $label): string
    {
        return (string) preg_replace_callback('/\S+/u', fn ($w) => mb_strlen($w[0]) > 1 && mb_strtoupper($w[0]) === $w[0] ? $w[0] : mb_strtolower($w[0]), $label);
    }
}
