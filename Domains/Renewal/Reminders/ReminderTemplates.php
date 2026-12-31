<?php
// Adapted from Enom 444f31c Services/{Reminders,TransferNotifications}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use App\Enums\NotificationEnabledStatus;
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\{DB,Schema};
/** Notification templates. A new install gets them all; an upgrade renews only texts nobody edited. */
final class ReminderTemplates
{
    private const EXPIRY=['domains_domain_expiring','domains_domain_expired'];
    private const TEXTS=['subject','body','in_app_title','in_app_body'];
    /** SHA-256 of each text an earlier release installed in that field. An upgrade replaces a stored text only when it is one of
     * its own, so a text staff wrote or moved to another field stays. When you change a released default, add the hash of the old one: fingerprint(). */
    private const EARLIER=[
        'domains_contact_verify.body'=>[
            '2bc91d2e755e53b2ef8d0b835addb705ef09ec29a9f5162e1e48ab726dc5b4ed',
            '62817e7d6beb7c651d7b12faae903f81691ac17d09944bf7457340725c4143ec',
            'f8c7985a48cd8c7f866d5802144c9bbc207942739e8d5ad5595e1ca6a298109d',
        ],
        'domains_contact_suspended.subject'=>['3eaa956fedbfc94c4b6fb856deaacf989c7d80e74db7501def2e0395c7be5183'],
        'domains_contact_suspended.body'=>[
            '0fafeeae92bf8e574409980f49378bd9b1e52baa6977af9f055e6544e76974a4',
            '484643070a092e70544b57051f1322bae5299783ba0a4dadb8b6581ddf1a635f',
            '22ef3ad0dd9017cb91e429e3849b6dfb3a5564af70ddfb8d2b9fa7e73437cde5',
        ],
        'domains_domain_expiring.body'=>[
            'f7dd6aa3a2793e4d929f44748a94b07f6f7eda446d4f1aeeea3086a776f880a5',
            'd89cd78dc198428aebf39e843c92a31c2b1d408952d7b35044c6a1b5499a6c38',
            '14f47cd123e1e84f8f2b2bbe849bf2be8c84f1a6f4c8c3d67fc1e434049f1fbe',
            '1bd01efa5c605bde9de9ef31a54db8d51dac88d05b73058870c4e9861110b1a4',
            '83426cbe00c75c033be6907c8bad9e63449cb0b4dbcde903d2b515a906e4c59a',
            'b351062c6010c00de3e10027be526acf833241eb2aff5bb7164e7f616942134d',
            '3c7931d71393a85d5d88a1ca348805492e6b84e2c0f145252f72b4217193b215',
            'f53b4e8661d91f3cda7f80d83172e2c0f26e6272a735ec21e2b8f272067477f5',
            '027311da46b59d4cd293a4b1e5e234364288cf5a95e8fa60492f0d4e476a2fdb',
        ],
        'domains_domain_expiring.in_app_body'=>[
            '51fb40d1526bef22913d359f2df6af184d11cae335de36e8b08d5e67080d532d',
            '61087c27d5f6e5ba5591244e6d3ef3545f7f9460f1c0d65229eb454ebbcdfe6e',
            'c6b6805b6777e1bc9ef39922ca15a6cd9872758562bf270a69d4116d75baae1f',
            '3a501465fefdb4c9ed34c8983a9f6033215e95245b9b214e41d119d14badcbc4',
            '8562c84f1143da3791af35bb64f54ae3f7bb43173e68e1fd78c6d72016367987',
            'b4258f38d5e4021107e8cc15bf89982212565160c800ce301e106068c0f1970c',
        ],
        'domains_domain_expired.subject'=>['df04086995d4680ae7a0fce3ee3d8eafcd904409e4b9584e78e9ea5b028f7d3e'],
        'domains_domain_expired.body'=>[
            '657d66e6a563f8f5675aac24bb4e849489f946c32eed365e69596a00f3ef57b7',
            '06f7c89f486630c0015e2bfba19838f6dfe5595f5a0f8dc2998c0e56f4a9250e',
            '6eee1f658c40449b8b7bae8aab8eeca55f410bede8f8ac83123cb7bde208d247',
        ],
        'domains_domain_expired.in_app_body'=>['88ec42e655842a903f2cde797c8b2d0d7d6d36c75aebb4160d3db89861669367'],
        'domains_transfer_code_paid.body'=>['a7712ee1a8c051a2ea37eda9c739e307a47ca4a1e9cc1641ca7447b9869f8b50'],
        'domains_transfer_code_reminder.subject'=>['0295b2c4e073a31e585683e2f7f4e67049965921c968bef75a65efe8ce4f12c3'],
        'domains_transfer_code_reminder.body'=>['c3c1e759dc12d58e6a7c405acff586325d1a54f0c24df7a7ecd4cf27fcfccbaf'],
        'domains_credit_removed.subject'=>['3036879e4f7341bd4fc9ba5d538c414643be6d9244ef06c09d5aa2b4f55a028d'],
        'domains_credit_removed.body'=>['8e27c8ee2289b25e12e60391dd7bbf40b6a2441be7e31de73c1dee6f23d9a80d'],
        'domains_credit_removed.in_app_body'=>['4c36a443bfadef31fa24d40d0f28835b9c08b4ba2d3626d03448b589cbb5a9d9'],
        'domains_dispute_credit_applied.subject'=>['bd91b022590c8c9abba155e81f3c50e5165040c680e1127d1c184101e2011930'],
        'domains_dispute_credit_applied.body'=>['45a3a31150ff0f67700e0395a11d7289c0d98676d2734f135f4cad57a152a0b9'],
        'domains_dispute_credit_applied.in_app_title'=>['43131480d5c9928908e26ab9c74e6bf920e1b9607403ada5cfeb34f339d41f67'],
        'domains_domain_order_refunded.subject'=>['c21b25de187af79d34013ec2511e85019b1abb9fdc8aa78abc6982e7bd1ccbf8'],
        'domains_domain_order_refunded.body'=>[
            'c4d0fbd827934a444bf8076c86e381e6fd450b0e8fe0c51fcd776eb9b4b53720',
            '7ccf59bd950dd392dba4dbbaa67c8873c6be41522b674495188440aa10885d96',
        ],
        'domains_domain_departed.subject'=>['7f16507b156bb55f5b929294b9aa210d2d6f51943e6fbe2c9ccf3be7e6ad6417'],
        'domains_domain_departed.body'=>[
            '65a4ce12e83c91691ca11ebba9734631e98a144ff084f0302541ab2f981ccf21',
            'df256cb819585df2276312830169a9c27aee4a135e9b7dbd974148ab664b7cb3',
        ],
        'domains_domain_departed.in_app_title'=>['7f16507b156bb55f5b929294b9aa210d2d6f51943e6fbe2c9ccf3be7e6ad6417'],
    ];
    private const RENEW='To renew it, go to the domain page or open a ticket.';
    // A free transfer had no payment to return.
    private const RETURNED="If we don't get the code by then, we'll cancel the transfer{{ (\$complimentary ?? false) ? '' : ' and return your payment' }}.";
    /** The admin form may save the same text with other line ends or outer space. */
    public static function fingerprint(string $text):string { return hash('sha256',trim(str_replace("\r\n","\n",$text))); }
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
                foreach(self::TEXTS as $field){
                    if(in_array(self::fingerprint((string)$stored->$field),self::EARLIER["$key.$field"]??[],true)){$stored->$field=$template[$field];}
                }
                $stored->save();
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
        $open='Open the link in the latest verification email{{ $address ? \' sent to \'.$address : \'\' }}.';
        $find=<<<'BLADE'


@if($verification_subject)Its subject is "{{ $verification_subject }}". @endif Can't find it? Check spam{!! $support_url ? ', or [contact support]('.e($support_url).')' : '' !!}.
BLADE;
        $find.="\n\n".$button('domain_url','View domain');
        $code="Ask your current registrar for the code, also called EPP code.\n\n".$button('domain_url','Enter auth code')."\n\n".self::RETURNED;
        $paid="@if(\$renewal['card'])We're refunding {{ \$renewal['card'] }} to your original payment method.@if(\$renewal['credit']) We added {{ \$renewal['credit'] }} to your account credit.@endif @elseif(\$renewal['credit'])"
            ."The {{ \$renewal['amount'] }} you paid is now account credit.@endif ";
        // True in every state without invoice or auto-renew facts, so it names neither.
        $plain=static fn(string $line,string $end=''):string=>'@elseif($renewal_held ?? false)'.$line.'Auto-renew is paused. Open a ticket to check your renewal.'.$end.'@elseif($plain ?? false)'.$line."This domain hasn't been renewed yet. ".self::RENEW.$end;
        // The day to pay by is the due date, or the last moment a payment still renews the domain once that has passed or a payment failed.
        $late='($payment_failed ?? false) || $overdue';
        $payBy='{{ ('.$late.') && ($last_payment ?? false) ? $last_payment : $due }}';
        $term="{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}";
        return [
            'domains_contact_verify'=>$contact+['name'=>'Contact email verification','subject'=>'Verify the contact email for {{ $domain }} before {{ $deadline }}',
                'body'=>"# Verify the contact email for {{ \$domain }} before {{ \$deadline }}\n\n".$open.' Otherwise the domain will be suspended, and any website or email on it stops.'.$find],
            'domains_contact_suspended'=>$contact+['name'=>'Domain suspended for contact verification','subject'=>'Domain suspended: {{ $domain }}',
                'body'=>"# Domain suspended: {{ \$domain }}\n\nThis domain is suspended because the contact email isn't verified, so any website or email on it is off. ".$open.$find],
            // ICANN requires both expiry notices, so customers can't turn off their email.
            'domains_domain_expiring'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expiring soon','subject'=>'{{ $domain }} expires on {{ $expires }}',
                'in_app_title'=>'{{ $domain }} expires in {{ $days }} {{ $days === 1 ? \'day\' : \'days\' }}',
                'in_app_body'=>'@if($invoice)@if($payment_failed ?? false)Payment failed. @endif@if($early_close ?? false) Pay {{ $amount }} before {{ $early_close }} to renew early.@elseif($card_problem ?? false){{ $card_problem }} Pay {{ $amount }} with another card by {{ $charge_day ?? $retry_at }}.@elseif($charge_day ?? false)Auto Pay will charge {{ $card_name ?? \'your card\' }} on {{ $charge_day }}.@elseif($retry_at ?? false)Auto Pay will try again on {{ $retry_at }}. You can pay {{ $amount }} now with another card.@else'.' Pay {{ $amount }} by '.$payBy.'.@endif@elseif($invoice_on)We’ll send the renewal invoice on {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.'.$plain('').'@else Auto-renew is off. To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif@endif',
                'body'=>"# {{ \$domain }} expires on {{ str_replace(' ', \"\\u{a0}\", \$expires) }}\n\n@if(\$invoice)\n@if(\$payment_failed ?? false)\nPayment failed.\n@endif\n@if(\$early_close ?? false)\nPay {{ \$amount }} before **{{ \$early_close }}** to renew early.\n@elseif(\$card_problem ?? false)\n{{ \$card_problem }} Pay {{ \$amount }} with another card by **{{ \$charge_day ?? \$retry_at }}**.\n@elseif(\$charge_day ?? false)\nAuto Pay will charge {{ \$card_name ?? 'your card' }} {{ \$amount }} on {{ \$charge_day }} to renew it for $term.\n@elseif(\$retry_at ?? false)\nAuto Pay will try again on {{ \$retry_at }}. You can pay {{ \$amount }} now with another card.\n@else\nPay {{ \$amount }} by **$payBy** to @if($late)keep {{ \$domain }}.@else renew it for $term.@endif\n@endif\n\n@if(!empty(\$charge_day) && empty(\$card_problem))\n".$button('invoice_url','View invoice')."\n@else\n".$button('invoice_url','Pay')."\n@endif\n@elseif(\$invoice_on)\nWe'll send the renewal invoice on {{ \$invoice_on }}.\n@elseif(\$complimentary)\nThis domain has complimentary pricing. Contact support to confirm its renewal.\n\n".$button('domain_url','View domain')."\n".$plain("\n","\n\n".$button('domain_url','View domain')."\n")."@else\nAuto-renew is off. To keep this domain,@if(\$can_turn_on) renew it or turn on Auto-renew.@else contact support before then.@endif\n\n".$button('domain_url','View domain')."\n@endif"]),
            'domains_domain_expired'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expired','subject'=>'{{ $domain }} expired on {{ $expires }}',
                'in_app_title'=>'{{ $domain }} has expired','in_app_body'=>self::RENEW,
                'body'=>"# {{ \$domain }} expired on {{ \$expires }}\n\nYour website and email may stop working. You may still be able to renew the domain: go to its page or open a ticket.\n\n".$button('domain_url','View domain')]),
            'domains_transfer_code_paid'=>$transfer+['name'=>'Transfer needs an auth code','subject'=>'Enter the auth code for {{ $domain }}',
                'body'=>"# Enter the auth code for {{ \$domain }}\n\nWe need it by **{{ \$deadline }}** to transfer the domain. ".$code],
            'domains_transfer_code_reminder'=>$transfer+['name'=>'Auth code deadline reminder','subject'=>'Auth code still needed: {{ $domain }}',
                'body'=>"# Auth code still needed: {{ \$domain }}\n\nEnter it by **{{ \$deadline }}**. ".$code],
            'domains_credit_removed'=>array_replace($common,['name'=>'Account credit removed','subject'=>'{{ $amount }} removed from account credit',
                'mail_enabled'=>'force','in_app_enabled'=>'force','in_app_title'=>'{{ $amount }} removed from account credit',
                'in_app_body'=>'Your bank reversed your payment on {{ $invoice_name ?? $invoice_number }} after a dispute.',
                'in_app_url'=>'{{ $support_url }}',
                'body'=>"# {{ \$amount }} removed from account credit\n\nYour bank reversed your payment on {{ \$invoice_name ?? \$invoice_number }} after a dispute.\n\n@if(\$support_url)".$button('support_url','{{ $support_label ?? \'Contact support\' }}')."@endif"]),
            'domains_dispute_credit_applied'=>array_replace($common,['name'=>'Account credit applied to dispute invoice','subject'=>'{{ $amount }} credit applied to {{ $bill_number }}',
                'mail_enabled'=>'force','in_app_enabled'=>'force','in_app_title'=>'{{ $amount }} credit applied',
                'in_app_body'=>'We applied your returned account credit to {{ $bill_number }} after a bank dispute.',
                'in_app_url'=>'{{ $support_url }}',
                'body'=>"# {{ \$amount }} credit applied to {{ \$bill_number }}\n\n@if(\$bill_due ?? false)Pay the remaining **{{ \$bill_due }}** by **{{ \$bill_by }}**.@elseif(\$bill_paid ?? false)Nothing is left to pay.@else The invoice shows what is left to pay.@endif This invoice replaces the payment your bank reversed.\n\n@isset(\$bill_url)".$button('bill_url','{{ $bill_due ? \'Pay\' : \'View invoice\' }}')."@endisset"]),
            'domains_domain_order_refunded'=>array_replace($common,['name'=>'Domain order credited','subject'=>'{{ ucfirst($action) }} cancelled: {{ $domain }}',
                'mail_enabled'=>'force','in_app_title'=>'{{ $amount }} added to your account credit',
                'in_app_body'=>'Your {{ $action }} of {{ $domain }} was cancelled.',
                'body'=>"# {{ ucfirst(\$action) }} cancelled: {{ \$domain }}\n\nWe added {{ \$amount }} to your account credit.@if(\$action === 'renewal') You may still be able to renew the domain.@endif\n\n\n".$button('domain_url','View domain')]),
            // Sent once after staff confirm a departure (mocks 08, 08b, 08c). The subject and title follow the reason.
            'domains_domain_departed'=>array_replace($common,['name'=>'Domain transferred away','subject'=>'{{ $deleted ? \'Domain deleted\' : \'Domain transferred away\' }}: {{ $domain }}',
                'mail_enabled'=>'force','in_app_enabled'=>'never','in_app_title'=>'{{ $deleted ? \'Domain deleted\' : \'Domain transferred away\' }}: {{ $domain }}',
                'in_app_body'=>'It is no longer registered with {{ $company ?: \'us\' }}.','edit_preference_message'=>'Domain departure notices',
                'body'=>"# {{ \$deleted ? 'Domain deleted' : 'Domain transferred away' }}: {{ \$domain }}\n\n"
                    ."{{ \$deleted ? 'It was deleted' : (\$same_registrar ? 'It moved to another account at the same registrar' : 'It moved to another registrar') }} on {{ \$date }}. {{ \$deleted ? \"If you didn't expect this\" : \"If you didn't move it\" }}, @if(\$support_url)[contact support]({{ \$support_url }}).@else contact support.@endif\n\n\n"
                    ."@if(\$dns === 'registrar')\nWe no longer run its DNS. If your website or email is down, set up DNS at your new provider.\n\n@endif\n\n"
                    ."@foreach(\$renewals as \$renewal) {{ ucfirst(\$renewal['name'] ?? \$renewal['invoice']) }}@if(\$renewal['credited']) is cancelled. ".$paid."@else for {{ \$renewal['amount'] }} is cancelled.@endif @endforeach\n\n\n"
                    ."@if(\$deleted)You may be able to register it again.\n\n".$button('domain_url','View domain')."\n@endif"]),
        ];
    }
}
