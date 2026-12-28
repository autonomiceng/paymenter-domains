<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices, StaffDomainInputs, StaffDomainSync};
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
staffPanel(); [, $domain]=staffData(ordinaryCompleted:true); \Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$domain->update(['observation'=>[...$domain->observation,'renewal_ownership'=>[
    'identity'=>ObservationRecords::identity($domain),'owned'=>false,'at'=>gmdate(DATE_ATOM)]]]);
// Exercise the actual rendered page for every known state, including derived and unfamiliar states.
foreach(array_keys(DomainDecisions::ALERTS) as $code){ObligationAlerts::record($domain,$code,time());}
// A sync alert only counts while the sync is stopped, because Resume sync is its way out.
DB::table('domains_observation_work')->insert(['server_id'=>$domain->server_id,'account_fingerprint'=>$domain->account_fingerprint,
    'domain_id'=>$domain->id,'generation'=>$domain->authority_generation,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>1]);
// The stopped-sync row already names this alert; it does not repeat the generic cause.
$pageCause=static function(string $code)use($domain):string {
    $current=$domain->fresh();$notice=DomainNotices::notice($current);
    if($code==='observation_review'&&($notice['resume']??false)){
        expect(is_string($notice['title']??null)&&$notice['title']!=='','A stopped read has a real notice title');return $notice['title'];
    }
    // Its evidence and next step are the Departure check rows, which the renewal row points to.
    return $code===RenewalOwnership::REVIEW?DomainDecisions::SEE_DEPARTURE:DomainDecisions::alertCause($code,$current);
};
same('Sync stopped. Ask staff who can resume sync.',DomainDecisions::alertCause('observation_review'),'The list cause names staff with resume permission');
$hidden=[];
foreach([...array_keys(DomainStatus::STATES),'unknown'] as $status){
    DB::table('domains_domains')->where('id',$domain->id)->update(['status'=>$status,'provider_expires_at'=>null,'last_synced_at'=>null]);
    $html=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$domain->id])->assertSuccessful()->html();
    $text=html_entity_decode(strip_tags($html),ENT_QUOTES);
    foreach(DomainDecisions::ALERTS as $code=>[$row]){
        $cause=$pageCause($code);
        // Nothing syncs on an ended or departed domain, so a stopped sync is no job there. Confirming a departure resolves it.
        if($code==='observation_review'&&(DomainDecisions::ended($domain->fresh())||$status==='departed')){
            if($status==='departed'){ObservationRecords::hold($domain->fresh(),'read_unavailable',new DateTimeImmutable);}
            $alerts=StaffDomainInputs::for([$domain->fresh()])[$domain->id]['alerts'];
            same(false,in_array('observation_review',array_column($alerts,'code'),true),'Stopped-sync alerts are ineligible for '.$status);
            continue;
        }
        // A departure review applies only while this current holding is fenced, never to a pending acquisition or ended domain.
        if($code===RenewalOwnership::REVIEW&&!RenewalOwnership::blocked($domain->fresh())){continue;}
        if(!str_contains($text,$cause)||$code==='observation_review'&&StaffDomainSync::sync($domain->fresh())!=='failed'){$hidden[]=$code.'/'.$status;}
    }
}
same([],$hidden,'No open alert may be hidden on a domain page: '.implode(', ',$hidden));
echo "All alert kinds visible in every domain state.\n";
$nativeSuccessful=true;echo "Staff alert visibility passed.\n";
