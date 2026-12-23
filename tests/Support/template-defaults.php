<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reminder-defaults.php';

// Exact defaults shipped before the glossary wording, per template and field, oldest first.
function priorReminderDefaults(): array
{
$prior=array (
  'domains_domain_expiring' =>
  array (
    'in_app_body' =>
    array (
      0 => '@if($invoice)@if($overdue)Your renewal invoice is overdue. Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.@else Renewal is turned off. To keep this domain, contact support before it expires.@endif',
    ),
    'body' =>
    array (
      0 => '# {{ $domain }} expires on {{ $expires }}

@if($invoice)
@if($overdue)
Your renewal invoice for **{{ $years }} {{ $years === 1 ? \'year\' : \'years\' }}** ({{ $amount }}) was due on **{{ $due }}**. Contact support to check whether this domain can still be renewed.

<div class="action"><a class="button button-blue" href="{{ $invoice_url }}">View invoice</a></div>
@else
Your renewal invoice is ready for **{{ $years }} {{ $years === 1 ? \'year\' : \'years\' }}** ({{ $amount }}). Pay it by **{{ $due }}** and we\'ll renew the domain for you.

<div class="action"><a class="button button-blue" href="{{ $invoice_url }}">Pay invoice</a></div>
@endif
@elseif($invoice_on)
Your renewal invoice is scheduled for **{{ $invoice_on }}**. Pay it by the due date and we\'ll renew the domain for you.
@elseif($complimentary)
This domain has complimentary pricing. Contact support to confirm its renewal.

<div class="action"><a class="button button-blue" href="{{ $domain_url }}">View domain</a></div>
@else
Renewal is turned off. To keep this domain, contact support before **{{ $expires }}**. After it expires, websites and email that use it may stop working.

<div class="action"><a class="button button-blue" href="{{ $domain_url }}">View domain</a></div>
@endif',
    ),
  ),
  'domains_transfer_code_paid' =>
  array (
    'name' =>
    array (
      0 => 'Paid transfer needs a code',
    ),
    'subject' =>
    array (
      0 => 'Enter the transfer code for {{ $domain }}',
    ),
    'in_app_title' =>
    array (
      0 => 'Enter the transfer code for {{ $domain }}',
    ),
    'edit_preference_message' =>
    array (
      0 => 'Transfer code reminders',
    ),
    'body' =>
    array (
      0 => 'Thanks for your payment. To move {{ $domain }} to us, enter its transfer code (also called an auth code). Your current registrar gives you this code. We\'ll check the transfer once we have it.

Enter it by **{{ $deadline }}**.

<div class="action"><a class="button button-blue" href="{{ $domain_url }}">Enter transfer code</a></div>

If we don\'t have it by then, we\'ll cancel the transfer and add {{ $amount }} to your account credit.',
    ),
  ),
  'domains_transfer_code_reminder' =>
  array (
    'name' =>
    array (
      0 => 'Transfer code deadline reminder',
    ),
    'subject' =>
    array (
      0 => 'Reminder: transfer code for {{ $domain }}',
    ),
    'in_app_title' =>
    array (
      0 => 'Enter the transfer code for {{ $domain }}',
    ),
    'edit_preference_message' =>
    array (
      0 => 'Transfer code reminders',
    ),
    'body' =>
    array (
      0 => 'We still need the transfer code for {{ $domain }}. Enter it by **{{ $deadline }}**.

<div class="action"><a class="button button-blue" href="{{ $domain_url }}">Enter transfer code</a></div>

If we don\'t have it by then, we\'ll cancel the transfer and add {{ $amount }} to your account credit.',
    ),
  ),
);
foreach(previousReminderDefaults() as $field=>$value){array_unshift($prior['domains_domain_expiring'][$field],$value);}
// The Auto-renew wording, before the overdue invoice read past due.
$prior['domains_domain_expiring']['in_app_body'][]='@if($invoice)@if($overdue)Your renewal invoice is overdue. Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.@else Auto-renew is off. To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif@endif';
// The wording before the plain notice and the line that says how to renew.
$prior['domains_domain_expired']=['in_app_body'=>['Contact support to check whether this domain can still be renewed.'],
    'body'=>["# {{ \$domain }} expired on {{ \$expires }}\n\nWebsites and email that use this domain may stop working. Contact support to check whether it can still be renewed.\n\n".'<div class="action"><a class="button button-blue" href="{{ $domain_url }}">View domain</a></div>']];
$prior['domains_domain_expiring']['in_app_body'][]=str_replace('Your renewal invoice is overdue.','Your renewal invoice was due {{ $due }} and is past due.',end($prior['domains_domain_expiring']['in_app_body']));
// The bodies below are stored as they shipped, so a later wording cannot change what an upgrade recognises.
// The return at the code deadline: all account credit, then the original payment method where possible, then no amount.
foreach(['domains_transfer_code_paid'=>"Thanks for your payment. To move {{ \$domain }} to us, enter its auth code (also called EPP code). Your current registrar gives you this code. We'll check the transfer once we have it.\n\n",
    'domains_transfer_code_reminder'=>'We still need the auth code for {{ $domain }}. '] as $key=>$intro){
    foreach(["have it by then, we'll cancel the transfer and add {{ \$amount }} to your account credit.","have it by then, we'll cancel the transfer and return {{ \$amount }} to your original payment method where we can, otherwise as account credit.",
        "get the code by then, we'll cancel the transfer and return your payment."] as $return){
        $prior[$key]['body'][]=$intro."Enter it by **{{ \$deadline }}**.\n\n".'<div class="action"><a class="button button-blue" href="{{ $domain_url }}">Enter auth code</a></div>'."\n\nIf we don't ".$return;
    }
}
// A departed renewal's payment, all account credit.
$prior['domains_domain_departed']['body']=[<<<'BODY'
# {{ $domain }} {{ $deleted ? 'deleted at the registry' : 'transferred away' }}

{{ $domain }} {{ $deleted ? 'was deleted at the registry' : ($same_registrar ? 'moved to another account at the same registrar' : 'moved to another registrar') }} on {{ $date }}, so it is no longer registered with {{ $company ?: 'us' }}.

What changed:

<table class="domains-changes">
@foreach($renewals as $renewal)
<tr><td>Renewal</td><td>@if($renewal['credited'])Invoice #{{ $renewal['invoice'] }} is cancelled. We hadn't renewed yet, so the {{ $renewal['amount'] }} you paid is now account credit.@else Invoice #{{ $renewal['invoice'] }} for {{ $renewal['amount'] }} is cancelled. You don't need to pay it.@endif</td></tr>
@endforeach
<tr><td>Service</td><td>Cancelled. We no longer renew this domain.</td></tr>
@if($dns === 'registrar')
<tr><td>DNS</td><td>This domain used our registrar's DNS. Its records stopped working when the transfer completed. If you haven't already, set up DNS at your new host.</td></tr>
@endif
</table>

{{ $deleted ? 'You can register it again from your domain page.' : 'You can transfer it back to '.($company ?: 'us').' any time from your domain page.' }}

@if($deleted)If you didn't expect this,@else If you didn't move this domain,@endif @if($support_url)[contact support]({{ $support_url }}).@else contact support.@endif

<div class="action"><a class="button button-blue" href="{{ $domain_url }}">View domain</a></div>

<p class="domains-why">@if($company){{ $company }}. You get this email because {{ $domain }} was on your {{ $company }} account.@else You get this email because {{ $domain }} was on your account.@endif</p>
BODY];
return $prior;
}
