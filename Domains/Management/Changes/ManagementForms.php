<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecordInput, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
/** The one path from a change form to the request queue, for owner and staff alike. */
final readonly class ManagementForms
{
    public const REQUESTED='Sending to the registrar…';
    public const REGISTRAR_BUSY='The registrar is busy. Try again in a few seconds.';
    public const NAMESERVERS_RISK='If the new nameservers aren’t set up, your website and email stop working.';
    private const VERIFY_CONTACT = 'The registrar may email the owner a link. Follow it to avoid suspension.';
    public const CONTACTS_RISK = 'Changing the owner’s name, organization or email can block transfers for 60 days. '.self::VERIFY_CONTACT;
    public static function contactsRisk(Domain $d): string
    {
        return Profiles::of($d->registrar_key)?->optsOutOfContactLock
            ? 'Changing the owner won’t trigger a 60-day transfer lock. '.self::VERIFY_CONTACT
            : self::CONTACTS_RISK;
    }
    public const RECORDS_RISK='Anything that uses these records, like your website or email, can stop working.';
    public const RECORDS_REQUIRED='Current records required.';
    /** The warning before the registrar's own nameservers answer, by how many records it keeps. Null: nobody could count them. */
    public static function ownRisk(?int $records): string
    { return $records===0?'Your website and email won’t work until you add records here.':'Your website or email may stop working if records are missing.'; }
    public function __construct(private DomainManagement $management, private OwnerPorts $ports) {}
    public static function lockRisk(string $domain, ?string $transferOutDate = null): string
    {
        if ($transferOutDate === null) {
            return 'Anyone with the auth code can then move '.$domain.' to another registrar.';
        }

        return 'From '.$transferOutDate.', anyone with the auth code can move this domain.';
    }
    /** Whether this exact form save is already a request. */
    public static function accepted(User $actor, Domain $d, string $action, string $nonce): bool
    { return $d->operations()->where('operation_key','manage:'.$d->id.':'.$nonce)->where('action',$action)->where('authorized_by',$actor->id)->exists(); }
    public function submit(User $actor, Domain $d, string $action, #[\SensitiveParameter] array $p, string $nonce, ?string $contactsDigest = null, ?string $observedDigest = null): Operation
    {
        $records=in_array($action,['dns','srv'],true);
        if (in_array($action,['privacy_enable','privacy_disable'],true) && !\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::offersPrivacy($d)) {
            throw new \DomainException(DomainManagement::UNSUPPORTED);
        }
        if ($action==='forwarding') {
            $row=OwnerRecords::forwarding($d,OwnerRecords::forDomain($d));
            if (empty($row['show']) || !isset($row['state']) || $row['digest']!==($p['digest']??null)) { throw new \DomainException(self::RECORDS_REQUIRED); }
            if (($p['stop']??null)!=='1') { try { DnsRecord::value('URL',$p['target']??null); } catch (\DomainException) { throw new OwnerFormValidation(['target'],refusals:['target'=>DnsRecord::WEB_ADDRESS]); } }
        }
        $payload=match($action) {
            'auth_code_email'=>['recipient_digest'=>$p['recipient_digest']??null, 'contact_email'=>$p['contact_email']??null],
            'forwarding'=>['before'=>$row['state'],'target'=>($p['stop']??null)==='1'?false:($p['target']??null)],
            'nameservers'=>OwnerNameservers::change($d,$p,glue:(int)$actor->id===(int)$d->user_id),
            'lock'=>['locked'=>match($p['locked']??null){'1'=>true,'0'=>false,default=>throw new \DomainException}],
            'contacts','contact_profile'=>['role'=>$p['role']??'all','contact'=>$p['contact']??[]],
            'dns','srv'=>OwnerRecords::replacement($d,$action,$p),
            'ds_add','ds_delete','glue_add','glue_update','glue_delete'=>OwnerRecordInput::payload($action,$p,$d->domain,$d->registrar_key),
            default=>[],
        };
        if ($action==='nameservers') {
            try { $this->ports->forDomain($d)->validate($action,$payload,$d->domain); }
            catch (\Throwable) { throw new OwnerFormValidation(['nameservers']); }
        }
        // Actions that can take a site offline or move the domain need the confirm step's field; plain edits do not.
        $risky=match($action) {
            'nameservers','auth_code_email','auto_renew_off','privacy_disable','ds_delete','glue_delete'=>true,
            'forwarding'=>$payload['target']===false,
            'lock'=>$payload['locked']===false,
            'dns','srv'=>count($payload['records'])<count(OwnerRecords::forDomain($d)[$action]),
            default=>false,
        };
        if ($risky&&($p['confirmed']??null)!=='1') { throw new OwnerConfirmRequired; }
        return $this->queue($actor, $d, $action, $payload, $nonce, $records ? [ObservationRecords::identity($d), $p['preimage_digest']] : null, $contactsDigest, $observedDigest);
    }
    /** The caller has already confirmed the preview, including any deletion. */
    public function submitChecked(User $actor, Domain $d, string $reference, CheckedDnsChange $checked): Operation
    { return $this->queue($actor, $d, $checked->action(), $checked->input(), $reference, checked: $checked); }

    private function queue(User $actor, Domain $d, string $action, #[\SensitiveParameter] array $payload, string $nonce,
        ?array $recordIdentity = null, ?string $contactsDigest = null, ?string $observedDigest = null, ?CheckedDnsChange $checked = null): Operation
    {
        $engine=Runtime::management($d,$this->management); $driver=$this->ports->forDomain($d);
        $op=$engine->request($actor,(int)$d->id,$action,$payload,$nonce,$driver,recordIdentity:$recordIdentity, contactsDigest:$contactsDigest, observedDigest:$observedDigest, checked:$checked);
        if ($checked && !$op->wasRecentlyCreated) { return $op; }
        if (in_array($action,['lock','privacy_enable','privacy_disable','nameservers','contacts','contact_profile','dns','srv','forwarding','auth_code_email'],true)) { ManagementStart::afterResponse($op,$engine,$driver); }
        return $op;
    }
}
