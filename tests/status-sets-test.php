<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. One status vocabulary: domain, registrar request and registrar account sets.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus, DomainListRow, DomainStatus, RequestStatus};

$pill=static fn(string $label,string $tone,?string $reason=null)=>['label'=>$label,'tone'=>$tone,'reason'=>$reason];
foreach ([DomainStatus::SET,RequestStatus::SET,AccountStatus::SET] as $set) {
    foreach ($set as [$label,$tone]) {
        // Not for sale is the one three-word pill: an account with Orders on that sells no TLD.
        expect((str_word_count($label)<=2||$label==='Not for sale')&&!preg_match('/\d/',$label),'Pill text is one or two words, no digits: '.$label);
        expect(in_array($tone,['success','info','warning','danger','gray'],true),'Tone is a status colour: '.$label);
    }
}

// 2.1 Domain.
same(['expires_today','warning'],[DomainStatus::key('expires_today'),DomainStatus::for('expires_today')['tone']],'The expiry day is its own status, in the warning tone');
foreach ([
    'active'=>$pill('Active','success'),
    'registration_pending'=>$pill('Pending registration','info'),
    'transfer_pending'=>$pill('Pending transfer','info'),
    'awaiting_payment'=>$pill('Unpaid','info','Invoice not paid'),
    'awaiting_code'=>$pill('Action required','warning','Auth code needed'),
    'renewal_off_expiring'=>$pill('Action required','warning','Auto-renew off'),
    'needs_review'=>$pill('Under review','warning'),
    'adoption_pending'=>$pill('Under review','warning','Import not confirmed'),
    'held'=>$pill('Under review','warning'),
    'uncertain'=>$pill('Under review','warning'),
    'active_no_expiry'=>$pill('Under review','warning','Expiry missing'),
    'expired'=>$pill('Expired','danger',DomainStatus::LATE),
    'grace'=>$pill('Expired','danger',DomainStatus::LATE),
    'redemption'=>$pill('Redemption','danger',DomainStatus::RESTORE),
    'registration_rejected'=>$pill('Failed','danger','Registration did not finish'),
    'transfer_rejected'=>$pill('Failed','danger','Transfer did not finish'),
    'cancelled'=>$pill('Cancelled','gray'),
    'something_new'=>$pill('Under review','warning'),
] as $state=>$expected) { same($expected,DomainStatus::for($state),'Domain state '.$state); }
same($pill('Under review','warning'),DomainStatus::for(null),'No domain state gives the customer no step of their own');
same($pill('Under review','warning','Transfer on hold'),DomainStatus::for('held','Transfer on hold'),'The caller names the hold cause');

// The customer list: ended statuses share the Inactive tab, so an older ?status=cancelled link opens it; others keep their own tab.
same(['inactive','inactive','inactive','inactive','active','failed',null],array_map(DomainStatus::tab(...),['cancelled','transferred_away','deleted','inactive','active','failed',null]),'Status to list tab');
// Tabs show All, each tab with domains or selected, then Inactive last; ended statuses never get their own tab.
same([[5,'all',false],[3,'active',false],[0,'expired',true],[2,'inactive',false]],
    array_map(fn(array $tab)=>array_slice($tab,1),DomainListRow::tabs([''=>5,'active'=>3,'inactive'=>2],'expired',fn(?string $status)=>$status??'all')),'Customer list tabs');
// 2.2 Registrar request.
// Only the customer can pay, so staff see a wait, not an action.
same(['Unpaid','Action required','In progress','Under review','Completed','Failed','Cancelled'],array_column(RequestStatus::SET,0),'Request labels');
same(['info','warning','info','warning','success','danger','gray'],array_column(RequestStatus::SET,1),'Request tones');
foreach ([
    'queued'=>$pill('In progress','info'), 'pending'=>$pill('In progress','info'),
    'held'=>$pill('Under review','warning','Not sent'),
    'uncertain'=>$pill('Under review','warning','Registrar has not confirmed the result'),
    'succeeded'=>$pill('Completed','success'),
    'rejected'=>$pill('Failed','danger'),
    'something_new'=>$pill('Under review','warning','Status missing'),
] as $state=>$expected) { same($expected,RequestStatus::for($state),'Request state '.$state); }
// An unpaid request: the word and tone; its explanation is copy.
same(['Unpaid','info'],array_values(array_intersect_key(RequestStatus::for('waiting'),['label'=>1,'tone'=>1])),'Request state waiting');
same($pill('Under review','warning',"Not sent: couldn't load the registrar account's settings"),
    RequestStatus::for('held',"couldn't load the registrar account's settings"),'Held reason keeps the real cause');
same($pill('Failed','danger','Registrar rejected the transfer'),RequestStatus::for('rejected','Registrar rejected the transfer'),'Rejected shows the registrar reason');
same($pill('Under review','warning','Status missing'),RequestStatus::for(null),'No request state is Under review with the cause');

// 2.3 Registrar account.
same(['Active','Orders paused','Not for sale','Not connected','Connection failed'],array_column(AccountStatus::SET,0),'Account labels');
same(['success','warning','warning','gray','danger'],array_column(AccountStatus::SET,1),'Account tones');
same(['label'=>'Not for sale','tone'=>'warning','reason'=>'No TLD on sale','act'=>true],AccountStatus::notSelling('No TLD on sale'),'An account that sells nothing asks staff to act');
foreach ([
    'matched'=>$pill('Active','success'),
    'not_configured'=>$pill('Not connected','gray'),
    'server_disabled'=>$pill('Not connected','gray','Off in Paymenter'),
    'server_unavailable'=>$pill('Connection failed','danger','Registrar account not found'),
    'site_invalid'=>$pill('Connection failed','danger','Site address must use HTTPS'),
    'site_unbound'=>$pill('Connection failed','danger','Site address not approved for live mode'),
    'site_mismatch'=>$pill('Connection failed','danger','Site address changed'),
    'configuration_unavailable'=>$pill('Connection failed','danger','Could not load account settings'),
    'something_new'=>$pill('Connection failed','danger','Status missing'),
] as $state=>$expected) { same($expected,AccountStatus::for($state),'Account state '.$state); }
same($pill('Orders paused','warning','Paused by staff'),AccountStatus::for('matched',processing:false),'Processing off pauses orders');
same($pill('Orders paused','warning','Request #2 unconfirmed'),AccountStatus::for('matched',processing:false,reason:'Request #2 unconfirmed'),'The caller names the pause cause');
same($pill('Orders paused','warning','Demo registrar off while Enom Test mode is on'),
    AccountStatus::for('matched',processing:false,reason:AccountStatus::DEMO_PAUSED),'Demo pause cause');
same($pill('Not connected','gray'),AccountStatus::for('not_configured',processing:false),'Processing does not matter before a connection');
echo "Status set checks passed.\n";
