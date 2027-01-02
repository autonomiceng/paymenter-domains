<?php
// Enom 444f31c DomainController/DomainManager owner projection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationEvent, Operations};
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{Capabilities,Support};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Holding\History\DomainHistory, Presentation\CustomerValues, Presentation\OwnedDomain, Presentation\Reader, Presentation\StaffTime, Presentation\StatusPill};
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\RegistrarProfile, Dispatch\Accounts, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionRetirement;
use Paymenter\Extensions\Servers\Domains\Renewal\{BillingCalendar, Execution\RenewalRepeatWait};
use Paymenter\Extensions\Servers\Domains\Storefront\AfterExpiry;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    DomainManagement, ManagementForms, ManagementNameservers, ManagementProgress, OwnerPorts,
};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{AuthCodeRecipient, ContactDetails, SavedContacts};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    AcquisitionSetup, ContactRecovery, NewDomainDns, RegistrationDns,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, OwnerAutoRenew, RenewalStop};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalAutoPay, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\{TransferInputs, TransferNameservers};
final readonly class OwnedDomains
{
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
    /** Why a History change failed, in owner words. A test call cap stops the change before it is sent. */
    public const ASK_US=' Contact support to make this change.';
    /** A failed change the customer can't redo asks them to contact us, not to try again. */
    public static function askUs(?array $row, bool $canEdit): ?array
    {
        if ($row===null || $canEdit) { return $row; }
        return ['text'=>preg_replace('/(?:'.preg_quote(ManagementProgress::TRY_AGAIN,'/').'|'.preg_quote(ManagementProgress::CHECK_FIRST,'/').')$/D',self::ASK_US,$row['text'])]+$row;
    }
    /** The customer's History, each invoice as [name, link]. */
    public static function history(Domain $d, ?DomainStateInputs $in = null): array
    { return array_map(static fn(array $entry)=>[...$entry,'invoice'=>CustomerValues::invoiceLink($entry['invoice'])],DomainHistory::entries($d,$in??DomainStateInputs::one($d),Reader::Customer)); }
    public static function authCodeRecipient(Domain $d): string
    {
        $recipient = AuthCodeRecipient::for($d);
        return $recipient->address ?? 'the '.$recipient->whose.' email address';
    }
    /** Where the code goes, in the same words on the customer's row and the staff's. */
    public static function authCodeRoute(string $recipient): string { return 'By email to '.$recipient; }
    /** The day transfers out open, while a completed registration or transfer in is inside the registry's 60 days. The lock dialog says it, and the lock row does while the lock is off and no dialog opens. */
    private static function transferOutWindow(?Operation $op, \DateTimeImmutable $now): ?string
    {
        if (!$op || $op->state!=='succeeded' || !in_array($op->action,['register','transfer'],true) || !$op->completed_at) { return null; }
        $at=$op->completed_at; $from=(new \DateTimeImmutable($at instanceof \DateTimeInterface ? $at->format(DATE_ATOM) : (string) $at))->setTimezone(new \DateTimeZone('UTC'))->modify('+60 days');
        return $from<=$now ? null : StaffTime::day($from);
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
                ['show'=>route('domains.domains.show',$d->id)], ['required'=>false,'contacts'=>false], [], [],
                $in->account($d)?->environment==='test', setupPending:true, statusReasonKey:'adoption_pending', statusReason:$pill['reason'], demo:DemoData::is($d));
        }
        // Status, order and renewal come from the projection the Domains list also reads.
        $entries=$in->requests($d);$state=DomainStates::project($d,$in,$this->clock->now());
        $op=$state->acquisition; $readable=ObservationRecords::readable($d); $service=$d->service;
        $renewalState=$state->stops;$policy=$renewalState['policy'];$order=$state->order;$pill=StatusPill::of(...$state->status);
        $actions=['show'=>route('domains.domains.show',$d->id),'setupSave'=>route('domains.domains.setup-save',$d->id),'contactsSave'=>route('domains.domains.contacts-save',$d->id),'codeSave'=>route('domains.domains.code-save',$d->id)]; $management=[]; $caps=null;
        try { $caps=$this->ports->forDomain($d)->capabilities(); } catch (\Throwable) {}
        $profile=Profiles::of($d->registrar_key);
        $setup=$this->orderSetup($d,$op,$caps,$profile,$service);
        if ($setup['required']||$setup['contacts']) { $actions['setup']=route('domains.domains.setup',$d->id); }
        ['transfer'=>$transfer,'setup'=>$setup,'actions'=>$actions]=$this->pendingTransfer($d,$op,$in,$setup,$actions);
        $bill=$in->invoice($op?->invoice_id,$d);
        if ($state->status[0]==='needs_review' && in_array($order['state']??null,['cancelled','failed'],true)) { $order['reviewInvoice']=CustomerValues::invoiceLink($bill); }
        if ($caps) { $setup['maxNameservers']=$profile?->maxNameservers??Profiles::MAX_NAMESERVERS; }
        try { $contactOperations=$forms?SavedContacts::pageContactOperations($d,$entries):collect(); $contacts=SavedContacts::contacts($d,$contactOperations); } catch (\Throwable) { $contacts=null; }
        $progressBySetting=$forms?ManagementProgress::forCustomer($d):[];
        // Every setting shows or checks the last registrar read, so without one the page offers none.
        if ($forms && $readable) {
            $management=self::offeredSettings($d,$caps,$profile,$policy,$renewalState,$contacts);
            $inUse=RegistrationDns::registrarDns($d);
            if ($caps) { $management=$this->settingValues($management,$d,$setup,$profile,$inUse,$contacts,$contactOperations??null,$op); }
            $management=self::savedRecords($management,$d,$profile,$inUse,$progressBySetting);
        }
        $renewal=$state->renewal; $price=null;
        try { if($service?->currency_code==='USD'){$price=MoneyDisplay::charge($in->price($d,$service,$this->clock->now()));} } catch(\Throwable){}
        $management=self::settingLinks($d,$management);
        $unavailable=$forms && $d->status==='active' && $service?->status==='active'; $refused=null;
        if ($management && $forms) { ['management'=>$management,'unavailable'=>$unavailable,'refused'=>$refused]=$this->allowedChanges($d,$management,$progressBySetting,$caps); }
        $missing=$forms?SavedContacts::missing($d):null;
        if (isset($management['auth_code_email'])) {
            $recipient = AuthCodeRecipient::for($d, $contacts);
            $email = &$management['auth_code_email'];
            $progress = $progressBySetting['auth_code_email'] ?? [];
            if ($recipient->savedDiffers() && isset($management['contacts'])) {
                $management['contacts']['differentEmail'] = 'The registrar has a different email for the '.AuthCodeRecipient::contact($d).'.';
            }
            if ($recipient->address !== null) {
                $email['recipient'] = self::authCodeRoute($recipient->address);
                $email['route'] = self::authCodeSender($d).' emails it to '.$recipient->address.'.';
                $email['digest'] = AuthCodeRecipient::digest($recipient->address);
            } elseif ($recipient->canConfirm()) {
                $email['recipient'] = self::authCodeRoute('the '.$recipient->whose.' address');
                $email['confirmEmail'] = true;
                $email['route'] = self::authCodeSender($d).' sends the code only to the '.$recipient->whose.' email. Enter that address to confirm it’s yours.';
            } else {
                $email['recipient'] = 'Add the '.$recipient->whose.' email first.';
                $email['missingEmail'] = true;
                $email['actions'] = [];
            }
            if (($progress['entered'] ?? false) && (($progress['pending'] ?? false) || isset($progress['accepted']) && !($progress['settled'] ?? false))) {
                $email['recipient'] = self::authCodeRoute('the address you entered');
            }
            unset($email);
        }
        // DNS and SRV records share one setting and one row, so both follow its newest change. A blocked row shows its value and nothing else; History tells how its last change ended.
        foreach ($management as $key=>&$section) { $row=$progressBySetting[ManagementProgress::setting($key)]??null; $section['progress']=($row['settled']??false)||isset($section['waiting'])?null:self::askUs($row,(bool)$section['actions']); } unset($section);
        // Only the exact retained issued renewal invoice supplies a due date.
        $renewalDue=isset($state->cycle['invoice'])?$state->due:null;
        $adopted = $d->provenance === 'adopted'; $renewalInvoice = [];
        $renewNow = $this->renewNow($d, $forms, $state, $in);
        if ($adopted) {
            if (isset($renewNow['invoice'])) { $renewalInvoice = ['state' => 'pending', 'due' => $renewalDue]; }
            elseif (isset($renewNow['status'])) { $renewalInvoice = ['state' => $renewNow['status'], ...array_intersect_key($renewNow, ['goes' => true,'check'=>true,'note'=>true])]; }
            elseif ($state->imported) { $renewalInvoice = ['state' => 'review']; }
        }
        $test=$in->account($d)?->environment==='test';
        // Auto Pay is one account setting on the native Payment methods page.
        if ($service) { $actions['autoPay']=route('account.payment-methods'); }
        if ($readable&&OwnerAutoRenew::canKeep($renewalState,$in->timing(),$this->clock->now())) { $actions['keep']=route('domains.domains.keep',$d->id); }
        // Nothing but a restore helps in redemption: every row keeps its value and loses its change and its transfer date.
        if ($redemption=$state->status[0]==='redemption') { foreach ($management as &$section) { $section['actions']=[];unset($section['waiting'],$section['resumes'],$section['transferOutDate']); } unset($section,$actions['keep']); }
        try { $dnsCorrection=RegistrationDns::pending($op,$d); } catch (\Throwable) { $dnsCorrection=false; }
        if($d->price_mode==='complimentary'){$price=ComplimentaryAccounts::LABEL;}
        $last=$renewal!==''&&BillingCalendar::expiryWarning($state->daysLeft)?BillingCalendar::lastDay($d,$this->clock->now()->getTimezone()):null;
        $invoiceLink=$state->invoiceLink;
        if (isset($invoiceLink['last_payment'])) {
            $limit=StripeGateway::customerTime($in->invoice($invoiceLink['id'],$d),$invoiceLink['last_payment']);
            if (isset($invoiceLink['early_close_at'])) {
                $invoiceLink['closes']=$limit->setTimestamp($invoiceLink['early_close_at'])->format('M j, Y, g:i A T');
                $invoiceLink['renews_later']=DomainStates::renewsLater($state->stops);
            }
            $last=$limit->format('Y-m-d');
            $invoiceLink['pay_by']=$limit->format('M j, Y, g:i A T');
            $invoiceLink['near']=DomainStates::near($invoiceLink['last_payment'],$this->clock->now());
        }
        if ($forms&&($order['state']??null)==='unpaid') {
            $invoiceLink=['id'=>$bill->id,'name'=>CustomerValues::invoiceLink($bill)[0],'url'=>$order['invoice'],'status'=>$order['processing']?'processing':'pending','action'=>$order['processing']?'open':'pay'];
            $renewalDue=$bill->due_at?->format('Y-m-d');
            if (!$order['processing']) { $invoiceLink['left']=$order['left'];$invoiceLink['shared']=AcquisitionRetirement::shared($bill); }
            if (!in_array($bill->id,$in->paying(),true)) { $actions['cancel']=route('domains.domains.cancel-order',$d->id); }
        } elseif ($forms&&($invoiceLink['action']??null)==='pay') {
            $open=$in->invoice($invoiceLink['id'],$d);
            $invoiceLink['left']=$in->left($open);
            if (RenewalAutoPay::ready($service)) { $invoiceLink['collection']=rescue(fn()=>DomainStates::collection($open,$service)); }
            if ($state->cycle['declined']??false) { $invoiceLink['failure']=DomainStates::failure($open); }
        }
        ['covers'=>$covers,'paused'=>$paused]=$forms?DomainStates::autoPay($d,$state,$this->clock):['covers'=>null,'paused'=>false];
        if ($covers===true&&!isset($invoiceLink['collection'])) { $invoiceLink['undated']=StripeGateway::dates(); }
        if ($covers===false) { $invoiceLink['auto_pay_paused']=$paused; }
        $rejected=$op?->state==='rejected'&&in_array($d->status,['registration_rejected','transfer_rejected'],true)?$op->action:null;
        $page=new OwnedDomain($d->domain,$pill['label'],$pill['tone'],$d->provider_expires_at?->format('Y-m-d'),$renewal,$price,
            $actions,$setup,$transfer,$management,$test,$unavailable,$renewalDue, changesRefused:$unavailable?$refused:null, history:$forms?self::history($d,$in):[], renewalInvoice:$renewalInvoice, renewalPastDue:StaffTime::pastDue($renewalDue,$this->clock->now()),
            renewalPaused:$state->paused(), renewalMissing:$state->invoiceMissing($this->clock->now()), autoPayCovers:$covers, autoPayMethod:$policy!==null&&RenewalAutoPay::ready($service)?$service->billingAgreement->name:null, order:$order, autoPay:$policy!==null&&RenewalAutoPay::ready($service), autoPayAccount:$policy!==null&&$service!==null&&RenewalAutoPay::account($service->user), renewNow:$policy===null?[]:$renewNow,
            renewalOff:$renewal==='Off'?RenewalStop::offReason($renewalState):null,
            autoRenew:$forms&&$readable&&OwnerAutoRenew::available($renewalState)?['url'=>route('domains.domains.auto-renew',$d->id),'enabled'=>!RenewalStop::ownerOff($renewalState),'invoice'=>($state->invoiceLink['open']??false)?rescue(fn()=>RenewalCycles::offEffect($in->cycle($d),$in->ledger($d,collect([$in->cycle($d)]))),null,false):null]:[],
            verification:$forms && in_array($state->status[0],['verify_email','suspended'],true)?SavedContacts::customerVerification($d,$contacts):[],
            dnsCorrection:$dnsCorrection, statusReason:$pill['reason'], rejectedAcquisition:$rejected, statusReasonKey:DomainStates::reasonKey($state->status[0],$order,$rejected), demo:DemoData::is($d), syncPaused:DemoData::syncPaused($d), owner:SavedContacts::owner($contacts??[]),
            departureSuspected:$readable&&DepartureChecks::suspected($d), restoreFee:$forms&&$readable?AfterExpiry::fee($d):null, redemption:$redemption, invoiceLink:$invoiceLink, registrar:$renewal===''?null:Accounts::displayName($d->registrar_key), renewBy:BillingCalendar::passed($last,$this->clock->now())?null:$last, complimentary:$d->price_mode==='complimentary', dnsNotice:$readable?DepartureChecks::dnsNote($d):null, daysLeft:$state->daysLeft, missingContacts:$missing);
        return \Paymenter\Extensions\Servers\Domains\Presentation\DsState::owner($page,$d,$forms&&$caps!==null);
    }
    /** What the owner must still set up before the order goes to the registrar: contacts, nameservers or the transfer's hosts. */
    private function orderSetup(Domain $d, ?Operation $op, ?Capabilities $caps, ?RegistrarProfile $profile, ?\App\Models\Service $service): array
    {
        $setup=['contacts'=>false,'required'=>false,'defaults'=>$profile?->implicitNameservers??false,'defaultNameservers'=>NewDomainDns::label([])];
        if ($caps && $op && ($op->state!=='held'||in_array($op->safe_code,['contact_details_required','transfer_setup_review_required','nameservers_required'],true))
            && in_array($op->state,OperationEvent::UNSENT,true) && AcquisitionRetryProof::virgin($op)
            && $op->completed_at===null
            && in_array($service?->status,['pending','active'],true) && !$service->cancellation
            && in_array($d->status,Domain::PENDING,true)) {
            try { $defaults=NewDomainDns::forOperation($op);$setup['defaultNameservers']=NewDomainDns::label($op->payload??[]); } catch (\Throwable) { $defaults=[]; }
            $setup['defaults']=AcquisitionSetup::ownerDefaults($d,$op,$defaults);
            $names=TransferNameservers::setup($op,$this->clock->now());$setup['reason']=$names===null?null:TransferNameservers::reason($op);
            $setup['checking']=$names==='checking';$setup['asksHost']=TransferNameservers::inside($op);
            $setup['required']=$op->action==='transfer' ? $names!==null : !isset($op->policy['owner_setup']);
        }
        if ($caps && $op?->state==='held' && $op->safe_code==='contact_details_required' && ContactRecovery::provenUnsent($op)
            && in_array($service?->status,['pending','active'],true) && !$service->cancellation
            && in_array($d->status,Domain::PENDING,true)) { $setup['contacts']=true; }
        return $setup;
    }
    /** Where a pending transfer stands, and what it closes: once its code can no longer change, setup closes too. */
    private function pendingTransfer(Domain $d, ?Operation $op, DomainStateInputs $in, array $setup, array $actions): array
    {
        $transfer=['open'=>false,'received'=>false,'paid'=>false,'deadline'=>null,'held'=>false,'unchecked'=>false,'phase'=>'held'];
        if ($op?->action==='transfer' && $d->status==='transfer_pending') {
            $transfer['notice']=\Paymenter\Extensions\Servers\Domains\Presentation\TransferNotice::for($op,$this->clock->now()->getTimestamp());
            $transfer['received']=TransferInputs::validCode($op->payload['epp']??null);
            $transfer['paid']=$in->invoice($op->invoice_id,$d)?->status==='paid';
            $deadline=TransferInputs::deadline($op,$this->clock->now());
            $transfer['deadline']=$deadline?TransferInputs::lastDay($deadline,$this->clock->now()):null;
            $transfer['open']=in_array($op->state,OperationEvent::UNSENT,true)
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
        return ['transfer'=>$transfer,'setup'=>$setup,'actions'=>$actions];
    }
    /** The settings this domain's page offers, each with its label: what the registrar supports and its renewal allows. */
    private static function offeredSettings(Domain $d, ?Capabilities $caps, ?RegistrarProfile $profile, ?array $policy, array $renewalState, ?array $contacts): array
    {
        $management=[];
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
        return $management;
    }
    /** Each offered setting's current value and form details: nameservers, contacts, auth code route, lock and privacy. */
    private function settingValues(array $management, Domain $d, array $setup, ?RegistrarProfile $profile, ?bool $inUse, ?array $contacts, ?\Illuminate\Support\Collection $contactOperations, ?Operation $op): array
    {
        if (isset($management['nameservers'])) { $management['nameservers']['max']=$setup['maxNameservers']; $management['nameservers']['letterEnding']=$profile?->letterEnding??false; $management['nameservers']['glueByHost']=$profile?->glueByHost??false; $choice=ManagementNameservers::choice($d,$this->ports);$management['nameservers']['defaultServers']=$choice['servers'];$management['nameservers']['defaultError']=$choice['error'];
            $management['nameservers']['defaults']=$management['nameservers']['defaultServers']!==[];
            $management['nameservers']['registrar']=ManagementNameservers::registrar($d);$management['nameservers']['own']=$profile?->nameservers??[];
            // Only a confirmed readback supplies current nameservers; otherwise the form starts empty.
            $management['nameservers']['current']=$now=self::storedNameservers($d);$site=$choice['servers'];
            // The set that answers now: the registrar's own, the site's, or the customer's.
            $management['nameservers']['inUse']=match(true){$inUse===true=>'registrar',!$now=>null,!array_diff($now,$site)&&!array_diff($site,$now)=>'site',default=>'custom'}; }
        if (isset($management['contacts'])) { $management['contacts']+=self::contactForm($d,$contacts)+['digest'=>SavedContacts::contactsFormDigest($d,$contactOperations)]; }
        if (isset($management['lock']) && ($opens = self::transferOutWindow($op, $this->clock->now()))) { $management['lock']['transferOutDate'] = $opens; }
        // Lock and privacy as last read from the registrar, null until read.
        foreach (['lock'=>'locked','privacy'=>'privacy'] as $cap=>$fact) { if (isset($management[$cap])) { $management[$cap]['state']=self::storedFlag($d,$cap,$fact); } }
        return $management;
    }
    /** The saved records on the DNS, SRV, DNSSEC and glue rows, and forwarding, as last read from the registrar. */
    private static function savedRecords(array $management, Domain $d, ?RegistrarProfile $profile, ?bool $inUse, array $progressBySetting): array
    {
        // The registrar keeps a list whatever the nameservers. While others answer it is only saved.
        $forwards=isset($management['dns']);
        if ($inUse===null) { unset($management['dns'],$management['srv']); }
        elseif (isset($management['dns'])) { $management['dns']['saved']=!$inUse; }
        try {
            $sections=array_intersect(array_keys($management),['dns','srv','ds','glue'])?ObservationProjection::sections($d):[];
            $records=$sections?OwnerRecords::forDomain($d,$sections):[];
        } catch (\Illuminate\Contracts\Encryption\DecryptException) { $sections=$records=[]; }
        $recordCheckHeld=$management&&ObservationRecords::stopped($d)&&!DepartureChecks::suspected($d);
        foreach ($management as &$section) { $section['recordCheckHeld']=$recordCheckHeld; } unset($section);
        foreach (['dns','srv','ds','glue'] as $kind) {
            if (isset($management[$kind])) { $management[$kind]['records']=$records[$kind]??null; $management[$kind]['asOf']=$kind==='glue'?GlueRecords::asOf($d,$sections):($sections[$kind]['at']??null); if ($kind==='glue') { $management[$kind]['ipv4Only']=$profile?->ipv4GlueOnly??false; } }
            if (isset($management[$kind],$records[$kind.'_digest'])) { $management[$kind]['digest']=$records[$kind.'_digest']; }
        }
        // The types the page offers, and the rows we can only show.
        if (isset($management['dns'])) { $management['dns']+=['fixed'=>$records['dns_fixed']??[],'types'=>$profile?->dnsTypes??array_keys(DnsRecord::TYPES)]; }
        $forward=OwnerRecords::forwarding($d,$records,$progressBySetting['forwarding']??[]);
        if ($forward && $forwards) {
            if (isset($management['dns'])) { $management['dns']['blocked']=$forward['blocked']; }
            if (isset($management['nameservers'])) { $management['nameservers']['risk']=$forward['risk']; }
            if ($forward['show']) { $management['forwarding']=['label'=>'Forwarding','redirecting'=>$progressBySetting['forwarding']['redirecting']??false]+$forward; }
        }
        if (isset($management['ds'])) { $management['ds']['types']=$profile?->dsTypes??RegistrarProfile::COMMON_DS; }
        return $management;
    }
    /** Each setting's page, and the form for each change it offers. */
    private static function settingLinks(Domain $d, array $management): array
    {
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
        return $management;
    }
    /** The changes the registrar will take now; a setting it supports waits while another change runs. */
    private function allowedChanges(Domain $d, array $management, array $progressBySetting, ?Capabilities $caps): array
    {
        $refused=null;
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
        if (array_column($management,'waiting')) {
            foreach ($management as $key=>$section) {
                if (ManagementProgress::setting($key)!==$busy) { continue; }
                $management[$key]['resumes']=$busy!=='auth_code_email' ? 'Other changes can resume when the '.$busyLabel.' change finishes.'
                    : (isset($management['privacy']['waiting'])
                        ? 'You can change contacts, the transfer lock and WHOIS privacy when this request ends.'
                        : 'You can change contacts and the transfer lock when this request ends.');
                break;
            }
        }
        $unavailable=!array_filter($management,fn($section)=>$section['actions']) && !array_filter($progressBySetting,fn($row)=>$row['pending']);
        return ['management'=>$management,'unavailable'=>$unavailable,'refused'=>$refused];
    }
    /** The editor: one form for the whole domain, prefilled from the owner, the role every registrar reads back. saved is what we hold; form is what the customer's opens with. */
    private static function contactForm(Domain $d, array $saved): array
    {
        return ['risk' => ManagementForms::contactsRisk($d), 'staged' => Profiles::of($d->registrar_key)?->stateRequired??false, 'limits' => ContactDetails::limits($d->registrar_key), 'saved' => $saved['registrant'] ?? [], 'form' => SavedContacts::customerForm($d, $saved)];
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
            || self::importedPrivacy($d)===true || self::storedFlag($d,'privacy','privacy')===true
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
