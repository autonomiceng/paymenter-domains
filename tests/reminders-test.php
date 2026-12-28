<?php
// Enom444f31c reminders scenarios plus neutral/fair safety regressions. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use App\Models\NotificationTemplate;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Models\Price;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderSchedules,ReminderTemplates};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
[$d,$invoice,$op]=$make(placeholderComFixtureName('neutral-reminder-placeholder.com'));
// New longer-term billing remains closed on signed C2; reminders must still describe already-issued legacy debt.
require_once __DIR__.'/Support/retained-reminder-invoice.php';
[$invoice,$op]=retainedReminderInvoice($d,$invoice,$op,3);
\App\Helpers\ExtensionHelper::addFailedPayment($invoice, null, $invoice->remaining);
same(false,$reminders->remind((int)$d->id),'A paused schedule sends no reminder');Mail::assertNothingOutgoing();
$enable();expect($reminders->remind((int)$d->id),'Known multi-year invoice sends');
Mail::assertQueued(DomainNotice::class,fn($mail)=>$mail->data['payment_failed']===true&&$mail->data['years']===3&&$mail->data['domain']===$d->domain&&$mail->data['invoice']===true);
$last=Mail::queued(DomainNotice::class)->last()->data;
same([null,null],[$last['charge_day'],$last['retry_at']],'No scheduled debit on a manual renewal');
same([null,false],[$last['charge_line'],$last['card_warning']],'A template staff edited can still print what it always could');
$states=\Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates::class;
$expiry=$d->provider_expires_at->format('Y-m-d');
$sample=clone $op;$sample->registrar_key='namesilo';
$domain=clone $d;$domain->registrar_key='namesilo';$domain->observation=[];
$deadline=strtotime($expiry.' 00:00 UTC -1 day');
same($deadline-1,$states::lastPayment($sample,$domain,$clock->now()),'NameSilo closes before the printed expiry day');
same(null,$states::renewalHold($sample,$domain,new DateTimeImmutable('@'.($deadline-1))),'The last second still pays');
same('deadline',$states::renewalHold($sample,$domain,new DateTimeImmutable('@'.$deadline)),'The payment gate closes at the same boundary');
same(false,$reminders->remind((int)$d->id),'email.once: One notice per domain/generation/expiry/window');
$clock->instant=$clock->now()->modify('+2 days');same(false,$reminders->remind((int)$d->id),'No duplicate catch-up');
$marker=fixtureNoticeEvents()->sole();same('notice_accepted',$marker->kind,'Queue acceptance distinct from delivery');
// Template upgrades and schedule enrollment retain staff edits and history.
$template=NotificationTemplate::where('key','domains_domain_expiring')->sole();$template->update(['subject'=>'Customized {{ $domain }}']);
ReminderTemplates::ensure();same('Customized {{ $domain }}',$template->fresh()->subject,'setting.email-text: Custom template survives upgrade');
$current=ReminderTemplates::definitions()['domains_domain_expiring'];
$template->forceFill(['body'=>'Custom email','in_app_body'=>'Custom app','subject'=>'Custom subject','enabled'=>false,
    'mail_enabled'=>'never','in_app_enabled'=>'never','in_app_title'=>'Custom title','in_app_url'=>'/custom','edit_preference_message'=>'Custom preference'])->save();
$before=NotificationTemplate::orderBy('id')->get()->map->getAttributes()->all();ReminderTemplates::ensure();
same($before,NotificationTemplate::orderBy('id')->get()->map->getAttributes()->all(),'An upgrade keeps every edited field and setting');
$template->forceFill(array_intersect_key($current,$template->getAttributes()))->save();
$siblings=NotificationTemplate::where('key','!=','domains_domain_expiring')->orderBy('id')->get();
foreach($siblings as $sibling){$sibling->update(['body'=>'Custom sibling email','in_app_body'=>'Custom sibling app']);}
$before=$siblings->map(fn($row)=>$row->fresh()->getAttributes())->all();ReminderTemplates::ensure();
same($before,$siblings->map(fn($row)=>$row->fresh()->getAttributes())->all(),'Other managed templates retain custom content and settings');
// Text an earlier release installed is renewed field by field, also after the admin form changed its line ends. Text staff wrote stays.
$credit=NotificationTemplate::where('key','domains_credit_removed')->sole();$fresh=ReminderTemplates::definitions()['domains_credit_removed'];
$credit->update(['subject'=>"Account credit removed after a bank dispute\r\n",'body'=>'Written by staff']);ReminderTemplates::ensure();
same([$fresh['subject'],'Written by staff'],[$credit->fresh()->subject,$credit->fresh()->body],'setting.email-text: An upgrade renews only text it installed itself');
// An old subject that staff put in the title is their edit, though an earlier release once installed that text as a subject.
$applied=NotificationTemplate::where('key','domains_dispute_credit_applied')->sole();$title=$applied->in_app_title;
$applied->update(['subject'=>'Account credit applied to dispute invoice','in_app_title'=>'Account credit applied to dispute invoice']);ReminderTemplates::ensure();
same([ReminderTemplates::definitions()['domains_dispute_credit_applied']['subject'],'Account credit applied to dispute invoice'],
    [$applied->fresh()->subject,$applied->fresh()->in_app_title],'setting.email-text: An old text counts only in the field it was installed in');
$applied->update(['in_app_title'=>$title]);
// A default listed as earlier would be replaced for ever, and a changed default whose old text is not listed never reaches a shop.
$earlier=(new ReflectionClassConstant(ReminderTemplates::class,'EARLIER'))->getValue();
foreach(ReminderTemplates::definitions() as $key=>$fields){foreach(['subject','body','in_app_title','in_app_body'] as $field){
    expect(!in_array(ReminderTemplates::fingerprint($fields[$field]),$earlier["$key.$field"]??[],true),"$key $field is a current text, not an earlier one");
}}
$credit->update(['subject'=>$fresh['subject'],'body'=>$fresh['body']]);

$row=fixtureReminders();
$saves=static fn()=>array_values(array_filter(\Paymenter\Extensions\Servers\Domains\Audit\Audit::recent($d->server_id,'staff_settings'),static fn($entry)=>isset($entry['after']['reminders'])));
same(1,count($saves()),'Schedule change has retained actor/reason/before/after audit');
commerceReject(fn()=>fixtureSaveReminders($staff, true, '7', '3', 'test_stale', 'older revision'));
foreach([str_repeat('é',4),str_repeat('é',501),"valid\xff"] as $bad){commerceReject(fn()=>fixtureSaveReminders($staff, true, '7', '3', $bad, $row->revision));}
fixtureSaveReminders($staff, true, '7', '3', str_repeat('🦦',500), $row->revision);
$audit=$saves();same(str_repeat('🦦',500),end($audit)['reason'],'Schedule accepts 500 Unicode characters');
commerceReject(fn()=>ReminderSchedules::offsets('bogus,7'));
// Unknowns and missing/held obligations create staff alerts without a customer guess.
foreach(['expiry','cost','price','held','missing'] as $case){
    [$x,$bill,$renew]=$make(placeholderComFixtureName('unknown-'.$case.'-placeholder.com'),$case!=='missing');
    if($case==='expiry'){$x->update(['provider_expires_at'=>null]);}
    if($case==='held'){$renew->update(['state'=>'held']);}
    $rate=Price::where('server_id',$x->server_id)->where('action','renew')->sole();$original=$rate->getAttributes();$tld=\Paymenter\Extensions\Servers\Domains\Models\Tld::where(['server_id'=>$x->server_id,'tld'=>$x->tld])->sole();$retained=$tld->getRawOriginal('catalogue_retained_annual_retail');
    if($case==='cost'){$rate->update(['revision'=>$rate->revision+1,...costColumns(null)]);}if($case==='price'){$tld->update(['catalogue_retained_annual_retail'=>null]);}
    $before=Mail::queued(DomainNotice::class)->count();same($case!=='expiry',$reminders->remind((int)$x->id),'Only an unknown expiry sends nothing: '.$case);
    same($before+($case==='expiry'?0:1),Mail::queued(DomainNotice::class)->count(),'One notice for '.$case);
    if($case!=='expiry'){same(in_array($case,['cost','price'],true)?true:null,Mail::queued(DomainNotice::class)->last()->data['invoice'],'Known issued invoice is independent of current quote/cost: '.$case);}
    $code=['expiry'=>'unknown_expiry','cost'=>'unknown_cost','price'=>'unknown_price','held'=>'held_obligation','missing'=>'missing_obligation'][$case];
    expect(DB::table('domains_obligation_alerts')->where('domain_id',$x->id)->where('code',$code)->exists(),'Durable staff alert: '.$case);
    if($case==='missing'){
        // Days that can't be read send nothing, but the renewal checks still run: the invoice is still missing.
        $days=fixtureReminders()->before_days;fixtureReminders(['before_days'=>'[366]']);same(false,$reminders->remind((int)$x->id),'Unreadable days send no notice');
        same([1,1],array_map(static fn(string $open)=>DB::table('domains_obligation_alerts')->where('domain_id',$x->id)->where('code',$open)->whereNull('resolved_at')->count(),['missing_obligation','reminder_failed']),
            'Unreadable days keep the open missing invoice alert beside their own');
        fixtureReminders(['before_days'=>$days]);
    }
    DB::table('domains_prices')->where('id',$rate->id)->update($original);DB::table('domains_tlds')->where('id',$tld->id)->update(['catalogue_retained_annual_retail'=>$retained]);
}
// Owner Off sends expiry information without promising scheduled renewal or a new invoice.
foreach ([false, true] as $alreadySent) {
    $name = $alreadySent ? 'owner-off-upgraded-placeholder.com' : 'owner-off-reminder-placeholder.com';
    [$ownerOff]=$make(placeholderComFixtureName($name),false);
    $ownerOff->update(['renewal_policy'=>[...$ownerOff->renewal_policy,'owner_auto_renew'=>false]]);
    $enable('30,7','3');
    $originalZone = date_default_timezone_get();
    try {
        date_default_timezone_set('Pacific/Auckland');
        $clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
        if ($alreadySent) {
            // Sent on September 17, before the site moved to this time zone.
            $sent = (new DateTimeImmutable('2027-09-17T12:00:00Z'))->getTimestamp();
            $identity = $ownerOff->id.':renew:'.$ownerOff->authority_generation.':2027-10-17:30';
            DB::transaction(fn()=>Audit::append((int)$ownerOff->id,'notice_accepted',['template'=>'domains_domain_expiring','claimed_at'=>$sent,'at'=>gmdate(DATE_ATOM,$sent)],hash('sha256',$identity),'domain',(int)$ownerOff->user_id));
            same(false,$reminders->remind($ownerOff->id),'A reminder does not send again after a time zone change');
        } else {
            expect($reminders->remind($ownerOff->id),'email.expiring: Owner Off still receives expiry information');
            Mail::assertQueued(DomainNotice::class,fn($mail)=>$mail->data['domain']===$ownerOff->domain
                &&$mail->data['days']===30&&!$mail->data['invoice']&&$mail->data['invoice_on']===null&&!$mail->data['complimentary']);
        }
    } finally { date_default_timezone_set($originalZone); }
}
[$ownerIssued,$ownerInvoice]=$make(placeholderComFixtureName('owner-off-issued-reminder-placeholder.com'));$ownerIssued->update(['renewal_policy'=>[...$ownerIssued->renewal_policy,'owner_auto_renew'=>false]]);
expect($reminders->remind($ownerIssued->id),'An invoice ordered after Off keeps its reminder');
Mail::assertQueued(DomainNotice::class,fn($mail)=>$mail->data['domain']===$ownerIssued->domain&&$mail->data['invoice']&&$mail->data['invoice_url']===route('invoices.show',$ownerInvoice));
// The customer's switch cancels the unpaid invoice, so the required expiry notice asks nobody to pay it.
[$switched]=$make(placeholderComFixtureName('owner-switched-off-reminder-placeholder.com'));(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock))->set($switched->service->user,$switched->id,false);
expect($reminders->remind($switched->id),'The expiry notice still goes out after Off');
same([false],Mail::queued(DomainNotice::class,fn($mail)=>$mail->data['domain']===$switched->domain)->map(fn($mail)=>(bool)$mail->data['invoice'])->values()->all(),'No reminder names the cancelled invoice');
// A failed render has no send claim and can retry safely after a staff template correction.
[$x]=$make(placeholderComFixtureName('render-failure-placeholder.com'));$template->update(['body'=>'{{ $missing->property }}']);
same(false,$reminders->remind((int)$x->id),'Bad staff template cannot be marked sent');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$x->id)->where('code','template_failed')->exists(),'Render problem visible');
// These alerts also fire when only the in-app notice failed, so they must not blame email.
foreach(['delivery_uncertain','template_failed'] as $code){expect(!preg_match('/mail/i',ObligationAlerts::LABELS[$code]),'Alert names no channel: '.$code);}
$template->update(['body'=>ReminderTemplates::definitions()['domains_domain_expiring']['body']]);
expect($reminders->remind((int)$x->id),'Corrected template retries before queue handoff');
// Account credit paid part of the renewal: the notice asks for the rest.
[$x,$partly,$owed]=$make(placeholderComFixtureName('part-paid-placeholder.com'));
\App\Helpers\ExtensionHelper::addFailedPayment($partly,null,$partly->remaining);
\App\Helpers\ExtensionHelper::addPayment($partly->id,null,'5.00',isCreditTransaction:true);
expect($reminders->remind((int)$x->id),'A part-paid renewal still gets its notice');
same('$'.number_format((float)$owed->amount-5,2),Mail::queued(DomainNotice::class,fn($mail)=>$mail->data['domain']===$x->domain)->sole()->data['amount'],'A part-paid renewal asks for what is left');
same(false,Mail::queued(DomainNotice::class,fn($mail)=>$mail->data['domain']===$x->domain)->sole()->data['payment_failed'],'A payment that went through after a decline is the latest one');
// Two-day catch-up, never three; closest window wins without backfilling older offsets.
foreach([1=>true,2=>true,3=>false] as $late=>$expected){[$x]=$make(placeholderComFixtureName('catchup-'.$late.'-placeholder.com'));$clock->instant=$clock->now()->modify('+'.$late.' days');same($expected,$reminders->remind((int)$x->id),'Bounded catch-up day '.$late);}
// Retained per-obligation margin alert survives replacement of the latest health projection.
[$x,$bill,$renew]=$make(placeholderComFixtureName('retained-margin-placeholder.com'));
$x->update(['observation'=>[]]);DB::table('domains_operations')->where('id',$renew->id)->update(['policy'=>encrypt(json_encode([...$renew->policy,'price'=>[...$renew->policy['price'],'staff_alert'=>'below_cost','retained'=>false]]),false)]);
expect($reminders->remind((int)$x->id),'Below-cost invoice is never blocked by margin');
expect(DB::table('domains_obligation_alerts')->where('operation_id',$renew->id)->where('code','below_cost')->exists(),'Original operation margin alert retained');
// Fair durable cursors: a broken first account still gives the other its next turn.
$enable();$clock->instant=new DateTimeImmutable('2027-10-11T12:00:00Z');
$other=\Paymenter\Extensions\Servers\Domains\Models\Domain::create(['user_id'=>$d->user_id,'service_id'=>987654,'domain'=>'second-reminder-placeholder.com','sld'=>'second-reminder-placeholder','tld'=>'com','server_id'=>$tlds[1]->server_id,'registrar_key'=>$tlds[1]->registrar_key,'account_fingerprint'=>$tlds[1]->account_fingerprint,'status'=>'registration_pending']);
$a=iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp(),1,1),false);$b=iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp(),1,1),false);
expect(count($a)===1&&$b===[$other->id]&&!array_intersect($a,$b),'Both accounts take independent durable turns');
same([],iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp()),false),'Five-minute cadence bounds repeat sweeps');
// Exhausted saved observation work escalates from retained phase evidence, once per holding.
[$x]=$make(placeholderComFixtureName('observation-exhausted-placeholder.com'));$follow=$x->observation['followup'];
// Activation already queued this phase's first scheduled read; that same job runs out of budget.
DB::table('domains_observation_work')->updateOrInsert(['domain_id'=>$x->id,'generation'=>$x->authority_generation,'phase'=>hash('sha256',$follow['operation_key'])],
    ['server_id'=>$x->server_id,'account_fingerprint'=>$x->account_fingerprint,'due_at'=>$clock->now()->getTimestamp(),'safe_code'=>'budget_exhausted']);
same(1,DB::table('domains_observation_work')->where('domain_id',$x->id)->count(),'One saved observation job per holding phase');
$reminders->remind($x->id);$reminders->remind($x->id);
same(1,DB::table('domains_obligation_alerts')->where('domain_id',$x->id)->where('code','observation_review')->count(),'Once-only pending/read escalation');
// Verification mail has its own clock and follows the current holding, even with expiry reminders off.
fixtureReminders(['enabled'=>false]);
[$contact]=$make(placeholderComFixtureName('contact-check-placeholder.com'),false);
$binding=AccountBindings::binding(Account::where('server_id',$contact->server_id)->sole());
$read=static function(?array $answer)use($contact,$clock,$binding):void {
    ObservationProjection::save($contact->fresh(),new DomainSnapshot($binding,$contact->domain,true,providerAutoRenew:false),
        TransferStatus::Unknown,$clock->now(),$answer);
};
$deliver=static fn()=>$reminders->remind($contact->id);
foreach (['domains_contact_verify','domains_contact_suspended'] as $key) {
    NotificationTemplate::where('key',$key)->update(['body'=>ReminderTemplates::definitions()[$key]['body']]);
}
config(['domains.support_url'=>'https://example.test/support']);
$saved=\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::owner(\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::contacts($contact->fresh()));
expect($saved!==null,'The owner is saved here');
$pending=['required'=>true,'suspension'=>null,'email'=>$saved['email']];
$scheduled=['due'=>'2027-10-17']+$pending;
$read($pending);
same(false,$deliver(),'No mail without a suspension date');
$read($scheduled);
expect($deliver(),'First confirmed deadline reaches the customer with expiry reminders paused');
$mail=Mail::queued(DomainNotice::class)->last();
expect(str_contains($mail->render(), $mail->data['support_url']),'Missing verification mail links to support');
expect($mail->hasTo($contact->service->user->email),'The shop customer receives the reminder');
same([$contact->domain,$pending['email']],[$mail->data['domain'],$mail->data['address']],'The registrar sent the link to the owner saved here');
$read($scheduled);
same(false,$deliver(),'Repeated reads share the request');
$clock->instant=$clock->now()->modify('+3 days');
same(false,$deliver(),'A stale read cannot start the final reminder');
$read($scheduled);
ObservationRecords::failPrimary($contact->fresh(),$clock->now());
same(false,$deliver(),'A failed refresh cannot send the final reminder');
$read($scheduled);
expect($deliver() && !$deliver(),'Three days left sends once');
$read(null);
$read($scheduled);
same(false,$deliver(),'A missed check does not reset delivery');
$read(null);
$read(['email'=>'changed@example.org']+$scheduled);
expect($deliver() && !$deliver(),'A confirmed change of destination after an incomplete read starts a new request');
$mail=Mail::queued(DomainNotice::class)->last();
expect($mail->hasTo($contact->service->user->email) && !$mail->hasTo('changed@example.org'),'Only the shop customer receives the reminder');
same([null,false],[$mail->data['address'],str_contains($mail->render(),'changed@example.org')],'An owner only the registrar has is never named: it can be an earlier one');
$read(['required'=>false,'suspension'=>null]);
same(false,$deliver(),'Verified stops all mail');
$read($scheduled);
expect($deliver() && !$deliver(),'A new check first seen inside three days sends only once');
$clock->instant=$clock->now()->modify('+3 days');
$read($scheduled);
same(false,$deliver(),'Passing a deadline cannot announce suspension');
$read(['required'=>true,'suspension'=>'email']);
expect($deliver() && !$deliver(),'Confirmed suspension without a date sends once');
same(null,Mail::queued(DomainNotice::class)->last()->data['address'],'No unconfirmed verification address');
$read(['required'=>false,'suspension'=>'contacts']);
same(false,$deliver(),'A default contact hold has no email link');
// Offsets/customer data never contain registrar, account IDs, costs, payload or credentials.
foreach(Mail::queued(DomainNotice::class) as $mail){$rendered=$mail->render().view('domains::mail-text',$mail->content()->with)->render();
    expect(!preg_match('/enom|namesilo|PRIVATE-|account-enom|account-namesilo/i',$rendered),'Neutral safe HTML and text');}
expect(!class_exists('Paymenter\\Extensions\\Servers\\Domains\\Domains',false),'No installed runtime');
echo "Neutral renewal reminders, unknown/held/missing alerts, retained customization and bounded catch-up passed.\n";$nativeSuccessful=true;
