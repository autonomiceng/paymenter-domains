<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. An update replaces an email's stock text, and only that: every text we shipped is known, so none is taken for one that staff edited.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\Blade;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
// Every stock text, oldest first. Changed one? Add its new hash at the end here, and the one it replaces to ReminderTemplates::PREVIOUS.
$shipped=json_decode(file_get_contents(__DIR__.'/fixtures/reminder-template-hashes.json'),true,flags:JSON_THROW_ON_ERROR);
$previous=(new ReflectionClassConstant(ReminderTemplates::class,'PREVIOUS'))->getValue();
foreach(ReminderTemplates::definitions() as $key=>$template){foreach(['subject','body','in_app_title','in_app_body'] as $field){
    $hashes=$shipped[$key][$field]??[];
    same(end($hashes),hash('sha256',$template[$field]),"The stock $field of $key changed. Its hash goes last in tests/fixtures/reminder-template-hashes.json");
    foreach(array_slice($hashes,0,-1) as $hash){expect(in_array($hash,$previous[$key][$field]??[],true),"An earlier stock $field of $key is missing from ReminderTemplates::PREVIOUS: $hash");}
}}
// An unedited field moves to the current text beside one that staff edited.
$row=NotificationTemplate::where('key','domains_domain_expiring')->sole();$earlier=<<<'BLADE'
@if($invoice)@if($overdue)Your renewal invoice was due {{ $due }} and is past due. Contact support to check renewal options.@else Pay the renewal invoice by {{ $due }}.@endif@elseif($invoice_on)Your renewal invoice is scheduled for {{ $invoice_on }}.@elseif($complimentary)Complimentary pricing. Contact support to confirm its renewal.@elseif($plain ?? false)@if($paused ?? false)Your domain hasn't been renewed yet. Auto-renew resumes when we restart renewal invoices. To renew now, visit the domain page or open a ticket.@else This domain hasn't been renewed yet. Check or renew it on the domain page, or open a ticket.@endif@else Auto-renew is off. To keep this domain,@if($can_turn_on) turn it on or renew it on the domain page.@else contact support before it expires.@endif@endif
BLADE;
$row->update(['body'=>'Edited by staff','in_app_body'=>$earlier]);ReminderTemplates::ensure();
same(['Edited by staff',ReminderTemplates::definitions()['domains_domain_expiring']['in_app_body']],[$row->fresh()->body,$row->fresh()->in_app_body],'An upgrade replaces an earlier stock text and keeps an edited one');
// The email's own words: the date stays on one line, one button, and Pay whenever the customer has something to do.
$body=ReminderTemplates::definitions()['domains_domain_expiring']['body'];
$says=static fn(array $data):string=>Blade::render($body,$data+['domain'=>'example.com','expires'=>'Jan 20, 2027','days'=>7,'invoice'=>true,'due'=>'Jan 5, 2027','invoice_on'=>null,'overdue'=>false,'complimentary'=>false,
    'years'=>1,'amount'=>'$15.00','invoice_url'=>'/invoices/11','domain_url'=>'/domains/1','can_turn_on'=>false,'payment_failed'=>false,'last_payment'=>'Jan 19, 2027, 9:00 AM UTC','card_name'=>null,'card_problem'=>null,'charge_day'=>null,'retry_at'=>null]);
$old='Visa ending in 4444 expired 11/2026, so Auto Pay may fail.';
foreach([
    'to pay'=>[[],['$15.00','Jan 5, 2027'],'Pay'],'overdue'=>[['overdue'=>true],['$15.00','Jan 19, 2027'],'Pay'],
    'declined'=>[['payment_failed'=>true],['Payment failed.','Jan 19, 2027'],'Pay'],
    'charge ahead'=>[['charge_day'=>'Jan 2, 2027','card_name'=>'Visa ending in 4242'],['Visa ending in 4242','Jan 2, 2027'],'View invoice'],
    'charge ahead, card expired'=>[['charge_day'=>'Jan 2, 2027','card_name'=>'Visa ending in 4444','card_problem'=>$old],[$old,'Jan 2, 2027'],'Pay'],
    'charge ahead, card expired, declined'=>[['charge_day'=>'Jan 2, 2027','card_problem'=>$old,'payment_failed'=>true],['Payment failed.',$old,'Jan 2, 2027'],'Pay'],
    'tries again'=>[['retry_at'=>'Jan 1, 2027','payment_failed'=>true],['Payment failed.','Jan 1, 2027','$15.00'],'Pay'],
    'tries again, card expired'=>[['retry_at'=>'Jan 1, 2027','payment_failed'=>true,'card_problem'=>$old],[$old,'Jan 1, 2027'],'Pay'],
] as $case=>[$data,$words,$button]){
    $mail=$says($data);
    foreach($words as $word){expect(str_contains($mail,$word),"The reminder, $case: $word is missing: ".$mail);}
    same([1,$button],[preg_match_all('/<a class="button[^>]*>([^<]*)</',$mail,$found),$found[1][0]??null],"One button, $case");
    same(isset($data['card_problem']),!str_contains($mail,'will charge')&&!str_contains($mail,'will try again')&&str_contains($mail,'expired 11/2026'),"No promise on an expired card, $case");
    expect(str_contains($mail,"# example.com expires on Jan\u{a0}20,\u{a0}2027"),'The date in the heading stays on one line');
}
$nativeSuccessful=true;
echo "reminder templates: PASS\n";
