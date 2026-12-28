<?php
// Adapted from Enom 444f31c Services/{Reminders,TransferNotifications}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use App\Enums\NotificationEnabledStatus;
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment;
/** Notification templates a new install gets. Staff edits stay as they are. */
final class ReminderTemplates
{
    private const EXPIRY=['domains_domain_expiring','domains_domain_expired'];
    // The stock text of earlier versions. A field that still has one was never edited, so it gets the current text. When a text
    // below changes, add the one it replaces (tests/reminder-templates-test.php).
    private const PREVIOUS = [
        'domains_contact_verify'=>['body'=>['2bc91d2e755e53b2ef8d0b835addb705ef09ec29a9f5162e1e48ab726dc5b4ed']],
        'domains_contact_suspended'=>['body'=>['0fafeeae92bf8e574409980f49378bd9b1e52baa6977af9f055e6544e76974a4']],
        'domains_domain_expiring'=>[
            'body'=>['f7dd6aa3a2793e4d929f44748a94b07f6f7eda446d4f1aeeea3086a776f880a5','14f47cd123e1e84f8f2b2bbe849bf2be8c84f1a6f4c8c3d67fc1e434049f1fbe'],
            'in_app_body'=>['51fb40d1526bef22913d359f2df6af184d11cae335de36e8b08d5e67080d532d','c6b6805b6777e1bc9ef39922ca15a6cd9872758562bf270a69d4116d75baae1f'],
        ],
    ];
    private const RENEW='Check or renew it on the domain page, or open a ticket.';
    // A free transfer had no payment to thank for or return.
    private const THANKS="{{ (\$complimentary ?? false) ? '' : 'Thanks for your payment. ' }}";
    private const RETURNED="If we don't get the code by then, we'll cancel the transfer{{ (\$complimentary ?? false) ? '' : ' and return your payment' }}.";
    public static function ensure():void
    {
        $columns=array_flip(Schema::getColumnListing('notification_templates'));
        DB::transaction(function()use($columns):void {
            foreach(self::definitions() as $key=>$template){
                $stored=NotificationTemplate::where('key',$key)->lockForUpdate()->first();
                if(!$stored){
                    (new NotificationTemplate)->forceFill(array_intersect_key(['key'=>$key,...$template],$columns))->save();
                    continue;
                }
                foreach (self::PREVIOUS[$key] ?? [] as $field=>$hashes) {
                    if (in_array(hash('sha256',(string)$stored->$field),$hashes,true)) { $stored->update([$field=>$template[$field]]); }
                }
                // Staff can save these as the customer's choice, but ICANN requires both expiry emails.
                if(in_array($key,self::EXPIRY,true)&&$stored->mail_enabled===NotificationEnabledStatus::ChoiceOn){$stored->update(['mail_enabled'=>NotificationEnabledStatus::Force]);}
            }
        });
    }
    public static function definitions():array
    {
        $button=static fn(string $url,string $label):string=>'<div class="action"><a class="button button-blue" href="{{ $'.$url.' }}">'.$label.'</a></div>';
        $common=['enabled'=>true,'mail_enabled'=>'choice_on','in_app_enabled'=>'choice_on','in_app_url'=>'{{ $domain_url }}',
            'edit_preference_message'=>'Domain renewal reminders'];
        $transfer=['enabled'=>true,'mail_enabled'=>'force','in_app_enabled'=>'never','in_app_url'=>'{{ $domain_url }}',
            'in_app_title'=>'Enter the auth code for {{ $domain }}','in_app_body'=>'Enter it by {{ $deadline }}.',
            'edit_preference_message'=>'Auth code reminders'];
        $contact=['enabled'=>true,'mail_enabled'=>'force','in_app_enabled'=>'never','in_app_url'=>'{{ $domain_url }}',
            'in_app_title'=>'Verify the contact email for {{ $domain }}','in_app_body'=>'Follow the link in your latest verification email.',
            'edit_preference_message'=>'Contact email verification'];
        $find=<<<'BLADE'


@if($verification_subject)Look for **{{ $verification_subject }}**@if($address) in {{ $address }}@endif. @elseif($address)Check {{ $address }}. @endif Check spam too.@if($verification_subject) One message may cover several domains.@endif

@if($support_url)If you can’t find the message, <a href="{{ $support_url }}">contact support</a>.@endif
BLADE;
        $find.="\n\n".$button('domain_url','View domain');
        $cutoff="Enter it by **{{ \$deadline }}**.\n\n".$button('domain_url','Enter auth code')."\n\n".self::RETURNED;
        $paid="@if(\$renewal['card'])We hadn't renewed the domain, so we started a {{ \$renewal['card'] }} refund to your original payment method.@if(\$renewal['credit']) We added {{ \$renewal['credit'] }} to your account credit.@endif @elseif(\$renewal['credit'])"
            ."We hadn't renewed yet, so the {{ \$renewal['amount'] }} you paid is now account credit.@endif ";
        // True in every state without invoice or auto-renew facts, so it names neither. While renewal invoices are paused it says so.
        $plain=static fn(string $line,string $end=''):string=>'@elseif($plain ?? false)'.$line."@if(\$paused ?? false)Your domain hasn't been renewed yet. ".RenewalPayment::PAUSED." To renew now, visit the domain page or open a ticket.@else This domain hasn't been renewed yet. ".self::RENEW.'@endif'.$end;
        // The day to pay by is the due date, or the last moment a payment still renews the domain once that has passed or a payment failed.
        $late='($payment_failed ?? false) || $overdue';
        $payBy='{{ ('.$late.') && ($last_payment ?? false) ? $last_payment : $due }}';
        $term="{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}";
        return [
            'domains_contact_verify'=>$contact+['name'=>'Contact email verification','subject'=>'Verify the contact email for {{ $domain }} before {{ $deadline }}',
                'body'=>"# Verify the contact email for {{ \$domain }}\n\nFollow the link in your latest verification email before **{{ \$deadline }}**. Otherwise, your website and email will stop working.".$find],
            'domains_contact_suspended'=>$contact+['name'=>'Domain suspended for contact verification','subject'=>'{{ $domain }} is suspended',
                'body'=>"# Restore {{ \$domain }}\n\nFollow the link in your latest verification email. Your website and email are suspended.".$find],
            // ICANN requires both expiry notices, so customers can't turn off their email.
            'domains_domain_expiring'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expiring soon','subject'=>'{{ $domain }} expires on {{ $expires }}',
                'in_app_title'=>'{{ $domain }} expires in {{ $days }} {{ $days === 1 ? \'day\' : \'days\' }}',
                'in_app_body'=>'@if($invoice)@if($payment_failed ?? false)Payment failed. @endif@if($card_problem ?? false){{ $card_problem }} Pay {{ $amount }} with another card by {{ $charge_day ?? $retry_at }}.@elseif($charge_day ?? false)Auto Pay will charge {{ $card_name ?? \'your card\' }} on {{ $charge_day }}.@elseif($retry_at ?? false)Auto Pay will try again on {{ $retry_at }}. You can pay {{ $amount }} now with another card.@else'.' Pay {{ $amount }} by '.$payBy.'.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.'.$plain('').'@else Auto-renew is off. To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif@endif',
                'body'=>"# {{ \$domain }} expires on {{ str_replace(' ', \"\\u{a0}\", \$expires) }}\n\n@if(\$invoice)\n@if(\$payment_failed ?? false)\nPayment failed.\n@endif\n@if(\$card_problem ?? false)\n{{ \$card_problem }} Pay {{ \$amount }} with another card by **{{ \$charge_day ?? \$retry_at }}**.\n@elseif(\$charge_day ?? false)\nAuto Pay will charge {{ \$card_name ?? 'your card' }} {{ \$amount }} on **{{ \$charge_day }}** to renew it for $term.\n@elseif(\$retry_at ?? false)\nAuto Pay will try again on **{{ \$retry_at }}**. You can pay {{ \$amount }} now with another card.\n@else\nPay {{ \$amount }} by **$payBy** to @if($late)keep your website and email working.@else renew it for $term.@endif\n@endif\n\n@if(!empty(\$charge_day) && empty(\$card_problem))\n".$button('invoice_url','View invoice')."\n@else\n".$button('invoice_url','Pay')."\n@endif\n@elseif(\$invoice_on)\nYour renewal invoice is scheduled for **{{ \$invoice_on }}**. Pay it by the due date and we'll renew the domain for you.\n@elseif(\$complimentary)\nThis domain has complimentary pricing. Contact support to confirm its renewal.\n\n".$button('domain_url','View domain')."\n".$plain("\n","\n\n".$button('domain_url','View domain')."\n")."@else\nAuto-renew is off. To keep this domain,@if(\$can_turn_on) turn it on or renew it on the domain page.@else contact support before **{{ \$expires }}**.@endif After it expires, websites and email that use it may stop working.\n\n".$button('domain_url','View domain')."\n@endif"]),
            'domains_domain_expired'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expired','subject'=>'{{ $domain }} has expired',
                'in_app_title'=>'{{ $domain }} has expired','in_app_body'=>self::RENEW,
                'body'=>"# {{ \$domain }} expired on {{ \$expires }}\n\nWebsites and email that use this domain may stop working. ".self::RENEW."\n\n".$button('domain_url','View domain')]),
            'domains_transfer_code_paid'=>$transfer+['name'=>'Transfer needs an auth code','subject'=>'Enter the auth code for {{ $domain }}',
                'body'=>self::THANKS."To move {{ \$domain }} to us, enter its auth code (also called EPP code). Your current registrar gives you this code. We'll check the transfer once we have it.\n\n".$cutoff],
            'domains_transfer_code_reminder'=>$transfer+['name'=>'Auth code deadline reminder','subject'=>'Reminder: auth code for {{ $domain }}',
                'body'=>"We still need the auth code for {{ \$domain }}. ".$cutoff],
            'domains_credit_removed'=>array_replace($common,['name'=>'Account credit removed','subject'=>'Account credit removed after a bank dispute',
                'mail_enabled'=>'force','in_app_enabled'=>'force','in_app_title'=>'{{ $amount }} removed from account credit',
                'in_app_body'=>'Your bank reversed your payment on invoice #{{ $invoice_number }} after a dispute. If you have questions, contact support.',
                'in_app_url'=>'{{ $support_url }}',
                'body'=>"We removed {{ \$amount }} of account credit. Your bank reversed your payment on invoice #{{ \$invoice_number }} after a dispute. If you have questions, contact us{{ \$support_url ? ': '.\$support_url : '' }}."]),
            'domains_dispute_credit_applied'=>array_replace($common,['name'=>'Account credit applied to dispute invoice','subject'=>'Account credit applied to dispute invoice',
                'mail_enabled'=>'force','in_app_enabled'=>'force','in_app_title'=>'{{ $amount }} of account credit applied',
                'in_app_body'=>'We applied your returned account credit to {{ $bill_number }} after a bank dispute.',
                'in_app_url'=>'{{ $support_url }}',
                'body'=>'We applied {{ $amount }} of your returned account credit to {{ $bill_number }} after a bank dispute. Check the invoice for any remaining amount to pay.']),
            'domains_domain_order_refunded'=>array_replace($common,['name'=>'Domain order credited','subject'=>'Account credit for your {{ $action }} of {{ $domain }}',
                'mail_enabled'=>'force','in_app_title'=>'{{ $amount }} added to your account credit',
                'in_app_body'=>'Your {{ $action }} of {{ $domain }} was cancelled.',
                'body'=>"# Your {{ \$action }} of {{ \$domain }} was cancelled\n\nWe added **{{ \$amount }}** to your account credit. You can use this credit toward a future invoice.\n\n".$button('domain_url','View domain')]),
            // Sent once after staff confirm a departure (mocks 08, 08b, 08c). The subject and title follow the reason.
            'domains_domain_departed'=>array_replace($common,['name'=>'Domain transferred away','subject'=>'{{ $domain }} {{ $deleted ? \'deleted at the registry\' : \'transferred away\' }}',
                'mail_enabled'=>'force','in_app_enabled'=>'never','in_app_title'=>'{{ $domain }} {{ $deleted ? \'deleted at the registry\' : \'transferred away\' }}',
                'in_app_body'=>'It is no longer registered with {{ $company ?: \'us\' }}.','edit_preference_message'=>'Domain departure notices',
                'body'=>"# {{ \$domain }} {{ \$deleted ? 'deleted at the registry' : 'transferred away' }}\n\n"
                    ."{{ \$domain }} {{ \$deleted ? 'was deleted at the registry' : (\$same_registrar ? 'moved to another account at the same registrar' : 'moved to another registrar') }} on {{ \$date }}, so it is no longer registered with {{ \$company ?: 'us' }}.\n\n"
                    ."What changed:\n\n<table class=\"domains-changes\">\n"
                    ."@foreach(\$renewals as \$renewal)\n<tr><td>Renewal</td><td>@if(\$renewal['credited'])Invoice #{{ \$renewal['invoice'] }} is cancelled. ".$paid."@else Invoice #{{ \$renewal['invoice'] }} for {{ \$renewal['amount'] }} is cancelled. You don't need to pay it.@endif</td></tr>\n@endforeach\n"
                    ."<tr><td>Service</td><td>Cancelled. We no longer renew this domain.</td></tr>\n"
                    ."@if(\$dns === 'registrar')\n<tr><td>DNS</td><td>This domain used our registrar's DNS. Its records stopped working when the transfer completed. If you haven't already, set up DNS at your new host.</td></tr>\n"
                    ."@endif\n</table>\n\n"
                    ."{{ \$deleted ? 'You can register it again from your domain page.' : 'You can transfer it back to '.(\$company ?: 'us').' any time from your domain page.' }}\n\n"
                    ."@if(\$deleted)If you didn't expect this,@else If you didn't move this domain,@endif @if(\$support_url)[contact support]({{ \$support_url }}).@else contact support.@endif\n\n"
                    .$button('domain_url','View domain')."\n\n"
                    ."<p class=\"domains-why\">@if(\$company){{ \$company }}. You get this email because {{ \$domain }} was on your {{ \$company }} account.@else You get this email because {{ \$domain }} was on your account.@endif</p>"]),
        ];
    }
}
