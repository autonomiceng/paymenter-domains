<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
/** Frozen management deltas in the existing ledger. The final delta carries the owner request. */
final class ManagementSequence
{
    public static function plan(?array $management): ?array { return $management['sequence'] ?? null; }
    public static function index(?array $management): ?int { return $management['sequence_index'] ?? null; }
    public static function parentKey(?array $management): ?string { return $management['sequence_parent'] ?? null; }
    public static function intent(?array $management): ?array { return $management['intent'] ?? null; }
    public static function replayInput(?array $management): ?array
    { return self::intent($management) ?? $management['input'] ?? null; }
    public static function prerequisite(?array $management): ?array { return $management['prerequisite'] ?? null; }
    public static function linked(array $management): bool
    { return (bool) array_intersect_key($management, array_flip(['sequence','sequence_parent','prerequisite'])); }

    public static function withPrerequisite(array $management, array $step): array
    { $management['prerequisite'] = $step; return $management; }
    private static function child(array $management, array $input, string $parent): array
    { return [...$management, 'input'=>$input, 'sequence_parent'=>$parent]; }
    public static function step(array $management, array $input, int $index, string $parent, ?array $plan): array
    {
        return [...$management, 'input'=>$input, 'sequence_index'=>$index,
            ...($plan === null ? ['sequence_parent'=>$parent] : ['sequence'=>$plan, 'intent'=>$management['input']])];
    }

    public static function key(string $parent): string { return $parent.':prerequisite'; }
    /** Called under the holding lock, in the same transaction as the owner's request. */
    public static function create(array $data, ?array $step, ?array $plan = null): Operation
    {
        if ($plan!==null) { return self::createPlan($data,$plan); }
        if ($step && !Operation::where('operation_key',$step['key'])->exists()) {
            if ($step['key']!==self::key($data['operation_key']) || $step['action']===$data['action']) {
                throw new \DomainException('Invalid management prerequisite.');
            }
            $management=$data['policy']['management'];
            Operations::issue([...$data, 'operation_key'=>$step['key'], 'action'=>$step['action'], 'payload'=>$step['input'],
                'policy'=>['management'=>self::child($management, $step['input'], $data['operation_key'])]]);
            $data['policy']['management']=self::withPrerequisite($management, $step);
        }
        return Operations::issue($data);
    }
    public static function started(Operation $op, $operations): bool
    {
        if (self::plan($op->policy['management'] ?? null)!==null) {
            foreach (self::members($op,$operations) as $child) {
                if ($child->managementAttempt()?->recorded() && !ManagementEvidence::idle($child)
                    && !($child->state==='succeeded' && ManagementEvidence::resolved($child,$op->domain))) { return true; }
            } return false;
        }
        $key=self::prerequisite($op->policy['management'] ?? null)['key']??null;
        return is_string($key) && $operations->firstWhere('operation_key',$key)?->managementAttempt()?->recorded() && !self::unsent($op,$operations,null);
    }
    /** The rest was never sent and never will be, so a fresh save may replace it. After sealing only the retained unconsumed-grant proof
     * says so; an exhausted unsealed step was never sent, and a queued one can't run once the settings it was planned under changed. */
    public static function unsent(Operation $parent, $operations, ?string $configuration): bool
    {
        if (($plan=self::plan($parent->policy['management'] ?? null))!==null) {
            $next=self::members($parent,$operations)->first(fn($child)=>$child->state!=='succeeded');
            return $next && ManagementEvidence::idle($next)
                && ($next->safe_code==='management_definitely_unsent' && $next->managementAttempt()?->unsent===true
                    || $next->state==='held' && !$next->managementAttempt()?->sealed() || ManagementEvidence::exhausted($next)
                    || $next->state==='queued' && $plan['configuration']!==$configuration);
        }
        $step=$operations->firstWhere('operation_key',self::prerequisite($parent->policy['management'] ?? null)['key']??null);
        return $step && ManagementEvidence::idle($step) && ($step->safe_code==='management_definitely_unsent' && $step->managementAttempt()?->unsent===true || ManagementEvidence::exhausted($step));
    }
    /** Close an untouched or proven-unsent prerequisite under the holding lock, retaining its seal. */
    public static function retirePrerequisite(Operation $parent, $operations, int $actor, \DateTimeImmutable $at): void
    {
        if (self::plan($parent->policy['management'] ?? null)!==null) {
            if (self::started($parent,$operations)) { throw new \DomainException('Management sequence already started.'); }
            foreach (self::members($parent,$operations) as $child) {
                self::pairPlan($parent,$child);
                if ($child->id===$parent->id || $child->state==='succeeded') { continue; }
                ManagementAuthority::retire($child, ['actor_id'=>$actor, 'at'=>$at->format(DATE_ATOM)], $at);
            } return;
        }
        $key=self::prerequisite($parent->policy['management'] ?? null)['key']??null;
        if (!is_string($key)) { return; }
        $step=$operations->firstWhere('operation_key',$key);
        if (!$step || self::started($parent,$operations)) { throw new \DomainException('Management sequence already started.'); }
        self::pair($parent,$step);
        ManagementAuthority::retire($step, ['actor_id'=>$actor, 'at'=>$at->format(DATE_ATOM)], $at);
    }
    /** The registrar refused a step, or staff ended one nobody can confirm, so the owner's request ends with it and can be saved again. Confirmed steps stay and the rest is never sent. */
    public static function end(Operation $step, $operations, \DateTimeImmutable $at): void
    {
        $key=self::parentKey($step->policy['management'] ?? null);$parent=$key===null?$step:$operations->firstWhere('operation_key',$key);
        if (!$parent) { return; }
        $planned=self::plan($parent->policy['management'] ?? null)!==null;
        foreach ($planned?self::members($parent,$operations):[$parent] as $op) {
            if ($op->id===$step->id || !in_array($op->state,['queued','held'],true) || !ManagementEvidence::idle($op)) { continue; }
            $planned?self::pairPlan($parent,$op):self::pair($parent,$step);
            Operations::apply($op, OperationEvent::Close, ['safe_code'=>$planned||ManagementEvidence::staffFailed($step)?'management_definitely_unsent':'management_provider_refused','completed_at'=>$at]);
        }
    }
    /** The step that says how a request stands: the first one not confirmed. A refusal is that step's own, never the request's unsent last step's. */
    public static function deciding(Operation $request, $operations): Operation
    {
        return self::steps($request,$operations)->first(fn($step)=>$step->state!=='succeeded')??$request;
    }
    /** A request's own steps in order. History holds the last 100 requests, so the first steps of its oldest one can be missing there. */
    public static function steps(Operation $request, $operations)
    {
        $keys=array_column(self::plan($request->policy['management'] ?? null)['steps'] ?? [],'key');
        if (array_diff($keys,$operations->pluck('operation_key')->all())) { $operations=self::retained($request,$request->domain); }
        return $operations->whereIn('operation_key',$keys)->sortBy(fn($step)=>array_search($step->operation_key,$keys,true))->values();
    }
    /** Enter the predecessor through the same engine. Unknown sealed work is only read, never sent again. */
    public static function prepare(int $id, DomainManagement $engine, ManagementProtocol $driver, RequestOrigin $origin, \DateTimeImmutable $now, int $seconds): bool
    {
        $parent=Operation::findOrFail($id);
        if (self::plan($parent->policy['management'] ?? null)!==null && self::parentKey($parent->policy['management'] ?? null)===null) {
            if (!in_array($parent->state,['queued','held'],true) || $parent->managementAttempt()?->terminal!==null) { return true; }
            try {
                foreach (self::members($parent,self::retained($parent,$parent->domain)) as $child) {
                    self::pairPlan($parent,$child);
                    if ($child->id===$parent->id) { return true; }
                    if ($child->state==='succeeded' && ManagementEvidence::resolved($child,$parent->domain)) { continue; }
                    if (DomainManagement::canReconcile($child,$now)) { $engine->reconcile((int)$child->id,$driver); }
                    else { $engine->run((int)$child->id,$driver,$origin,$seconds); }
                    return false;
                }
            } catch (\Throwable) {} return false;
        }
        $key=self::prerequisite($parent->policy['management'] ?? null)['key']??null;
        if (!is_string($key) || !in_array($parent->state,['queued','held'],true)) { return true; }
        try {
            $step=Operation::where('operation_key',$key)->sole();self::pair($parent,$step);
            if ($parent->managementAttempt()?->terminal!==null) { return false; }
            if ($step->state!=='succeeded') {
                $step=DomainManagement::canReconcile($step,$now)
                    ? $engine->reconcile((int)$step->id,$driver) : $engine->run((int)$step->id,$driver,$origin,$seconds);
                return false;
            }
            return $step->state==='succeeded' && ManagementEvidence::resolved($step,$parent->domain);
        } catch (\Exception) { return false; }
    }
    /** Every claim and consume rechecks the frozen link; retired/replaced parents cannot create contacts. */
    public static function requireCurrent(array $locked, Operation $op): void
    {
        if (self::index($op->policy['management'] ?? null)!==null) {
            self::currentPlan($locked,$op); return;
        }
        $parentKey=self::parentKey($op->policy['management'] ?? null);
        $stepKey=self::prerequisite($op->policy['management'] ?? null)['key']??null;
        if (!is_string($parentKey) && !is_string($stepKey)) { return; }
        $parent=$parentKey ? $locked['operations']->firstWhere('operation_key',$parentKey) : $op;
        $step=$parentKey ? $op : $locked['operations']->firstWhere('operation_key',$stepKey);
        if (!$parent || !$step) { throw new \DomainException('Management prerequisite missing.'); }
        self::pair($parent,$step);
        if ($parent->managementAttempt()?->terminal!==null || ($parent->state!=='queued'&&Operations::worker($parent)===null)
            || (!$parentKey && ($step->state!=='succeeded' || !ManagementEvidence::resolved($step,$locked['domain'])))) {
            throw new \DomainException('Management prerequisite unavailable.');
        }
    }
    /** Stable local configuration, unlike the holding stamp which includes changing operation evidence. */
    public static function configuration(array $l): string
    {
        return hash('sha256',json_encode([$l['domain']->user_id,$l['domain']->authority_generation,
            $l['server']->getRawOriginal(),$l['account']->authorityStampAttributes(),
            $l['settings']->map(fn($s)=>$s->getRawOriginal())->all()],JSON_THROW_ON_ERROR));
    }
    public static function currentConfiguration(\Paymenter\Extensions\Servers\Domains\Models\Domain $d): string
    {
        $server = \App\Models\Server::findOrFail($d->server_id);
        return self::configuration(['domain'=>$d,'server'=>$server,
            'account'=>\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole(),
            'settings'=>$server->settings()->orderBy('id')->get()]);
    }
    private static function createPlan(array $data,array $plan): Operation
    {
        $steps=$plan['steps']??null;
        if (!is_array($steps) || !array_is_list($steps) || count($steps)<1 || count($steps)>50
            || !is_array($plan['preimage']??null) || !is_string($plan['configuration']??null)
            || $data['funding_basis']!=='non_billable_management') { throw new \DomainException('Invalid management sequence.'); }
        $kept=$plan['confirmed']??[];
        if (!is_array($kept) || !array_is_list($kept) || count($kept)>50 || array_filter($kept,fn($entry)=>!is_array($entry) || array_keys($entry)!==['row'] || !is_array($entry['row']))) {
            throw new \DomainException('Invalid management sequence.');
        }
        $last=count($steps)-1;$key=$data['operation_key'];$management=$data['policy']['management'];
        foreach ($steps as $i=>&$step) {
            if (!is_array($step) || array_keys($step)!==['action','input'] || !is_array($step['input'])
                || DomainManagement::capability($step['action'])!==DomainManagement::capability($data['action'])) { throw new \DomainException('Invalid management delta.'); }
            $step=['key'=>$i===$last?$key:$key.':step:'.$i,...$step];
        } unset($step);
        $sequence=['preimage'=>$plan['preimage'],'configuration'=>$plan['configuration'],'steps'=>$steps,...($kept?['confirmed'=>$kept]:[])];$root=null;
        foreach ($steps as $i=>$step) {
            $root=Operations::issue([...$data,'operation_key'=>$step['key'],'action'=>$step['action'],'payload'=>$step['input'],
                'policy'=>['management'=>self::step($management, $step['input'], $i, $key, $i===$last ? $sequence : null)]]);
        } return $root;
    }
    public static function retained(Operation $parent,\Paymenter\Extensions\Servers\Domains\Models\Domain $d)
    {
        $rows = $d->operations()->whereIn('operation_key',array_column(self::plan($parent->policy['management'] ?? null)['steps'],'key'))->limit(50)->get();
        Operation::loadManagementAttempts($rows);
        return $rows;
    }
    public static function members(Operation $parent,$operations)
    {
        $steps=self::plan($parent->policy['management'] ?? null)['steps'];$rows=collect();
        foreach ($steps as $step) {
            $child=$operations->firstWhere('operation_key',$step['key']);
            if (!$child) { throw new \DomainException('Management sequence missing.'); }
            $rows->push($child);
        } return $rows;
    }
    private static function pairPlan(Operation $parent,Operation $child): void
    {
        $p=$parent->policy['management'];$s=$child->policy['management'];$i=self::index($s);$plan=self::plan($p);
        foreach (['domain_id','service_id','server_id','registrar_key','account_fingerprint','authority_generation','authorized_by','funding_basis'] as $field) {
            if ($parent->$field!==$child->$field) { throw new \DomainException('Management sequence authority changed.'); }
        }
        $step=$plan['steps'][$i]??null;$last=count($plan['steps'])-1;
        if (!is_int($i) || !$step || $parent->operation_key!==$plan['steps'][$last]['key']
            || $parent->funding_basis!=='non_billable_management' || $parent->invoice_id!==null || $child->invoice_id!==null
            || (self::plan($s)!==null && self::plan($s)!==$plan) || (self::intent($s)!==null && self::intent($s)!==self::intent($p))
            || ($s['correction']??null)!==($p['correction']??null)
            || $step!==['key'=>$child->operation_key,'action'=>$child->action,'input'=>$s['input']??null]
            || ($i===$last ? $child->id!==$parent->id : self::parentKey($s)!==$parent->operation_key)) {
            throw new \DomainException('Management sequence input changed.');
        }
    }
    private static function currentPlan(array $l,Operation $op): void
    {
        $parentKey=self::parentKey($op->policy['management'] ?? null)??$op->operation_key;
        $parent=$l['operations']->firstWhere('operation_key',$parentKey);
        if (!$parent) { throw new \DomainException('Management sequence missing.'); }
        self::pairPlan($parent,$op);
        if ($parent->managementAttempt()?->terminal!==null || ($parent->state!=='queued'&&Operations::worker($parent)===null)
            || self::plan($parent->policy['management'] ?? null)['configuration']!==self::configuration($l)) { throw new \DomainException('Management sequence configuration changed.'); }
        foreach (self::members($parent,$l['operations']) as $child) {
            self::pairPlan($parent,$child);
            if ($child->id===$op->id) { return; }
            if ($child->state!=='succeeded' || !ManagementEvidence::resolved($child,$l['domain'])) { throw new \DomainException('Previous management delta unconfirmed.'); }
        }
    }
    /**
     * The verified leading changes of the latest five identical sequences that are unsent or were replaced. Each comes
     * with the inventory read before and after it, so the new plan keeps the rows they added. Each sequence also carries
     * the rows it kept from the ones it replaced, so older history survives any number of replacements. An unreadable
     * one is skipped.
     */
    public static function confirmed(array $l,string $action,array $intent,string $configuration): array
    {
        $parents=$l['operations']->filter(fn($peer)=>$peer->action===$action && self::plan($peer->policy['management'] ?? null)!==null
            && self::parentKey($peer->policy['management'] ?? null)===null && self::intent($peer->policy['management'] ?? null)===$intent
            && $peer->authority_generation===$l['domain']->authority_generation && $peer->account_fingerprint===$l['domain']->account_fingerprint
            && ($peer->state==='rejected' && $peer->safe_code==='management_retired'
                || in_array($peer->state,['queued','held'],true) && $peer->managementAttempt()?->terminal===null
                    && self::unsent($peer,$l['operations'],$configuration) && !self::started($peer,$l['operations'])))->sortByDesc('id')->take(5);
        $steps=[];
        foreach ($parents as $parent) {
            $plan = self::plan($parent->policy['management'] ?? null);
            $before=$plan['preimage'];$found=$plan['confirmed']??[];
            try {
                foreach (self::members($parent,$l['operations']) as $child) {
                    self::pairPlan($parent,$child);$after=ManagementReadRecovery::latest($child)['facts']['sequence_preimage']??null;
                    if ($child->state!=='succeeded' || !ManagementEvidence::resolved($child,$l['domain']) || !is_array($after)) { break; }
                    $found[]=['input'=>$child->policy['management']['input'],'before'=>$before,'after'=>$after];$before=$after;
                }
            } catch (\DomainException) { continue; }
            array_push($steps,...$found);
        } return $steps;
    }
    /** Context reconstructed solely from frozen policy and verified predecessor evidence. */
    public static function context(Operation $op,array $l): ?array
    {
        $p=$op->policy['management'];$i=self::index($p);
        if (!is_int($i)) { return null; }
        $parent = ($key = self::parentKey($p)) !== null ? $l['operations']->firstWhere('operation_key', $key) : $op;
        $sequence = self::plan($parent?->policy['management'] ?? null);
        if (!$sequence) { throw new \DomainException('Management sequence missing.'); }
        self::pairPlan($parent, $op);
        $preimage=$sequence['preimage'];
        if ($i>0) {
            $previous=$l['operations']->firstWhere('operation_key',$sequence['steps'][$i-1]['key']);
            if (!$previous || $previous->state!=='succeeded' || !ManagementEvidence::resolved($previous,$l['domain'])) { throw new \DomainException('Previous management delta unconfirmed.'); }
            $preimage=ManagementReadRecovery::latest($previous)['facts']['sequence_preimage']??null;
            if (!is_array($preimage)) { throw new \DomainException('Management preimage missing.'); }
        }
        return ['preimage'=>$preimage,'ack'=>$op->managementAttempt()?->ack??[]];
    }
    private static function pair(Operation $parent, Operation $step): void
    {
        $p=$parent->policy['management']??[];$s=$step->policy['management']??[];
        foreach (['domain_id','service_id','server_id','registrar_key','account_fingerprint','authority_generation','authorized_by'] as $field) {
            if ($parent->$field!==$step->$field) { throw new \DomainException('Management sequence authority changed.'); }
        }
        $prerequisite = self::prerequisite($p);
        if (($prerequisite['key']??null)!==$step->operation_key || ($prerequisite['action']??null)!==$step->action || self::parentKey($s)!==$parent->operation_key
            || $step->operation_key!==self::key($parent->operation_key) || $parent->funding_basis!=='non_billable_management'
            || $step->funding_basis!==$parent->funding_basis || $parent->invoice_id!==null || $step->invoice_id!==null
            || ($p['correction']??null)!==($s['correction']??null)
            || ($prerequisite['input']??null)!==($s['input']??null)) {
            throw new \DomainException('Management sequence input changed.');
        }
    }
}
