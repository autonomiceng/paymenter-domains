<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations, ViewOperation};
use Carbon\Carbon;
use Illuminate\Support\Facades\{Blade, DB};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStates;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationRecords, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderTemplates, RenewalReminders};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges, Reads};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, OwnedDomain, StaffTime};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestFacts, StaffOperationReview, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;

app()->instance(Clock::class, $clock);
app()->instance(DomainBilling::class, $billing);
$others = [];
foreach (range(1, 4) as $i) {
    [$others[]] = $holder(placeholderComFixtureName('early-list-'.$i.'-placeholder.com'));
}
[$near] = $holder(placeholderComFixtureName('checked-issue-boundary-placeholder.com'));
[$domain,$binding] = $holder(placeholderComFixtureName('checked-early-placeholder.com'));
$start = new DateTimeImmutable('2027-09-12T00:00:00Z');
$clock->instant = $start->modify('-1 second');
activeCommerceFacts($clock->now(), $start->modify('+30 days'), $fixturePorts);
$observeRenewalCost($binding);
$kind = DomainChanges::RenewNow;
$preview = static fn() => $kind->preview($user, $user->id, $domain->id, ['years'=>1]);
$ref = bin2hex(random_bytes(32));
$plan = $preview();
same($clock->now()->modify('+7 days')->getTimestamp(), $plan['change']['early_close_at'], 'A new order shows its projected unpaid closure');
$clock->instant = $start;
Carbon::setTestNow($start);
$result = $kind->submit($user, $user->id, $domain->id, $ref, $plan['token']);
same('confirmed', $result['state'], 'Crossing midnight keeps the same week from creation');
$op = $domain->operations()->findOrFail($result['operation_id']);
$close = $start->modify('+7 days');
$clock->instant = $close->modify('-1 second');
$bill = $op->invoice;
$payment = static fn() => Reads::renewalPayment($bill->id, $user->id);
$ownerPage = static fn() => $owners->present($domain->fresh());
app()->instance(\Paymenter\Extensions\Gateways\AeStripe\Contracts\RenewalCalendar::class, new class {
    public function timeZone(Invoice $invoice): string { return 'America/Los_Angeles'; }
});
$local = $close->setTimezone(new DateTimeZone('America/Los_Angeles'));
$shown = $ownerPage();
$notice = DomainPage::payNotice($shown, DomainPage::sheet($shown));
$missing = new OwnedDomain(...[...get_object_vars($shown), 'statusReasonKey'=>'contacts_incomplete',
    'management'=>['contacts'=>['actions'=>['contacts'=>'/manage/contacts']]]]);
same(['prog', null, 'edit_contacts'], [$notice['tone'], $notice['action'], DomainPage::notice($missing)['action']['key'] ?? null],
    'An optional renewal leaves Pay in the header and keeps the action for missing contacts');
storefrontViews();
$held = new OwnedDomain(...[...get_object_vars($shown), 'changesUnavailable'=>true, 'management'=>[]]);
$heldHtml = (new OwnedDomainController($owners))->show($req($domain, []), $domain->id)->with('domain', $held)->render();
$heldNotices = array_map(static fn($n) => $n->textContent, iterator_to_array(storefrontDom($heldHtml)->query('//*[@data-piece="notice"]')));
same([2, true], [count($heldNotices), str_contains($heldNotices[0], $shown->invoiceLink['closes'])], 'The cancellation time comes before the registrar hold');
// One notice has the ticket link, so the DNS records and Auto-renew rows leave theirs out. Without it each row keeps its own, and a missing invoice always does.
$tickets = static function (array $more) use ($shown): int {
    $page = new OwnedDomain(...[...get_object_vars($shown), 'renewalPaused'=>true, 'management'=>['dns'=>['label'=>'DNS records', 'url'=>null, 'actions'=>[], 'family_only'=>true,
        'family'=>['kind'=>'dns', 'label'=>'DNS records', 'state'=>'unknown', 'value'=>'', 'count'=>0, 'at'=>null, 'last_good_at'=>null, 'confirmed'=>null, 'places'=>[]]]], ...$more]);
    return substr_count(view('domains::show', ['domain'=>$page, 'keys'=>['auto-renew'=>str_repeat('a', 64), 'renew'=>str_repeat('a', 64), 'keep'=>str_repeat('a', 64)]])->render(), 'href="'.e(\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()).'"');
};
same([2, 1, 2], [$tickets([]), $tickets(['changesUnavailable'=>true]), $tickets(['changesUnavailable'=>true, 'renewalPaused'=>false, 'renewalMissing'=>true])],
    'The page offers one ticket link for one problem');
$deadline = $payment();
$last = DomainStates::lastPayment($op, $domain, $clock->now());
$payBy = $local->setTimestamp($last)->format('M j, Y, g:i A T');
same([$last, false, $payBy, false], [$deadline['last_payment'], $deadline['near'], $shown->invoiceLink['pay_by'], $shown->invoiceLink['near']],
    'Early closure leaves the renewal deadline and its last week unchanged for existing callers');
same([$close->getTimestamp(), $local->format('M j, Y, g:i A T')], [$deadline['early_close_at'], $shown->invoiceLink['closes']],
    'The separate closing time agrees across both reads');
same(1, substr_count($notice['text'], $local->format('M j, Y, g:i A T')),
    'The notice gives the actual closing time once');
// With Auto-renew on, the scheduled invoice still comes. Off, only early renewal offers another one, and a cancellation stops both.
$later = static function () use ($ownerPage, $payment): array {
    $page = $ownerPage();
    return [str_contains(DomainPage::payNotice($page, DomainPage::sheet($page))['text'], 'You can still renew'), $payment()['renews_later'] ?? null];
};
DB::beginTransaction();
$offers = [$later()];
fixtureRules($server, ['early_renewal'=>false]);
$offers[] = $later();
$domain->fresh()->update(['renewal_policy'=>[...($domain->fresh()->renewal_policy ?? []), 'owner_auto_renew'=>false]]);
$offers[] = $later();
fixtureRules($server, ['early_renewal'=>true]);
$offers[] = $later();
DB::rollBack();
same([[true, true], [true, true], [false, false], [true, true]], $offers, 'The page promises a later renewal only when one can still come');
$reason = static fn() => Labels::requestStatus($op->fresh())['reason'];
$dueDay = StaffTime::day($shown->renewalDue);
same([1, false], [substr_count($reason(), StaffTime::at($close)), str_contains($reason(), $dueDay)],
    'The request gives the closing time once and omits the later due day');
staffPanel();
$staff = staffUser(['admin.domains.view']);
$staffPage = static function (string $view, int $id) use ($staff, $user) {
    $page = Livewire::actingAs($staff)->test($view, ['record'=>$id])->assertSuccessful();
    auth()->setUser($user);
    return $page;
};
$staffPage(ViewOperation::class, $op->id)->assertSee(StaffTime::at($close))->assertDontSee($dueDay);
$by = static function (array $permissions, ?Operation $request = null) use ($op, $user): ?string {
    auth()->setUser(staffUser($permissions));
    $by = StaffReviewHistory::timeline(($request ?? $op)->fresh(), [])[0]['by'];
    auth()->setUser($user);
    return $by;
};
same([trim($user->first_name.' '.$user->last_name), 'Customer #'.$user->id], [$by(['admin.domains.view', 'admin.users.view']), $by(['admin.domains.view'])],
    'The request names the customer who ordered the renewal, only to staff who can view customers');
$staffDomain = static fn() => $staffPage(ViewDomain::class, $domain->id)->html();
$dates = static function () use ($staffDomain, $close, $dueDay): array {
    $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($staffDomain())));
    return [substr_count($text, StaffTime::at($close)), substr_count($text, $dueDay)];
};
same([1, 0], $dates(), 'An overdue registrar read leaves the cancellation time visible once');
$work = ObservationWork::currentId($domain);
same(1, DB::table('domains_observation_work')->where('id', $work)->update(['due_at'=>$close->getTimestamp()+3600]),
    'The scheduled read is no longer overdue');
same([1, 0], $dates(), 'The staff domain shows only the cancellation time, once');
$strip = static fn(OwnedDomain $page) => DomainPage::slots($page, null, null);
same([$plan['change']['due'], false, true], [$shown->renewalDue, isset($strip($shown)['due']), isset($strip($shown)['expires'])],
    'The early invoice keeps its due date but the strip shows only the domain expiry');
same(null, Reads::renewalPayment($bill->id, $other->id), 'A different owner cannot read the invoice');
$reminder = static fn() => DB::transaction(static function () use ($domain, $clock, $bindings) {
    $alerts = [];
    return RenewalReminders::plan(HoldingLocks::take($domain), ['before'=>[30], 'after'=>[]], $clock->now(), $alerts, $bindings)['data'];
});
$checkReminder = static function () use ($reminder, $shown, $payBy): void {
    $data = $reminder();
    same($payBy, $data['last_payment'], 'Custom reminders retain the regular renewal deadline');
    $template = ReminderTemplates::definitions()['domains_domain_expiring'];
    foreach (['body', 'in_app_body'] as $field) {
        $text = Blade::render($template[$field], $data);
        same([1, false, false], [substr_count($text, $shown->invoiceLink['closes']), str_contains($text, $data['due']), str_contains($text, $payBy)],
            'The expiry reminder gives the same closing time once and no later payment date');
    }
};
$checkReminder();

$requests = static fn() => Livewire::actingAs($staff)->test(ListOperations::class)->assertSuccessful();
$count = static function (Closure $read): array {
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $result = $read();
        return [count(DB::getQueryLog()), $result];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
};
$measure = static function (array $ids) use ($count, $requests, $user, $close): array {
    $page = $requests();
    [$list] = $count(static fn() => $page->filterTable('action', ['renew'])->assertSuccessful());
    $rows = $page->instance()->getTableRecords();
    same(count($ids), $rows->count(), 'The list shows each waiting renewal');
    $note = $page->instance()->getTable()->getColumn('note');
    foreach ($rows as $op) {
        expect(str_contains($note->record($op)->getState(), StaffTime::at($close)), 'Each renewal shows its cancellation time');
    }
    [$alerts, $total] = $count(static fn() => DomainQueries::openAlertCount(Domain::whereKey($ids)));
    same(0, $total, 'A replacement waiting for payment needs no staff action');
    auth()->setUser($user);
    return ['requests'=>$list, 'alerts'=>$alerts];
};

// A replaced unpaid alert puts each domain in the count, but waiting for payment needs no staff action.
$ids = [$domain->id];
ObligationAlerts::record($domain, 'renewal_unpaid', $clock->now()->getTimestamp());
$one = $measure($ids);
$invoiceIds = [$bill->id];
$closures = static fn(array $ids) => Reads::earlyRenewalClosures($ids, $user->id);
[$singleQueries, $single] = $count(static fn() => $closures($invoiceIds));
same([$bill->id => $deadline['early_close_at']], $single, 'The list gives the same closing time as the invoice');
foreach ($others as $extra) {
    $invoice = $billing->invoice($extra->id, $user, 1);
    ObligationAlerts::record($extra, 'renewal_unpaid', $clock->now()->getTimestamp());
    $ids[] = $extra->id;
    $invoiceIds[] = $invoice->id;
}
$many = $measure($ids);
[$pageQueries, $page] = $count(static fn() => $closures($invoiceIds));
ksort($page);
same(array_fill_keys($invoiceIds, $close->getTimestamp()), $page, 'Each early invoice has its own entry');
same($singleQueries, $pageQueries, 'More invoices add no queries to the closing times read');
echo "Invoice closing times: $singleQueries queries for one, $pageQueries for five.\n";
// Contact details the registrar has blank don't stop a renewal, so they cost the list nothing.
DB::beginTransaction();
foreach (Domain::whereKey($ids)->get() as $blank) {
    $blank->update(['observation'=>[...($blank->observation ?? []), 'records'=>['identity'=>ObservationRecords::identity($blank), 'at'=>$clock->now()->format(DATE_ATOM), 'sequence'=>0, 'families'=>[],
        'settings'=>['contacts'=>['state'=>'complete', 'facts'=>['contacts'=>['registrant'=>['first_name'=>'', 'email_address'=>'']], 'collected'=>['registrant'=>true]]]]]]]);
    expect(SavedContacts::missing($blank->fresh()) !== null, 'The fixture leaves contact details blank');
}
[$blankQueries, $blankPage] = $count(static fn() => $closures($invoiceIds));
ksort($blankPage);
same([$pageQueries, $page], [$blankQueries, $blankPage], 'Blank contact details add no queries and change no closing time');
DB::rollBack();
same([], Reads::earlyRenewalClosures($invoiceIds, $other->id), 'Another customer cannot read the closing times');
DB::beginTransaction();
DB::table('domains_operations')->where('invoice_id', $invoice->id)->update(['created_at'=>$start->modify('+1 hour')]);
$second = Reads::renewalPayment($invoice->id, $user->id);
same($single + [$invoice->id => $second['early_close_at']], $closures([$bill->id, $invoice->id]), 'Each time follows its own order');
DB::table('invoices')->where('id', $invoice->id)->update(['user_id'=>$other->id]);
same([], Reads::earlyRenewalClosures([$invoice->id], $other->id), 'The invoice owner must also own the domain');
same([], $closures([$invoice->id]), 'The domain owner must also own the invoice');
DB::rollBack();
$form = $extra->operations()->where('invoice_id', $invoice->id)->sole();
$names = [$by(['admin.domains.view'], $form)];
$issue = new DateTimeImmutable($form->policy['calendar']['issue'].'T00:00:00Z');
DB::beginTransaction();
// East of UTC the issue day begins up to 14 hours earlier, so billing may have made the second one.
foreach (['-15 hours', '-13 hours', '+1 hour'] as $from) {
    DB::table('domains_operations')->where('id', $form->id)->update(['created_at'=>$issue->modify($from)]);
    $names[] = $by(['admin.domains.view'], $form);
}
DB::rollBack();
same(['Customer #'.$user->id, 'Customer #'.$user->id, null, null], $names, 'History names the customer only for a renewal that billing could not have made');
echo 'Early renewal queries: '.json_encode([$one, $many])."\n";
DB::table('domains_domains')->where('id', $extra->id)->update(['provider_expires_at'=>null]);
$requests()->assertSee(StaffTime::day($invoice->due_at->format('Y-m-d')));
DB::table('domains_domains')->where('id', $others[0]->id)->update(['observation'=>'not-encrypted']);
same($single, $closures([$bill->id, $invoiceIds[1], $invoice->id]), 'A missing expiry or unreadable observation affects only its own invoice');
$requests()->searchTable($others[0]->domain)->assertSee($dueDay)->assertDontSee(StaffTime::at($close));
auth()->setUser($user);
same($one, $many, 'More early renewals add no queries to the requests list or the alert count');

DB::beginTransaction();
ExtensionHelper::addPayment($bill->id, null, '1.00');
same(null, $payment()['early_close_at'], 'A part payment prevents early closure');
same([], $closures([$bill->id]), 'A part payment removes the list deadline');
same($shown->renewalDue, $strip($ownerPage())['due']['date'], 'The due day returns when early cancellation no longer applies');
$staffPage(ViewOperation::class, $op->id)->assertSee($dueDay)->assertDontSee(StaffTime::at($close));
same([0, 1], $dates(), 'After partial payment the staff domain shows only the due date, once');
DB::rollBack();
ExtensionHelper::addProcessingPayment($bill, null, $bill->total, '0.00', 'early-renewal-processing');
same([null, null], [$payment(), $ownerPage()->invoiceLink['pay_by'] ?? null], 'No payment request while a payment is processing');
same([], $closures([$bill->id]), 'Processing payments have no list deadline');
same([false, false], [str_contains($reason(), $dueDay), str_contains($reason(), StaffTime::at($close))], 'A payment on its way leaves the request no day to pay by');
$staffPage(ViewOperation::class, $op->id)->assertSee('Payment processing')->assertDontSee($dueDay);
same([0, 0], $dates(), 'The staff domain gives no day to pay by either');
$bill->transactions()->sole()->update(['status'=>'failed']);
same($single, $closures([$bill->id]), 'The deadline returns after a decline');
$checkReminder();
$declined = $ownerPage();
$failure = DomainPage::payNotice($declined, DomainPage::sheet($declined));
same(['warn', 'pay', false], [$failure['tone'], $failure['action']['key'], isset($strip($declined)['due'])],
    'After a decline the early invoice still offers another try with just one deadline');
$reuse = $preview();
same($reuse['change']['early_close_at'], $payment()['early_close_at'], 'After a decline the unpaid deadline applies again');
$cycles->closeEarlyUnpaid($domain->id);
same('waiting', $op->fresh()->state, 'The sweep cannot close the invoice yet');
$ref = bin2hex(random_bytes(32));
DB::table($op->getTable())->where('id', $op->id)->update(['created_at'=>$start->modify('+1 hour')]);
same('billing_changed', $kind->submit($user, $user->id, $domain->id, $ref, $reuse['token'])['reason'],
    'A different closing time requires approval even if the invoice is still payable');
DB::table($op->getTable())->where('id', $op->id)->update(['created_at'=>$start]);
$clock->instant = $close;
same(null, $reminder()['invoice'], 'A required expiry notice stops asking for payment once the sweep can close the invoice');
DB::beginTransaction();
$bill->transactions()->delete();
$past = $ownerPage();
same([false, false, true, [0, 0]], [str_contains(DomainPage::payNotice($past, DomainPage::sheet($past))['text'], $past->invoiceLink['closes']),
    str_contains($reason(), StaffTime::at($close)), $past->invoiceLink['action'] === 'pay', $dates()], 'Until the sweep runs no page names a time that has passed, and the invoice can still be paid');
DB::rollBack();
$ref = bin2hex(random_bytes(32));
same('invoice_review', $kind->submit($user, $user->id, $domain->id, $ref, $reuse['token'])['reason'], 'The approval expires when the invoice can close');
same([$op->invoice_id,$close->getTimestamp()], [$reuse['change']['invoice_id'],$reuse['change']['early_close_at']],
    'Reuse has only one second left before the sweep can close the existing invoice');
same(['invoice_review','no_request'], [$preview()['reason'],$kind->status($user, $user->id, $domain->id, $ref)['reason']],
    'An immediately closable invoice cannot be confirmed');
$cycles->closeEarlyUnpaid($domain->id);
same(null, $payment(), 'No deadline after cancellation');
same('rejected', $op->fresh()->state, 'The actual sweep closes it at the displayed instant');
// Only money that arrived can be returned, so an unpaid closure has no refund row and no retry. Late money brings both.
$refunder = staffUser(['admin.domains.view', Staff::COSTS, StaffOperationReview::permission('credit')]);
$refund = static function () use ($op, $refunder, $user): array {
    nextRequest();
    $page = Livewire::actingAs($refunder)->test(ViewOperation::class, ['record'=>$op->id])->assertSuccessful();
    $facts = RequestFacts::for($op->fresh());
    $shown = [array_key_exists('refund', $facts), $facts['refund_fix'] ?? null, $page->instance()->getAction('credit', false)?->isVisible() ?? false];
    auth()->setUser($user);
    return $shown;
};
same([false, null, false], $refund(), 'A renewal that closed unpaid has nothing to return');
DB::beginTransaction();
$late = $bill->transactions()->create(['amount'=>$bill->total, 'fee'=>'0.00', 'status'=>'succeeded', 'transaction_id'=>'late-early-renewal']);
same([true, 'credit', true], $refund(), 'Money that arrived after the closure keeps its refund row and retry');
DB::table('invoice_transactions')->where('id', $late->id)->update(['status'=>'processing']);
same([true, 'credit', true], $refund(), 'So does a payment still in progress');
DB::table('invoice_transactions')->where('id', $late->id)->update(['status'=>'failed']);
same([false, null, false], $refund(), 'A declined payment brought no money');
DB::rollBack();

$previewNear = static fn() => $kind->preview($user, $user->id, $near->id, ['years'=>1]);
$submitNear = static fn($p) => $kind->submit($user, $user->id, $near->id, bin2hex(random_bytes(32)), $p['token']);
$clock->instant = new DateTimeImmutable('2027-09-19T23:59:59Z');
$before = $previewNear();
same(['2027-09-27',strtotime('2027-09-26T23:59:59Z')], [$before['change']['regular_issue'],$before['change']['early_close_at']],
    'The week can end one second before regular issue');
$ordered = $clock->now()->modify('+1 second');
Carbon::setTestNow($clock->now());
$cross = true;
Invoice::created(static function () use ($clock, $ordered, &$cross): void {
    if (!$cross) { return; }
    $cross = false;
    $clock->instant = $ordered;
    Carbon::setTestNow($ordered);
});
$invoices = Invoice::count();
$ref = bin2hex(random_bytes(32));
$during = $kind->submit($user, $user->id, $near->id, $ref, $before['token']);
same([false,'billing_changed',$invoices,'no_request'], [$cross,$during['reason'] ?? null,Invoice::count(),
    $kind->status($user, $user->id, $near->id, $ref)['reason'] ?? null],
    'Midnight between the locked check and saving the order rolls back the invoice and its receipt');
$at = $previewNear();
same(null, $at['change']['early_close_at'], 'No early close when the week ends on the regular issue day');
same('billing_changed', $submitNear($before)['reason'], 'Losing early closure changes the promise before approval');
same(0, $near->operations()->where('action','renew')->count(), 'A changed closure creates no renewal');
$issued = $submitNear($at);
same('confirmed', $issued['state'], 'The customer can approve the invoice without early closure');
$later = $near->operations()->findOrFail($issued['operation_id']);
same($ordered->getTimestamp(), $later->created_at->getTimestamp(), 'The saved order sets the start of the week');
$ordinary = Reads::renewalPayment($later->invoice_id, $user->id);
same([], $closures([$bill->id, $later->invoice_id]), 'Cancelled and ordinary invoices have no early deadline');
same(null, $ordinary['early_close_at'] ?? null, 'No early deadline when the closing week reaches regular issue');
expect($ordinary['last_payment'] > $ordered->modify('+7 days')->getTimestamp(), 'The regular payment window stays open');
$clock->instant = $ordered->modify('+7 days');
$cycles->closeEarlyUnpaid($near->id);
same('waiting', $later->fresh()->state, 'The sweep leaves the week-old invoice open on the regular issue day');
ExtensionHelper::addPayment($later->invoice_id, null, $later->amount);
same(null, Reads::renewalPayment($later->invoice_id, $user->id), 'A paid renewal has no payment request');
$nativeSuccessful = true;
echo "Checked early renewal passed.\n";
