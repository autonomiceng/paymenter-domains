<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies;
(new Installation)->install();staffPanel();[, $d]=staffData(ordinaryCompleted:true);
$actor=staffUser(array_keys(Staff::permissions()));Auth::setUser($actor);
$now=new DateTimeImmutable('2026-11-05T18:00:00Z');
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new class($now) implements \Paymenter\Extensions\Servers\Domains\Contracts\Clock{public function __construct(private DateTimeImmutable $now){}public function now():DateTimeImmutable{return $this->now;}});
// Synthetic retained failure receipt, with no provider results. Native encrypted casts,
// persisted work and actual staff renderers are needed to reproduce the affected rows.
$d->update(['observation'=>['record_failure'=>['identity'=>ObservationRecords::identity($d),'at'=>$now->format(DATE_ATOM)],'read_retry'=>['at'=>$now->format(DATE_ATOM)]],'last_synced_at'=>null]);
DB::table('domains_observation_work')->insert(['domain_id'=>$d->id,'server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,'generation'=>$d->authority_generation,'phase'=>'holding','due_at'=>$now->getTimestamp()+60,'tries'=>2,'safe_code'=>'read_failed']);
$d->server->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['type'=>'boolean','value'=>true]);
$recordFamilies=RecordFamilies::read($d->fresh(),$now);
$panel=Livewire\Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id]);
$nativePage=$panel->instance();
$dom=new DOMDocument;@$dom->loadHTML($panel->html());$xp=new DOMXPath($dom);
same(1,substr_count($dom->textContent,$recordFamilies['read_cause']),'Staff see one cause for all unread records');
$times=array_map(fn($t)=>strtotime($t->getAttribute('datetime')),iterator_to_array($xp->query('//*[@data-piece="notice"]//time')));
same([$now->getTimestamp(),$now->getTimestamp()+60],$times,'The notice has the failure and scheduled retry times');
foreach(['Nameservers','DNS records'] as $label){
    same(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label(),panelRowValue($panel->html(),$label),$label.' has no confirmation');
}
// A successful read with no saved contact is a different state from a failed lookup.
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['safe_code'=>'refreshed','tries'=>0]);
$known=['state'=>'complete','records'=>[]];
$d->update(['last_synced_at'=>$now,'observation'=>['records'=>['identity'=>ObservationRecords::identity($d->fresh()),'at'=>$now->format(DATE_ATOM),'sequence'=>0,'format'=>1,'capability_revision'=>$d->registrar_key.'-records-1',
    'expected_families'=>array_fill_keys(['dns','srv','ds','glue'],'supported'),'families'=>array_fill_keys(['dns','srv','ds','glue'],$known),
    'settings'=>['nameservers'=>['state'=>'complete','facts'=>['nameservers'=>['ns1.example.net','ns2.example.net']]],'contacts'=>['state'=>'complete','facts'=>[]],'flags'=>['state'=>'complete','facts'=>[]]]]]]);
$contactsFamily=array_column(RecordFamilies::read($d->fresh(),$now)['rows'],null,'kind')['contacts'];$contactsFact=DomainDecisions::for($d->fresh())['Contacts'];
same([null,'complete'],[$contactsFact['value'],$contactsFamily['state']],'Fixture: contacts read complete, none saved');
$familyRow=new ReflectionMethod($nativePage,'familyRow');
$contactsHtml=\Filament\Schemas\Schema::make($nativePage)->components([$familyRow->invoke($nativePage,$contactsFamily,$contactsFact,[])])->toHtml();
$contactsDom=new DOMDocument;@$contactsDom->loadHTML($contactsHtml);$contactsXp=new DOMXPath($contactsDom);
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label(),panelRowValue($contactsHtml,'Contacts'),'A complete read with no saved contacts reads Not set, not a failed read');
expect(str_contains($contactsHtml,'data-domains-tone="warn"'),'No saved contacts stays a job for staff');
expect(str_contains($contactsHtml,DomainDecisions::ADD_CONTACTS),'Missing contacts keep their own step after a successful read');
// ui-r15 R5: once the read stopped, a sync won't help. DS is a plain red Missing, and partial families ask for no refresh.
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['safe_code'=>'read_unavailable','tries'=>5,'due_at'=>0]);
$s=$d->fresh()->observation;$s['records']['families']['ds']=['state'=>'unknown','records'=>[]];$s['records']['families']['glue']=['state'=>'partial','records'=>[]];$d->update(['observation'=>$s]);
same('Read stopped',DomainDecisions::for($d->fresh())['Last sync']['value'],'Fixture: the read stopped');
$ds=\Paymenter\Extensions\Servers\Domains\Presentation\DsState::staff($d->fresh());same([null,null],[$ds['value'],$ds['sub']],'Stopped read: DS is plain Missing');
$dsHtml=\Filament\Schemas\Schema::make($nativePage)->components([$familyRow->invoke($nativePage,array_column(RecordFamilies::read($d->fresh(),$now)['rows'],null,'kind')['ds'],$ds,[])])->toHtml();
expect(!str_contains($dsHtml,'Sync this domain')&&str_contains($dsHtml,'data-domains-tone="err"'),'Stopped read: the DS row is red and asks for no sync');
$glue=array_column(RecordFamilies::read($d->fresh(),$now)['rows'],null,'kind')['glue'];
expect($glue['state']==='partial'&&!str_contains($glue['staff'],'before editing'),'Stopped read: a partial family asks for no refresh');
$nativeSuccessful=true;echo "Compact native staff Missing and consistent failed-read guidance passed.\n";
