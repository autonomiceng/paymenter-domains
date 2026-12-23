<?php
// Adapted from Enom 444f31c Services/{Reminders,TransferNotifications}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Reminders;
use App\Enums\NotificationEnabledStatus;
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\{DB,Schema};
/** Native template edits retain preferences; upgrades replace only exact previous defaults. */
final class ReminderTemplates
{
    // Wording that changed with the glossary: current terms, and the defaults shipped before them.
    private const SUPPORT_ONLY=['keep'=>'To keep this domain, contact support before it expires.','keepBody'=>'To keep this domain, contact support before **{{ $expires }}**.'];
    private const TERMS=['late'=>'Your renewal invoice is overdue.','lateBody'=>'was due on **{{ $due }}**.','code'=>'auth code','Code'=>'Auth code','paid'=>'Transfer needs an auth code','also'=>'auth code (also called EPP code)','off'=>'Auto-renew is off.',
        'keep'=>'To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif',
        'keepBody'=>'To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before **{{ $expires }}**.@endif'];
    private const V2=['late'=>'Your renewal invoice is overdue.','lateBody'=>'was due on **{{ $due }}**.','code'=>'transfer code','Code'=>'Transfer code','paid'=>'Paid transfer needs a code','also'=>'transfer code (also called an auth code)','off'=>'Renewal is turned off.']+self::SUPPORT_ONLY;
    private const V3=self::SUPPORT_ONLY+self::TERMS;
    private const CURRENT=['late'=>'Your renewal invoice was due {{ $due }} and is past due.','lateBody'=>'was due on **{{ $due }}** and is past due.']+self::TERMS;
    private const RENEW='Check or renew it on the domain page, or open a ticket.';
    // A free transfer had no payment to thank for or return.
    private const THANKS="{{ (\$complimentary ?? false) ? '' : 'Thanks for your payment. ' }}";
    private const RETURNED="If we don't get the code by then, we'll cancel the transfer{{ (\$complimentary ?? false) ? '' : ' and return your payment' }}.";
    private const PAID_ONLY=[self::THANKS=>'Thanks for your payment. ',self::RETURNED=>"If we don't get the code by then, we'll cancel the transfer and return your payment."];
    private const CHANGED=['domains_domain_expiring'=>['in_app_body','body'],'domains_transfer_code_paid'=>['name','subject','in_app_title','edit_preference_message','body'],
        'domains_transfer_code_reminder'=>['name','subject','in_app_title','edit_preference_message','body']];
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
                foreach(self::previousDefaults()[$key]??[] as $field=>$previous){
                    if(isset($columns[$field]) && in_array($stored->getAttribute($field),$previous,true)){$stored->setAttribute($field,$template[$field]);}
                }
                if($stored->isDirty()){$stored->save();}
            }
        });
    }
    private static function previousDefaults():array
    {
        $button=static fn(string $url,string $label):string=>'<div class="action"><a class="button button-blue" href="{{ $'.$url.' }}">'.$label.'</a></div>';
        $v1=[
                'in_app_body'=>'@if($invoice)@if($overdue)Your renewal invoice is overdue. Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.@else Renewal is off. Contact support if you want to keep this domain.@endif',
                'body'=>"# {{ \$domain }} expires on {{ \$expires }}\n\n@if(\$invoice)\n@if(\$overdue)\nYour renewal invoice for **{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}** ({{ \$amount }}) was due on **{{ \$due }}**. Contact support to check whether this domain can still be renewed.\n\n".$button('invoice_url','View invoice')."\n@else\nYour renewal invoice is ready for **{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}** ({{ \$amount }}). Pay it by **{{ \$due }}** and we'll renew the domain for you.\n\n"
                    .$button('invoice_url','Pay invoice')."\n@endif\n@elseif(\$invoice_on)\nYour renewal invoice is scheduled for **{{ \$invoice_on }}**. Pay it by the due date and we'll renew the domain for you.\n@elseif(\$complimentary)\nThis domain has complimentary pricing. Contact support to confirm its renewal.\n\n".$button('domain_url','View domain')."\n@else\nRenewal is turned off, so the domain will expire unless you renew it. Websites and email that use it will stop working. Contact support if you want to keep this domain.\n\n".$button('domain_url','View domain')."\n@endif"];
        $v2=self::templates(self::V2,true);$v3=self::templates(self::V3,true);$v4=self::templates(self::TERMS,true);$v5=self::templates(self::CURRENT,true);
        $out=['domains_domain_expiring'=>array_map(fn($v)=>[$v],$v1)];
        foreach(self::CHANGED as $key=>$fields){ foreach($fields as $field){ $out[$key][$field][]=$v2[$key][$field]; } }
        foreach(['in_app_body','body'] as $field){ $out['domains_domain_expiring'][$field][]=$v3['domains_domain_expiring'][$field]; }
        foreach(['domains_transfer_code_paid','domains_transfer_code_reminder'] as $key){
            $shipped=strtr(self::definitions()[$key]['body'],self::PAID_ONLY);
            array_push($out[$key]['body'],$v4[$key]['body'],$shipped,str_replace(self::PAID_ONLY[self::RETURNED],"If we don't have it by then, we'll cancel the transfer and return {{ \$amount }} to your original payment method where we can, otherwise as account credit.",$shipped));
        }
        foreach(['in_app_body','body'] as $field){$out['domains_domain_expiring'][$field][]=$v4['domains_domain_expiring'][$field];}
        foreach(['domains_domain_expiring','domains_domain_expired'] as $key){foreach(['in_app_body','body'] as $field){$out[$key][$field][]=$v5[$key][$field];}}
        foreach(['domains_domain_expiring','domains_domain_expired'] as $key){$out[$key]['mail_enabled'][]=NotificationEnabledStatus::ChoiceOn;}
        $out['domains_domain_departed']['body'][]=$v5['domains_domain_departed']['body'];
        return $out;
    }
    public static function definitions():array
    {
        return self::templates(self::CURRENT);
    }
    /** @return array<string,string> Template key => the name staff see on Notification templates. */
    public static function names():array
    {
        return array_map(fn(array $template)=>$template['name'],self::definitions());
    }
    private static function templates(array $w,bool $legacy=false):array
    {
        $button=static fn(string $url,string $label):string=>'<div class="action"><a class="button button-blue" href="{{ $'.$url.' }}">'.$label.'</a></div>';
        $common=['enabled'=>true,'mail_enabled'=>'choice_on','in_app_enabled'=>'choice_on','in_app_url'=>'{{ $domain_url }}',
            'edit_preference_message'=>'Domain renewal reminders'];
        $transfer=['enabled'=>true,'mail_enabled'=>'force','in_app_enabled'=>'never','in_app_url'=>'{{ $domain_url }}',
            'in_app_title'=>'Enter the '.$w['code'].' for {{ $domain }}','in_app_body'=>'Enter it by {{ $deadline }}.',
            'edit_preference_message'=>$w['Code'].' reminders'];
        $cutoff="Enter it by **{{ \$deadline }}**.\n\n".$button('domain_url','Enter '.$w['code'])
            .($legacy?"\n\nIf we don't have it by then, we'll cancel the transfer and add {{ \$amount }} to your account credit."
                :"\n\n".self::RETURNED);
        $credited="We hadn't renewed yet, so the {{ \$renewal['amount'] }} you paid is now account credit.";
        $paid=$legacy?$credited:"@if(\$renewal['card'])We hadn't renewed the domain, so we started a {{ \$renewal['card'] }} refund to your original payment method.@if(\$renewal['credit']) We added {{ \$renewal['credit'] }} to your account credit.@endif @elseif(\$renewal['credit'])".$credited."@endif ";
        // True in every state without invoice or auto-renew facts, so it names neither.
        $plain=static fn(string $line,string $end=''):string=>$legacy?'':'@elseif($plain ?? false)'.$line."This domain hasn't been renewed yet. ".self::RENEW.$end;
        return [
            // ICANN requires both expiry notices, so customers can't turn off their email.
            'domains_domain_expiring'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expiring soon','subject'=>'{{ $domain }} expires on {{ $expires }}',
                'in_app_title'=>'{{ $domain }} expires in {{ $days }} {{ $days === 1 ? \'day\' : \'days\' }}',
                'in_app_body'=>'@if($invoice)@if($overdue)'.$w['late'].' Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.'.$plain('').'@else '.$w['off'].' '.$w['keep'].'@endif',
                'body'=>"# {{ \$domain }} expires on {{ \$expires }}\n\n@if(\$invoice)\n@if(\$overdue)\nYour renewal invoice for **{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}** ({{ \$amount }}) ".$w['lateBody']." Contact support to check whether this domain can still be renewed.\n\n".$button('invoice_url','View invoice')."\n@else\nYour renewal invoice is ready for **{{ \$years }} {{ \$years === 1 ? 'year' : 'years' }}** ({{ \$amount }}). Pay it by **{{ \$due }}** and we'll renew the domain for you.\n\n"
                    .$button('invoice_url','Pay invoice')."\n@endif\n@elseif(\$invoice_on)\nYour renewal invoice is scheduled for **{{ \$invoice_on }}**. Pay it by the due date and we'll renew the domain for you.\n@elseif(\$complimentary)\nThis domain has complimentary pricing. Contact support to confirm its renewal.\n\n".$button('domain_url','View domain')."\n".$plain("\n","\n\n".$button('domain_url','View domain')."\n")."@else\n".$w['off'].' '.$w['keepBody']." After it expires, websites and email that use it may stop working.\n\n".$button('domain_url','View domain')."\n@endif"]),
            'domains_domain_expired'=>array_replace($common,['mail_enabled'=>'force','name'=>'Domain expired','subject'=>'{{ $domain }} has expired',
                'in_app_title'=>'{{ $domain }} has expired','in_app_body'=>$legacy?'Contact support to check whether this domain can still be renewed.':self::RENEW,
                'body'=>"# {{ \$domain }} expired on {{ \$expires }}\n\nWebsites and email that use this domain may stop working. ".($legacy?'Contact support to check whether it can still be renewed.':self::RENEW)."\n\n".$button('domain_url','View domain')]),
            'domains_transfer_code_paid'=>$transfer+['name'=>$w['paid'],'subject'=>'Enter the '.$w['code'].' for {{ $domain }}',
                'body'=>($legacy?self::PAID_ONLY[self::THANKS]:self::THANKS)."To move {{ \$domain }} to us, enter its ".$w['also'].". Your current registrar gives you this code. We'll check the transfer once we have it.\n\n".$cutoff],
            'domains_transfer_code_reminder'=>$transfer+['name'=>$w['Code'].' deadline reminder','subject'=>'Reminder: '.$w['code'].' for {{ $domain }}',
                'body'=>"We still need the ".$w['code']." for {{ \$domain }}. ".$cutoff],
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
