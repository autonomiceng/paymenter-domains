<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\AuthCodeRecipient;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState, RequestStatus};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{ManagementEvidenceKind, OperationEvent, OperationSchema};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** Stored state only. Shared by both controls and the owner status endpoint. */
final class ManagementProgress
{
    public const UNREADABLE='This change cannot be read. Contact support.';
    /** A plain change that went through. On a staff row Completed says it alone. */
    public const SAVED='Saved.';
    /** Staff only: their row links the request. A customer reads what the change is doing (moving()). */
    public const SLOW='Taking longer than usual.';
    public const ACTIONS=['lock','nameservers','contacts','contact_profile','dns','srv','forwarding','auth_code_email',
        'privacy_enable','privacy_disable','ds_add','ds_delete','glue_add','glue_update','glue_delete'];
    /** The tail of a failed change's words. OwnedDomains swaps it when the customer can't make the change. */
    public const TRY_AGAIN=' Try again. If it keeps happening, contact support.';
    /** The tail after a change staff closed without the registrar's answer. */
    public const CHECK_FIRST=' Check your settings before trying again. If you’re unsure, contact support.';
    /** A finished change is news for this long. After that the row's value says it. */
    public const SETTLED_SECONDS = 600;
    /** The refusal while it is too soon for another auth code email, and the words before its time. */
    public const EMAIL_COOLING='Transfer code cooldown active.';
    /** When another auth code email can be asked for: 10 minutes after the last one was sent, or asked for while none was. */
    public static function emailAgain(Operation $op): \DateTimeImmutable
    { return ($op->managementAttempt()?->sealedAt()??$op->created_at->toDateTimeImmutable())->modify('+10 minutes'); }
    public static function setting(string $action): string
    { return match($action) { 'contact_profile'=>'contacts','srv'=>'dns',
        'privacy_enable','privacy_disable'=>'privacy','ds_add','ds_delete'=>'ds',
        'glue_add','glue_update','glue_delete'=>'glue',default=>$action }; }
    /** The customer's next step after the registrar accepts the email. Staff rows leave it out. */
    public const ENTER_CODE=' Enter it at your new registrar.';
    /** A change's status key on its domain. Customer History and the staff Activity rail read this one word:
     * a result counts only once the registrar's readback confirms it. Null when the request is not a change. */
    public static function statusKey(Operation $op, Domain $d, bool $ordersOff = false): ?string
    {
        $p=$op->policy['management']??null;
        if ($p===null || isset($p['correction'])) { return null; }
        $resolved=ManagementEvidence::resolved($op,$d);
        return match (true) {
            in_array($op->state,['succeeded','rejected'],true) && !$resolved => 'under_review',
            default => RequestStatus::key(RequestStatus::readsAs($op->state,$op->safe_code,$ordersOff)),
        };
    }
    public static function pending(Operation $op, Domain $d): bool
    { return $op->managementAttempt()?->terminal===null && (!ManagementEvidence::resolved($op,$d)
        || in_array($op->state,[...OperationEvent::CLAIMABLE, ...OperationEvent::UNCONFIRMED],true) || ManagementEvidence::recoverable($op)); }
    public static function for(Domain $d): array
    { return AccountPageReads::get(__METHOD__,$d->id.'|'.$d->authority_generation.'|'.$d->account_fingerprint,static fn()=>self::read($d)); }
    /** The same rows as a customer reads them: what happened, never our request number or step counts. */
    public static function forCustomer(Domain $d): array
    { return array_map(static fn(array $row)=>array_diff_key([...$row,'text'=>self::said($row['words']??$row['text'],$row['sent']??false)],['words'=>true]),self::for($d)); }
    private static function moving(bool $sent): string { return $sent?'Checking':ManagementForms::REQUESTED; }
    private static function said(string $text, bool $sent): string { return $text===self::SLOW?self::moving($sent):$text; }
    private static function read(Domain $d): array
    {
        $rows=[];$priorities=[];
        $scope=$d->operations()->whereIn('action',self::ACTIONS)
            ->where('authority_generation',$d->authority_generation)->where('account_fingerprint',$d->account_fingerprint);
        $latest=(clone $scope)->selectRaw('MAX(id)')->groupBy('action');
        $retained=(clone $scope)->where(fn($q)=>$q->whereNull('safe_code')->orWhere('safe_code','!=','management_retired'))->selectRaw('MAX(id)')->groupBy('action');
        $step = DB::table(OperationSchema::STEPS)->select('id')->whereColumn('operation_id', 'domains_operations.id')
            ->where('step_type', 'management');
        $deferrals = DB::table(OperationSchema::EVIDENCE)->selectRaw('COUNT(*)')->whereColumn('operation_id', 'domains_operations.id')
            ->where('kind', ManagementEvidenceKind::Deferral->value);
        // An exhausted unsent hold is resolved debt, so it never hides an older recoverable hold for the same setting.
        $pending = (clone $scope)->where(fn ($q) => $q->whereIn('state', [...OperationEvent::CLAIMABLE, ...OperationEvent::UNCONFIRMED])
            ->orWhere(fn ($held) => $held->where('state', 'held')->where('safe_code', 'management_unconfirmed')->whereExists($step)
                ->where($deferrals, '<', ManagementEvidence::DEFERRAL_LIMIT)))
            ->selectRaw('MAX(id)')->groupBy('action');
        // At most three rows per action; pending selection is independent of finished history.
        $candidates=(clone $scope)->where(fn($q)=>$q->whereIn('id',$latest)->orWhereIn('id',$retained)->orWhereIn('id',$pending))->orderByDesc('id')->limit(3*count(self::ACTIONS))->get();
        $related = self::sequenceOperations($d, $candidates);
        Operation::loadManagementAttempts([...$candidates, ...$related]);
        $configuration = null;
        foreach($candidates as $op){
            $key=self::setting($op->action);
            try {
                if(!ChangeRequest::is($op) || ManagementSequence::parentKey($op->policy['management'] ?? null)!==null){continue;}
                $row=self::sequence($op, $d, self::row($op, $d), $related, $configuration);
                $priority=$row['pending']?2:($op->safe_code==='management_retired'?0:1);
            } catch (\DomainException) {
                $row=['id'=>(int)$op->id,'pending'=>true,'slow'=>false,'tone'=>'warning','text'=>self::UNREADABLE];$priority=2;
            } catch (DecryptException) {
                $row=['id'=>(int)$op->id,'pending'=>false,'slow'=>false,'unreadable'=>true,'text'=>self::UNREADABLE];
                $priority=2;
            }
            if(!isset($priorities[$key]) || $priority>$priorities[$key]){$rows[$key]=$row;$priorities[$key]=$priority;}
        }
        return $rows;
    }
    private static function row(Operation $op, Domain $d): array
    {
        $deferrals=$op->managementAttempt()?->deferrals??[];
        $since=$deferrals?new \DateTimeImmutable(end($deferrals)):$op->created_at;
        $pending=self::pending($op,$d);$slow=$pending && $since->getTimestamp()<=now()->getTimestamp()-120;
        $sent=$op->managementAttempt()?->sealed()??false;
        $refused=!$pending && $op->action==='nameservers' && $op->safe_code==='management_provider_refused';
        // A read can't confirm an email the registrar's send reply never confirmed, so the customer gets a step, not a wait.
        $entered = $op->action === 'auth_code_email' && ($op->policy['management']['input']['entered'] ?? false);
        $unconfirmedEmail=$pending&&ManagementEvidence::emailUnproven($op);
        $privacy=self::setting($op->action)==='privacy';
        $text=match(true){
            $pending && $op->action==='forwarding'=>$sent?'Checking':'Saving…',
            $pending && $privacy=>$sent?'Checking':($op->action==='privacy_enable'?'Turning on…':'Turning off…'),
            $slow&&$unconfirmedEmail=>"We couldn't confirm ".OwnedDomains::authCodeSender($d).' sent the auth code email'.". If it hasn't arrived, contact support.",
            $slow=>self::SLOW,
            $pending && $sent && $op->action==='auth_code_email'=>'Checking whether '.OwnedDomains::authCodeSender($d).' accepted the request.',
            $pending && $sent=>'Checking',
            $pending && $op->action==='lock'=>($op->policy['management']['input']['locked']??false)?'Turning on…':'Turning off…',
            $pending=>ManagementForms::REQUESTED,
            $op->state==='succeeded' && $op->action==='auth_code_email'=>OwnedDomains::authCodeSender($d).' is emailing the code.'.self::ENTER_CODE,
            $op->safe_code===AuthCodeRecipient::DIFFERENT=>$entered ? AuthCodeRecipient::wrong($d) : AuthCodeRecipient::changed($d),
            $op->safe_code===AuthCodeRecipient::UNREAD=>AuthCodeRecipient::CHECK,
            $op->safe_code===AuthCodeRecipient::UNCHECKED=>AuthCodeRecipient::RETRY,
            $op->state==='succeeded' && $op->action==='contact_profile'=>'Details approved. Use the approved details to finish.',
            $op->state==='succeeded' && $op->action==='nameservers' && self::nameserversChanged($op,$d)=>'Nameservers changed after this request. Check them and change them if needed.',
            $op->state==='succeeded'=>self::SAVED,
            $op->safe_code==='management_retired'=>'Replaced by your latest choice.',
            $refused=>self::nameserversRefused($op),
            ManagementEvidence::staffFailed($op)=>$op->action==='auth_code_email'?RequestStatus::EMAIL_NOT_CONFIRMED:RequestStatus::NOT_CONFIRMED.self::CHECK_FIRST,
            $op->safe_code==='nameservers_ds'=>RequestStatus::UNSENT.(($wait=DsState::nameserversWait($d))===null?self::TRY_AGAIN:' '.DsState::waitText($wait)),
            $op->safe_code==='glue_host_exists'=>'This record already exists. Edit it to use '.$op->policy['management']['input']['ip'].'.',
            default=>(ManagementEvidence::outcome($op)===RequestStatus::UNSENT?RequestStatus::UNSENT:($op->action==='auth_code_email'?'The auth code email request failed.':'The '.(['forwarding'=>'forwarding','lock'=>'transfer lock','nameservers'=>'nameservers','contacts'=>'contacts','dns'=>'DNS records','srv'=>'SRV records','privacy'=>'WHOIS privacy','ds'=>'DNSSEC','glue'=>'glue records'][$op->action==='srv'?'srv':self::setting($op->action)]??'change').' change failed.')).self::TRY_AGAIN,
        };
        // A refused nameserver change stays until a later registrar read shows the nameservers in use. History keeps it.
        $settled=$refused?self::readSince($op,$d):$op->state==='succeeded'&&$op->action!=='contact_profile'&&$op->updated_at->getTimestamp()<=now()->getTimestamp()-self::SETTLED_SECONDS;
        $changed = $op->safe_code === AuthCodeRecipient::DIFFERENT;
        if ($changed) {
            $changed = !AuthCodeRecipient::checkedSince($d, $op->completed_at ?? $op->updated_at);
            $settled = !$changed && self::emailAgain($op) <= now();
        }
        $replaced=$op->safe_code==='management_retired';
        // What staff read in place of $text, which speaks to the customer.
        $outcome=$pending||$replaced||$op->state==='succeeded'?null:ManagementEvidence::outcome($op)??RequestStatus::UNCONFIRMED;
        $row=['id'=>(int)$op->id,'pending'=>$pending,'slow'=>$slow,'text'=>$text,'plain'=>self::said($text,$sent),'sent'=>$pending&&$sent,'settled'=>$settled,'outcome'=>$outcome,'replaced'=>$replaced,
            ...($op->action==='auth_code_email'&&in_array($op->safe_code,[AuthCodeRecipient::DIFFERENT,AuthCodeRecipient::UNREAD,AuthCodeRecipient::UNCHECKED],true)?['emailStopped'=>true]:[]),
            ...($changed && !$entered ? ['emailChanged'=>true] : []),
            ...($entered ? ['entered'=>true] : []),
            ...($op->action==='auth_code_email'&&($op->safe_code===AuthCodeRecipient::DIFFERENT || $op->state==='succeeded')&&($again=self::emailAgain($op))>now()?['again'=>$again]:[]),
            ...($op->action==='auth_code_email'&&$op->state==='succeeded'?['accepted'=>true]:[]),
            ...($refused?['tone'=>'err','support'=>true]:[]),...($op->safe_code==='glue_host_exists'?['host'=>$op->policy['management']['input']['host']]:[]),...($slow&&$unconfirmedEmail?['tone'=>'warning']:[])];
        if ($pending && !$slow && !$sent && $op->state==='queued' && Operations::unclaimed($op) && !ManagementSequence::linked($op->policy['management'])) { $row['queued']=1; }
        if ($op->action==='forwarding' && $op->state==='succeeded') {
            $row['stopped']=($op->policy['management']['input']['target']??null)===false;
            // Resolvers may keep the old answer this long after a stop.
            $row['redirecting']=$row['stopped'] && $op->updated_at->getTimestamp()>now()->getTimestamp()-48*3600;
        }
        if ($privacy || $op->action==='forwarding') {
            $row['unknown']=$op->state==='uncertain'||$op->safe_code==='management_unconfirmed'||ManagementEvidence::staffFailed($op)&&!($privacy?self::privacyReadSince($op,$d):self::recordsReadSince($op,$d));
            $row['refused']=$op->safe_code==='management_provider_refused' && !$pending;
        }
        return $row;
    }

    /** Load the visible requests' children and prerequisites together. */
    private static function sequenceOperations(Domain $domain, Collection $candidates): Collection
    {
        $keys = [];
        foreach ($candidates as $candidate) {
            try { $plan = $candidate->policy['management'] ?? []; }
            catch (DecryptException) { continue; } // The row projection reports its unreadable policy.
            if (ManagementSequence::parentKey($plan)!==null) { continue; }
            $steps = ManagementSequence::plan($plan)['steps'] ?? [];
            if (is_array($steps) && count($steps) <= 50) {
                array_push($keys, ...array_filter(array_column($steps, 'key'), 'is_string'));
            }
            if (is_string($key = ManagementSequence::prerequisite($plan)['key'] ?? null)) { $keys[] = $key; }
        }
        return $keys ? $domain->operations()->whereIn('operation_key', array_unique($keys))->get()->keyBy('operation_key') : collect();
    }

    /** Retained sequence facts only: an unsent parent must not hide its prerequisite's outcome. */
    private static function sequence(Operation $op, Domain $d, array $row, Collection $related, ?string &$configuration): array
    {
        $plan = ManagementSequence::plan($op->policy['management'] ?? null);
        if ($plan!==null && $op->managementAttempt()?->terminal===null) {
            $done=0;$members=ManagementSequence::members($op, $related);$blocked=null;
            foreach ($members as $child) {
                if ($child->state==='succeeded' && ManagementEvidence::resolved($child,$d)) { $done++; }
                elseif ($blocked===null) { $blocked=$child; }
            }
            // The DNS records page shows one record, so its words leave the steps out. Null: nobody knows the result, and only a person can find out.
            if ($row['pending']) {
                $row['sent']=$done>0||$members->contains(fn($child)=>$child->managementAttempt()?->sealed()??false);
                $row['plain']=$row['slow']?self::said($row['text'],$row['sent']):self::moving($row['sent']);
            }
            // Staff read the request number and counts in front. The customer reads the words alone (forCustomer).
            $total=$members->count();$request='Request #'.$op->id.': ';
            if ($done===$total) { return [...$row,'text'=>$request.($total===1?'1 change verified.':'all '.$total.' changes verified.'),'words'=>$row['text']]; }
            $prefix=$request.$done.' of '.$total.($total===1?' change':' changes').' verified. ';
            $say=static fn(string $words): array=>['text'=>$prefix.$words,'words'=>$words];
            if (in_array(($step=ManagementSequence::deciding($op,$members))->safe_code,['management_provider_refused',ManagementEvidence::STAFF_FAILED],true)) {
                $row=[...self::row($step,$d),'id'=>(int)$op->id]; return [...$row,...$say($row['text'])];
            }
            // A later settings change cannot finish this request, but a fresh save still replaces it when the rest was never sent. One that already ended has nothing left to finish.
            $stale = $plan['configuration'] !== ($configuration ??= ManagementSequence::currentConfiguration($d));
            if ((int)$d->service->user_id!==(int)$d->user_id || $stale && $op->state!=='rejected' && !ManagementSequence::unsent($op,$members,$configuration)) {
                return [...$row,...$say('The account or ownership changed. Contact support to finish the remaining changes.'),'plain'=>null,'tone'=>'warning'];
            }
            $working = $blocked && Operations::worker($blocked) !== null;
            if (!$stale && $blocked?->state==='queued' && !$working && $row['slow']) {
                return [...$row,...$say('Contact support to finish the remaining changes.'),'tone'=>'warning'];
            }
            if ($blocked && ($stale || $blocked->state==='uncertain' || $blocked->state==='held' || $blocked->state==='rejected'
                || $working && $row['slow'])) {
                $unsent=ManagementEvidence::idle($blocked);
                $retry = !$stale && ManagementEvidence::recoverable($blocked);
                $next = $retry ? RequestStatus::AUTOMATIC_RETRY : 'Save again to retry.';
                return [...$row,'pending'=>!$unsent || $retry,...$say($unsent?'The remaining changes were not sent. '.$next:'The result is not confirmed. Contact support before making more changes.'),...($unsent?[]:['plain'=>null]),'tone'=>'warning'];
            }
            if (!$row['sent'] && $blocked?->state==='queued' && !$working) { $row['queued']=$total; }
            return [...$row,...$say('Saving the remaining changes.')];
        }
        $key=ManagementSequence::prerequisite($op->policy['management'] ?? null)['key']??null;
        if ($op->action!=='contacts' || !is_string($key) || $op->managementAttempt()?->terminal!==null) { return $row; }
        $step = $related->get($key);
        if (!$step || $step->action !== 'contact_profile' || $step->authority_generation !== $d->authority_generation
            || $step->account_fingerprint !== $d->account_fingerprint
            || ManagementSequence::parentKey($step->policy['management'] ?? null) !== $op->operation_key) { return $row; }
        $verified=$step->state==='succeeded' && ManagementEvidence::resolved($step,$d);
        if ($verified && $op->state==='succeeded' && ManagementEvidence::resolved($op,$d)) {
            return [...$row,'text'=>'Contact details verified.'];
        }
        // Once association was sent, or ended after its confirmed profile, its own status is the sequence status.
        if (!ManagementEvidence::idle($op) || $verified && $op->state==='rejected') { return $row; }
        if ($verified) { return [...$row,'text'=>'Contact details saved. Applying them to the domain.']; }
        $row=[...self::row($step,$d),'id'=>(int)$op->id];
        if ($row['pending'] && !$row['slow'] && !$row['sent'] && $step->state==='queued' && Operations::unclaimed($step)) { $row['queued']=1; }
        if ($step->state==='uncertain' && $step->managementAttempt()?->sealed()
            && !isset($step->managementAttempt()?->ack['profile_id'])) {
            $row['text']="We couldn't confirm the new contact details. Nothing else was changed. Contact support and we'll sort it out.";
            $row['tone']='warning';
        }
        return $row;
    }
    /** The customer's words for a refused nameserver change: what was refused and what to check. Staff keep RequestStatus::NAMESERVERS_REFUSED. */
    private static function nameserversRefused(Operation $op): string
    {
        $servers=ChangeRequest::nameservers($op);
        $list=is_array($servers)?implode(', ',array_filter($servers,'is_string')):'';
        // The registrar refuses the change as a whole, so the words never say each server was refused.
        return $list!==''?'Not changed: the registrar did not take the change to '.$list.'. Check that each one is a working nameserver, then try again.'
            :'Not changed: the registrar did not take this change. Check that each nameserver is working, then try again.';
    }
    private static function readSince(Operation $op, Domain $d): bool
    {
        try { $current=ObservationProjection::nameservers($d); } catch (\Exception) { return false; }
        return $current!==null && $current->state==='observed' && $current->at!==null && new \DateTimeImmutable($current->at)>$op->updated_at;
    }
    private static function privacyReadSince(Operation $op, Domain $d): bool
    {
        $read=$d->observation['sections']['privacy']??null;
        return is_array($read) && ObservationProjection::matches($d,$read) && is_bool($read['facts']['enabled']??null)
            && new \DateTimeImmutable($read['at'])>$op->completed_at;
    }
    private static function recordsReadSince(Operation $op, Domain $d): bool
    {
        $read=ObservationRecords::current($d);$dns=$read['families']['dns']??[];
        return ($dns['state']??null)==='complete' && new \DateTimeImmutable($dns['at']??$read['at'])>$op->completed_at;
    }
    private static function nameserversChanged(Operation $op, Domain $d): bool
    {
        $current=ObservationProjection::nameservers($d);
        $saved=ObservationProjection::managementNameservers($d,ManagementReadRecovery::latest($op));
        if(!$current || $current->state!=='observed' || !$saved || new \DateTimeImmutable($current->at)<=new \DateTimeImmutable($saved->at)){return false;}
        $before=$saved->nameservers;$after=$current->nameservers;sort($before);sort($after);
        return $before!==$after;
    }
}
