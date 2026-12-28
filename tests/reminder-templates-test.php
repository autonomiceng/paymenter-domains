<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. An update replaces an email's stock text, and only that: every text we shipped is known, so none is taken for one that staff edited.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\Blade;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderTemplates,RenewalReminders};
// Every stock text, oldest first. Changed one? Add its new hash at the end here, and the one it replaces to ReminderTemplates::EARLIER.
$shipped=json_decode(file_get_contents(__DIR__.'/fixtures/reminder-template-hashes.json'),true,flags:JSON_THROW_ON_ERROR);
$earlier=(new ReflectionClassConstant(ReminderTemplates::class,'EARLIER'))->getValue();
foreach(ReminderTemplates::definitions() as $key=>$template){foreach(['subject','body','in_app_title','in_app_body'] as $field){
    $hashes=$shipped[$key][$field]??[];
    same(end($hashes),ReminderTemplates::fingerprint($template[$field]),"The stock $field of $key changed. Its hash goes last in tests/fixtures/reminder-template-hashes.json");
    foreach(array_slice($hashes,0,-1) as $hash){expect(in_array($hash,$earlier["$key.$field"]??[],true),"An earlier stock $field of $key is missing from ReminderTemplates::EARLIER: $hash");}
}}
// An unedited field moves to the current text beside one that staff edited.
$row=NotificationTemplate::where('key','domains_domain_expiring')->sole();$earlier=<<<'BLADE'
@if($invoice)@if($overdue)Your renewal invoice was due {{ $due }} and is past due. Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.@elseif($plain ?? false)@if($paused ?? false)Your domain hasn't been renewed yet. Auto-renew resumes when we restart renewal invoices. To renew now, visit the domain page or open a ticket.@else This domain hasn't been renewed yet. Check or renew it on the domain page, or open a ticket.@endif@else Auto-renew is off. To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif@endif
BLADE;
$row->update(['body'=>'Edited by staff','in_app_body'=>$earlier]);ReminderTemplates::ensure();
same(['Edited by staff',ReminderTemplates::definitions()['domains_domain_expiring']['in_app_body']],[$row->fresh()->body,$row->fresh()->in_app_body],'An upgrade replaces an earlier stock text and keeps an edited one');
// Each state the reminder can be in: what it shows, and where its one button goes.
$body=ReminderTemplates::definitions()['domains_domain_expiring']['body'];
$card=['name'=>'CARD'];$bad=$card+['warning'=>'CARD-PROBLEM'];$first=['day'=>'2027-01-02','retry'=>false];$again=['retry_day'=>'2027-01-01','retry'=>true];
$render=static fn(string $template,?array $collection,array $data=[]):string=>Blade::render($template,$data+RenewalReminders::autoPay($collection)+['domain'=>'example.com','expires'=>'EXPIRY','days'=>7,'invoice'=>true,'due'=>'DUE','invoice_on'=>null,
    'overdue'=>false,'complimentary'=>false,'years'=>1,'amount'=>'AMOUNT','invoice_url'=>'/invoices/11','domain_url'=>'/domains/1','can_turn_on'=>false,'payment_failed'=>false,'last_payment'=>'LAST-DAY']);
$firstDay=RenewalReminders::autoPay($first)['charge_day'];$retryDay=RenewalReminders::autoPay($again)['retry_at'];
$label=static fn(string $mail):?string=>preg_match_all('/<a class="button[^>]*href="\/invoices\/11"[^>]*>([^<]*)</',$mail,$found)===1&&substr_count($mail,'class="button')===1 ? $found[1][0] : null;
$pay=$label($render($body,null));
foreach([
    'to pay'=>[null,[],['DUE'],true],'overdue'=>[null,['overdue'=>true],['LAST-DAY'],true],'declined'=>[null,['payment_failed'=>true],['LAST-DAY'],true],
    'charge ahead'=>[$first+['card'=>$card],[],['CARD',$firstDay],false],'charge ahead, bad card'=>[$first+['card'=>$bad],[],['CARD-PROBLEM',$firstDay],true],
    'charge ahead, bad card, declined'=>[$first+['card'=>$bad],['payment_failed'=>true],['CARD-PROBLEM',$firstDay],true],
    'tries again'=>[$again+['card'=>$card],['payment_failed'=>true],[$retryDay],true],'tries again, bad card'=>[$again+['card'=>$bad],['payment_failed'=>true],['CARD-PROBLEM',$retryDay],true],
] as $case=>[$collection,$data,$shows,$toPay]){
    $mail=$render($body,$collection,$data);
    foreach(['AMOUNT',...$shows] as $fact){expect(str_contains($mail,$fact),"The reminder, $case: $fact is missing: ".$mail);}
    foreach(array_diff(['DUE','LAST-DAY',$firstDay,$retryDay,'CARD-PROBLEM'],$shows) as $other){expect(!str_contains($mail,$other),"The reminder, $case: $other belongs to another state: ".$mail);}
    expect($label($mail)!==null&&($label($mail)===$pay)===$toPay,"One button to the invoice, which asks for a payment only when one is needed, $case: ".$mail);
}
$in=ReminderTemplates::definitions()['domains_domain_expiring']['in_app_body'];$none=['invoice'=>null,'invoice_on'=>null];
foreach([$body,$in] as $text){same(3,count(array_unique(array_map(static fn(array $data):string=>$render($text,null,$data+$none),[['plain'=>true,'renewal_held'=>true],['plain'=>true],[]]))),'A held renewal, an unknown cause and Auto-renew off each read their own way');}
expect($render($body,null)!==$render($body,null,['payment_failed'=>true,'last_payment'=>'DUE']),'A declined payment is mentioned');
expect(str_contains($render($body,null,['expires'=>'Jan 20, 2027']),"Jan\u{a0}20,\u{a0}2027"),'The date in the heading stays on one line');
// Text that staff edited before still prints the earlier variables: a warning comes instead of a promise, on a first charge and on a retry.
$retained='@if($card_warning ?? false)[{{ $charge_line }}]@elseif($charge_line ?? false)line @elseif($charge_day ?? false)day @elseif($retry_at ?? false)retry @else pay @endif';
same(['[CARD-PROBLEM]','[CARD-PROBLEM]','line','retry','pay'],array_map(static fn(?array $collection):string=>trim($render($retained,$collection)),
    [$first+['card'=>$bad],$again+['card'=>$bad],$first+['card'=>$card],$again+['card'=>$card],null]),'An edited template prints the card warning on a retry too');
$nativeSuccessful=true;
echo "reminder templates: PASS\n";
