<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Services\{DepartureChecks,ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
/** No inferred completeness or edit grants. Last-good evidence remains historical after a failed read. */
final class RecordFamilies
{
    public static function owner(OwnedDomain $page,array $facts): OwnedDomain
    {
        $management=$page->management;
        foreach($facts['rows'] as $family){$key=$family['kind'];
            $section=$management[$key]??['label'=>$family['label'],'actions'=>[],'url'=>null,'family_only'=>true];
            $section['family']=$family;
            // Missing inventory must not revoke controls already granted by the native management projection.
            // A legacy snapshot never read the settings families, so it cannot revoke their controls either.
            if(!$facts['current_read']||($facts['settings'][$key]['expectation']??null)==='unknown'){$management[$key]=$section;continue;}
            if($family['state']!=='complete'){
                $allowed=$key!=='glue'?[]:($family['state']==='partial'&&RegistrarRegistry::namedGlue($facts['registrar_key']??'')
                    ? ['glue_add'=>true,'glue_update'=>true,'glue_delete'=>true]:['glue_add'=>true]);
                $section['actions']=array_intersect_key($section['actions'],$allowed);
                $section['family_only']=$section['actions']===[];
            }
            if($key==='dns'){$section['inventory']=$facts['families']['dns']['records']??[];$section['caa']=$facts['caa'];$section['caa_at']=$facts['caa_at'];
                $section['fixed']=[...array_values(array_filter($section['fixed']??[],fn($r)=>($r['type']??null)!=='CAA')),...array_map(fn($r)=>['name'=>$r['name'],'type'=>'CAA','address'=>$r['value'],'ttl'=>$r['ttl']],$facts['caa'])];}
            $management[$key]=$section;
        }
        // storedFlag() already requires current identity proof, including a confirmed management readback.
        return new OwnedDomain(...[...get_object_vars($page),'management'=>$management]);
    }
    public static function dnsInventory(array $section): array
    {
        $records = array_values(array_filter($section['inventory'] ?? [], fn ($record) => ($record['type'] ?? null) !== 'CAA'));
        foreach ($section['caa'] ?? [] as $caa) {
            $records[] = ['name' => $caa['name'], 'type' => 'CAA', 'address' => $caa['value'], 'ttl' => $caa['ttl']];
        }
        return $records;
    }

    public static function read(Domain $d,\DateTimeImmutable $now): array
    {
        $readable=true;
        try{$status=ObservationProjection::recordStatus($d,$now);$hold=$d->observation['record_hold']['reason']??null;
            $currentRead=$status['at']!==null&&($d->observation['record_failure']['identity']??null)!==ObservationRecords::identity($d);}
        catch(\Illuminate\Contracts\Encryption\DecryptException){$readable=false;$empty=clone $d;$empty->observation=[];$status=ObservationProjection::recordStatus($empty,$now);$hold=null;$currentRead=false;}
        // A definite absence is the departure check's finding, said on its own rows. The records keep their last read, so DNS stays usable.
        $absence=$readable&&DepartureChecks::suspected($d)&&($d->observation['record_failure']['code']??null)==='domain_not_in_account';
        if($absence){
            $kept=clone $d;$p=$kept->observation;unset($p['record_failure']);$kept->observation=$p;$last=ObservationProjection::recordStatus($kept,$now);
            $status=[...$status,'families'=>$last['families'],'settings'=>$last['settings'],'stale'=>$last['stale']];$currentRead=$last['at']!==null;
        }
        $cancelled=false;
        if($readable&&in_array($d->status,['cancelled','registration_rejected','transfer_rejected'],true)&&empty($d->observation['records'])&&$status['at']===null&&$d->provider_domain_id===null&&$d->provider_expires_at===null){
            $ops=$d->operations;
            // An unpaid order that never went out, or a paid one whose every request provably closed unsent (OperationTerminalProof).
            $never=$ops->count()===1&&\Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof::terminal($ops->first(),$d)
                ||$ops->isNotEmpty()&&$ops->every(fn($op)=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof::safe($op,$d));
            $cancelled=$never?($ops->contains('action','transfer')?'transfer':'registration'):false;
        }
        // A registration or transfer that has not finished has nothing at the registrar to read yet. Staff read that once, not a Missing per family.
        // Registration failures belong to the acquisition request; active domains keep their read recovery lines.
        $notYet=$readable&&!$cancelled&&in_array($d->status,['registration_pending','transfer_pending'],true)&&empty($d->observation['records'])
            &&$status['at']===null&&$status['last_complete_at']===null&&($d->status==='registration_pending'||!$status['read_code']&&!$status['read_stopped'])?($d->status==='transfer_pending'?'transfer':'registration'):null;
        // Reuse the editor's identity-checked, sequence-ordered readback projection.
        if($currentRead){$dns=ObservationProjection::sections($d)['dns']??null;
            if(isset($dns['facts']['records'],$dns['at'])&&$dns['at']>=($status['families']['dns']['at']??'')){
                $status['families']['dns']=[...$status['families']['dns'],'records'=>$dns['facts']['records'],'state'=>'complete','at'=>$dns['at']];
            }
        }
        // Only queued, on-time read work can promise the first read; without it each family is Missing.
        $initial=$readable&&!$cancelled&&$d->status==='active'&&$status['last_complete_at']===null&&!$hold&&!$status['read_code']&&!$status['read_stopped']&&!$status['records_paused']
            &&$status['next_read']!==null&&!$status['read_overdue'];
        // A failed, stopped or overdue read is a problem staff fix (Missing, red). A read that has not happened yet is neutral (Not read).
        // While suspected, the read retry state belongs to the departure check; only a record family hold is a records failure.
        $failed=(bool)((!$absence&&(($status['read_code']??null)||($status['read_stopped']??false)||($status['read_overdue']??false)))||($status['failed_family']??null));
        $stopped=$status['read_stopped']||$status['resume'];
        // Outside nameservers: one line on the DNS records row says where DNS, SRV and DS records live.
        $outside=!$stopped&&$status['families']['dns']['expectation']==='unsupported';
        $rows=[];$caa=[];$caaAt=null;
        foreach(['settings'=>['nameservers'=>'Nameservers','contacts'=>'Contacts','flags'=>'Domain settings'],'families'=>['dns'=>'DNS records','srv'=>'SRV records','ds'=>'DS records','glue'=>'Glue records']] as $group=>$labels){
            foreach($labels as $kind=>$label){$f=$status[$group][$kind];$state=$f['expectation']==='unsupported'?'unsupported':$f['state'];
                $count=count($f['records']??($f['facts']['nameservers']??$f['facts']['contacts']??$f['facts']??[]));
                if($kind==='flags'){$count=count(array_filter($f['facts']??[],static fn($value)=>$value!==null));}
                $unit=match($kind){'nameservers'=>'nameservers','contacts'=>'contacts','flags'=>'settings',default=>'records'};if($count===1){$unit=rtrim($unit,'s');}
                $roles=$kind==='contacts'?array_values(array_intersect(['registrant','admin','tech','billing'],array_keys($f['facts']['contacts']??$f['facts']??[]))):[];
                $returned=$roles?implode(', ',array_map('ucfirst',$roles)).' returned; some contacts did not. ':$count.' '.$unit.' returned; some did not. ';
                $checked=$count.' '.$unit.' checked.';
                // A stopped read won't refresh anything; the page notice names Resume sync.
                $next=($status['read_stopped']??false)?'':($kind==='contacts'?'Refresh contacts before editing.':($kind==='nameservers'?'Refresh nameservers before editing.':'Sync this domain before editing.'));
                $limit=match(true){$kind==='dns'&&$outside=>'Get DNS, SRV and DS records from your DNS host.',$kind==='srv'&&!$outside=>'We can’t verify SRV priority.',default=>''};
                $rows[]=['read_stopped'=>$stopped,...array_intersect_key($status,array_flip(['next_read','read_checking','read_cause','records_paused'])),'initial_read_pending'=>$initial,'read_failed'=>$failed,'count'=>$count,'kind'=>$kind,'label'=>$label,'state'=>$state,'value'=>ucfirst($state),'at'=>$f['at'],'last_good_at'=>$f['last_good_at'],
                    'customer'=>match($state){'complete'=>$checked,'partial'=>$count.' '.$unit.' read. We’re checking the rest. Editing will return when the check finishes.','unsupported'=>$stopped?'These records cannot be read here.':($kind==='srv'&&$limit?$limit.' Ask support for changes.':$limit),default=>'We’re checking these records.'},
                    'staff'=>match($state){'complete'=>$checked,'partial'=>$returned.$next.' Valid siblings are retained; whole-list editing stays blocked.','unsupported'=>$stopped?'No supported read contract. This is not an empty record list.':$limit,default=>'No current complete read. Sync this domain.'}];
                $index=array_key_last($rows);
                if($cancelled){$rows[$index]['value']='Not applicable';$rows[$index]['staff']=$rows[$index]['customer']='Registration cancelled; no registrar records to check';}
                elseif($kind==='glue'&&RegistrarRegistry::namedGlue($d->registrar_key)&&$state==='partial'){
                    $known=count($f['candidates']??[]);$failedGlue=(bool)($f['read_failed']??false);
                    $found=$count.' glue '.($count===1?'record':'records');
                    $explanation=$failedGlue?"Our last check of the known hosts didn't finish, so the saved records are kept. This registrar can't list every glue record."
                        :"This registrar can't list every glue record, ".($known?'so we check the '.$known.' '.($known===1?'host':'hosts').' we know about and found '.$found.'.':'and we know of no hosts to check.');
                    $rows[$index]['staff']=$explanation.' You can change glue records one at a time, but not replace the whole list.';
                    // A finished check of the known hosts is all this registrar allows, so staff have nothing to review.
                    $rows[$index]['limited']=!$failedGlue;
                    // Enom checks named hosts only: the row lists the ones we know, and support handles one not shown. Customers never see the registrar name.
                    $rows[$index]['customer']=$failedGlue
                        ? 'Our last check of the known hosts didn’t finish.'
                        : 'The registrar can’t list every glue record.';
                    $rows[$index]['support']=true;
                }
                // A full list shows its hosts, so only an empty one needs words.
                elseif($kind==='glue'&&$state==='complete'){$rows[$index]['customer']=$count?'':'No glue records.';}
                if($kind==='glue'){$rows[$index]['hosts']=array_keys($f['records']??[]);}
                if($kind==='dns'){
                    $records=$f['records']??[];
                    if($records&&$state==='unknown'){$caaAt=$f['at'];}
                    if(!$records&&$state!=='complete'){$records=$f['last_good']['records']??[];$caaAt=$f['last_good_at'];}
                    foreach($records as $record){
                        if(($record['type']??null)!=='CAA'){continue;}
                        $caa[]=['name'=>$record['name']??'@','type'=>'CAA','value'=>$record['address']??'','ttl'=>$record['ttl']??null];
                    }
                }
            }
        }
        if($cancelled){$status['stale']=false;}
        // A due read that has not started waits its turn in the account's read queue: staff read that, not a past time as the next read.
        return [...$status,'read_failed'=>$failed,'read_queued'=>$status['next_read']!==null&&$status['next_read']<=$now->getTimestamp(),'initial_read_pending'=>$initial,'registrar_key'=>$d->registrar_key,'cancelled_without_records'=>$cancelled,'not_at_registrar'=>$notYet,'current_read'=>$currentRead,'rows'=>$rows,'caa'=>$caa,'caa_at'=>$caaAt,'staff_hold'=>match($hold){'budget_exhausted','call_cap'=>'Account call limit reached.','caa_unsupported'=>'CAA records cannot be read from Enom here. Manage DNS at Enom.',default=>null}];
    }
}
