<?php
// Enom 444f31c RegistrationSetup desired inputs; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionRetryProof, OperationClaims, OperationEvent, Operations,
};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{OwnerFormValidation, OwnerNameservers, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DnsReader};
use Paymenter\Extensions\Servers\Domains\Dns\{DnsContext, DnsQuery};
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\PrivacyVisibility;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Local, explicit, immutable acquisition setup. Never sends or changes contacts/funding/outcomes. */
final class OwnerSetup
{
    private static bool $writing = false;
    public function __construct(private readonly Clock $clock, private readonly OwnerPorts $ports, private readonly Rdap $rdap = new Rdap) {}
    public static function guard(Operation $op): void
    {
        $before=$op->getOriginal('policy')['owner_setup']??null; $after=$op->policy['owner_setup']??null;
        $oldPayload=$op->getOriginal('payload')??[];$newPayload=$op->payload??[];
        if (!self::$writing && (($oldPayload['nameservers_origin']??null)!==($newPayload['nameservers_origin']??null) || $before!==$after || $before!==null &&
            array_intersect_key($op->payload??[],array_flip(['nameservers','privacy']))!==array_intersect_key($op->getOriginal('payload')??[],array_flip(['nameservers','privacy'])))) {
            throw new \DomainException('Owner setup is frozen.');
        }
    }
    public function save(User $actor, int $id, array $input): void
    {
        OperationClaims::outside(); $seed=Domain::findOrFail($id);
        $port=$this->ports->forDomain($seed); $caps=$port->capabilities();
        // Asked now, not kept from checkout: the customer may have turned DNSSEC off since. No answer refuses nothing.
        if ($seed->status==='transfer_pending' && ($input['nameservers']??[]) && Offers::transferCustomNameservers($seed->registrar_key)
            && ($signed=$this->rdap->precheck($seed->domain,today:$this->clock->now())['signed_nameservers']??null)!==null) {
            // Signed, but the registry didn't name the nameservers: public DNS does. Without that answer no list can be checked.
            $signed=$signed ?: app(DnsReader::class)->read(new DnsQuery($seed->domain,'NS'),new DnsContext)->values();
            if ($refusal=OwnerNameservers::refusal($seed,$input['nameservers'],$signed)) { throw new OwnerFormValidation(['nameservers'],$refusal); }
        }
        FreshTransaction::run(function() use($actor,$seed,$input,$port,$caps):void {
            $l=HoldingLocks::take($seed); $d=$l['domain'];
            $op=OwnedDomains::acquisition($l['operations'],$d);
            if ((int)$actor->id!==(int)$l['user']->id || !$op || !$port->bindsTo(AccountBindings::binding($l['account']))
                || !in_array($op->state,['waiting','queued','held'],true) || !AcquisitionRetryProof::virgin($op)
                || $op->completed_at!==null || $l['cancel']->contains('service_id',$d->service_id) || !in_array($l['service']->status,['pending','active'],true)
                || ($op->funding_basis==='complimentary' && ($op->returnMarked() || $op->closeAuthority()!==null))
                || $op->state==='held'&&!in_array($op->safe_code,['contact_details_required','transfer_setup_review_required','nameservers_required'],true)) {
                throw new \DomainException('Setup unavailable.');
            }
            RefundProof::requireUnsent($op,$d);
            $invoice=$l['invoices']->firstWhere('id',$op->invoice_id);
            if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}
            else {RefundPayment::requireLine($op,$l);if($invoice->status!=='pending'){RefundPayment::requireCurrent($op,$l);}}
            if ($op->action==='transfer') {
                if ($invoice->status==='paid' && !TransferInputs::deadline($op,$this->clock->now())) { throw new \DomainException('Unverified payment date.'); }
                TransferInputs::requireEditable($op,$this->clock->now());
            }
            $servers=$input['nameservers']??[];
            if (!PrivacyVisibility::SHOWN && ($input['privacy']??false)===true) { throw new OwnerFormValidation(['privacy']); }
            $privacy=PrivacyVisibility::SHOWN?($input['privacy']??false):($op->payload['privacy']??false);
            if (!is_array($servers)||!is_bool($privacy)) { throw new \DomainException('Setup unavailable.'); }
            if ($privacy&&$caps->privacy!==PrivacyMode::Free) { throw new SetupValidation(['privacy']); }
            $effective=$servers ?: NewDomainDns::forOperation($op);
            if (!AcquisitionSetup::ownerDefaults($d,$op,$effective,$l['tld'])) {
                throw new OwnerFormValidation(['nameservers'], ['kind'=>'few']);
            }
            $desired=AcquisitionSetup::validate($d,$op,$effective,$privacy);
            $old=$op->policy['owner_setup']??null;
            if ($old!==null) { if (($old['desired']??null)!==$desired) { throw new \DomainException('Setup already saved.'); } return; }
            $payload=[...($op->payload??[]),...$desired];
            if($servers){$payload['nameservers_origin']=['source'=>'customer'];}
            $oldWriting=self::$writing; self::$writing=true;
            try { Operations::apply($op, OperationEvent::Note, ['payload'=>$payload, 'policy'=>[...($op->policy??[]),
                'owner_setup'=>['actor'=>(int)$actor->id,'at'=>$this->clock->now()->format(DATE_ATOM),'desired'=>$desired]]]); }
            finally { self::$writing=$oldWriting; }
        });
    }
}
