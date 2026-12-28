<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native transactions, paid-invoice identity, one-use forms and queue dispatch cannot be proved by a unit fixture.
require __DIR__.'/Support/owned.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController, OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation, PhoneNumber};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactRecovery, OwnerSetup};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\OrderContact;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerFormValidation};

app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
Queue::fake();$session=app('request')->session();
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
$actions=new OwnerActionController($owners,new OwnerSetup($clock,$ports),$inputs,new DomainManagement($bindings,$clock),$ports);
$post=static function($op,array $contact,bool $save=false)use($user,$session):Request {
    $r=Request::create('/domains/'.$op->domain_id.'/account-contacts','POST',['contact'=>$contact,'save_account'=>$save?'1':'0']);
    $r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);
    $r->request->set('_request_key',FormKeys::issue($r,'owner:'.$op->domain_id.':recovery'));return $r;
};
// What a typed phone saves as, or the refusal the contact forms show for it.
$phone=static function(string $typed,string $country)use($user):string {
    $contact=['country'=>$country,'phone'=>$typed]+ContactDetails::collect($user)['registrant'];
    try { return ContactDetails::validate('enom',OrderContact::roles($contact))['registrant']['phone']; }
    catch (ContactValidation $error) { return OwnerFormValidation::contact($error)->messages('',[],'enom')['contact.phone']??'Refused: '.implode(', ',$error->fields); }
};
$length='Enter the full number, with its area code: ';
foreach ([['206 555 0100','US','+1.2065550100'],['(206) 555-0100','CA','+1.2065550100'],['1 206 555 0100','US','+1.2065550100'],['+12065550100','US','+1.2065550100'],
    ['787 555 0100','PR','+1.7875550100'],['+1 206 555 0100','GB','+1.2065550100'],['020 7123 4567','GB','+44.2071234567'],['+44 20 7123 4567','US','+44.2071234567'],
    ['06 55 123 456','HU','+36.55123456'],['55 123 456','HU','+36.55123456'],['01 97 00 01 00','BJ','+229.0197000100'],
    // National forms with a carrier code, a trunk prefix other than 0, or the country code typed again; compact international forms.
    ['021 11 2345 6789','BR','+55.1123456789'],['011 15 2345 6789','AR','+54.91123456789'],['8 912 345-67-89','RU','+7.9123456789'],
    ['+44 (0)20 7946 0958','GB','+44.2079460958'],['+442079460958','GB','+44.2079460958'],['44 20 7946 0958','GB','+44.2079460958'],['0044 20 7946 0958','US','+44.2079460958'],["\u{00A0}+44 20 7946 0958",'US','+44.2079460958'],
    ['0412 345 678','AU','+61.412345678'],['090-1234-5678','JP','+81.9012345678'],['02 1234 5678','IT','+39.0212345678'],
    // The country's own international prefix, digits in another script, and a mistyped area code.
    ['0011 44 20 7946 0958','AU','+44.2079460958'],['001 44 20 7946 0958','SG','+44.2079460958'],['٠٥٠ ١٢٣ ٤٥٦٧','AE','+971.501234567'],['२०६ ५५५ ०१००','US','+1.2065550100'],
    ['206 555 0100१','US',PhoneNumber::TOO_MANY_DIGITS],
    ['155 555 5555555555','US',PhoneNumber::TOO_MANY_DIGITS],
    ['1 206 555 010','US','Enter 10 digits after +1.'],
    ['+44 1111 111111','GB','Check the area code and number: this is not a valid +44 number.'],['200 555 0100','US','Check the area code and number: this is not a valid +1 number.'],
    // 00 then 1 is also Singapore's own prefix 001: the two readings name different numbers, so neither is guessed.
    ['00 1 678 555 0100','SG','Enter the number with + and its country code.'],['00 1 206 555 0100','GB','+1.2065550100'],
    ['555 0100','US','Enter 10 digits after +1.'],['012','GB',$length.'9 or 10 digits after the country code +44.'],
    ['+2065550100','US','Check the area code and number: this is not a valid +20 number.'],['15 2345 6789','AR','Check the area code and number: this is not a valid +54 number.'],
    ['20 7123 4567','','Enter the number with + and its country code.'],['call me','GB',PhoneNumber::DIGITS_ONLY]] as [$typed,$country,$expected]) {
    same($expected,$phone($typed,$country),'Phone '.$typed.' in '.($country?:'no country'));
}
// One list for every form, also a host panel's: an extension is read apart from the number, two numbers never become one,
// and registrars get the number alone.
foreach (json_decode(file_get_contents(__DIR__.'/fixtures/phones.json'),true,8,JSON_THROW_ON_ERROR) as $case) {
    $read=PhoneNumber::read($case['typed'],$case['country']);
    same([$case['number'],$case['extension']],[$read->number,$read->extension],'Phone '.$case['typed'].' in '.$case['country']);
    if ($case['number']===null) { same($case['text'],$read->refusal===PhoneNumber::DIGITS_ONLY,'What is wrong with '.$case['typed']); }
    else { same($case['number'],$phone($case['typed'],$case['country']),'Registrars get the number of '.$case['typed']); }
}
$wide=['country'=>'US','state_province'=>'WA','phone'=>'+１ ２０６ ５５５ ０１００']+ContactDetails::collect($user)['registrant'];
same('2065550100',ContactDetails::validate('namesilo',OrderContact::roles($wide))['registrant']['phone'],'NameSilo counts typed digits, not their bytes');
foreach ([['+44.2071234567','GB'],['+229.0197000100','BJ'],['+36.55123456','HU']] as [$saved,$country]) {
    same($saved,$phone(ContactDetails::phoneField($saved,$country),$country),'A saved phone survives an unchanged save: '.$saved);
}
foreach([false,true]as$save){
    $user->properties()->where('key','phone')->update(['value'=>'+1.2065550100']);
    $name=placeholderComFixtureName('inline-contact-'.(int)$save.'-placeholder.com');
    $cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'register'),$name);
    app('request')->cookies->set('cart',$cart->ulid);Illuminate\Support\Once::flush();
    storefrontViews();app('view')->getFinder()->flush();
    $checkout=view('domains::checkout-contact')->render();$fields=storefrontDom($checkout);
    same('1 Synthetic Street',$fields->query('//input[@name="contact[address1]"]')->item(0)->getAttribute('value'),'cart.contact: Checkout contact prefills from account');
    same(1,$fields->query('//form[@id="domains-checkout-contact"]')->length,'Shared contact form compiles on native checkout');
    same(0,$fields->query('//input[@name="save_account"][@checked]')->length,'Account saving defaults off');
    $shown=$fields->query('//input[@name="contact[phone]"]')->item(0)->getAttribute('value');
    same(['+1 206-555-0100',''],[$shown,trim($fields->query('//*[@data-phone-code]')->item(0)->textContent)],'Checkout shows the saved phone with its calling code');
    same('+1.2065550100',$phone($shown,'GB'),'A Country change without a phone edit keeps the number');
    $model=$fields->query('//form[@id="domains-checkout-contact"]')->item(0)->getAttribute('x-data');
    expect(str_contains($model,'+1 206-555-0100')&&!str_contains($model,'+1.2065550100'),'The checkout form model starts from the readable phone');
    $readable=ContactDetails::collect($user)['registrant'];$readable['phone']='206 555 0100';
    same(['+1.2065550100','2065550100'],[ContactDetails::validate('enom',\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\OrderContact::roles($readable))['registrant']['phone'],ContactDetails::validate('namesilo',\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\OrderContact::roles($readable))['registrant']['phone']],'The readable phone saves as the registry form');
    same(['+1 206-555-0100','+44 2071234567','2065550100'],[ContactDetails::readablePhone('2065550100','US'),ContactDetails::readablePhone('+44.2071234567','GB'),ContactDetails::readablePhone('2065550100','GB')],'NameSilo US numbers and other countries read with their country code');
    $user->properties()->where('key','phone')->update(['value'=>'']);
    commerceLegacyCheckout($user,$cart);
    $op=Domain::where('domain',$name)->sole()->operations()->sole();
    App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount);ContactRecovery::hold($op->id);
    storefrontViews();app('view')->getFinder()->flush();
    // Correcting only the address must not lose what the account already has, so the form starts with the extension.
    $user->properties()->where('key','phone')->update(['value'=>'+1.2065550100']);
    $kept=$user->properties()->create(['key'=>ContactDetails::PHONE_EXTENSION,'name'=>'Phone extension','value'=>'+1.2065550100 ext 5']);
    $page=storefrontDom((new OwnedDomainController($owners))->setup($post($op,[]),$op->domain_id)->render());
    same('+1 206-555-0100 ext 5',$page->query('//input[@name="contact[phone]"]')->item(0)?->getAttribute('value'),'Order recovery starts from the phone with its extension');
    $kept->delete();$user->properties()->where('key','phone')->update(['value'=>'']);
    $before=$op->fresh()->getRawOriginal();$account=ContactDetails::collect($user);
    $contact=$account['registrant'];$contact['address1']='42 Corrected Street';$contact['phone']='+44 20 7946 0958 or 0959';
    $response=$actions->contacts($post($op,$contact,$save),$op->domain_id);
    same(422,$response->getStatusCode(),'Invalid inline recovery stays on the form');
    if (($out=$argv[1]??null) && !$save) {
        require_once __DIR__.'/Support/render-artifacts.php';
        writeRenderArtifact($out.'/checkout.html','<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>'.$checkout.'</body></html>');
        writeRenderArtifact($out.'/recovery.html',$response->getContent());
    }
    $dom=storefrontDom($response->getContent());
    same($save?1:0,$dom->query('//input[@name="save_account"][@checked]')->length,'Account consent retained after a field error');
    same(1,$dom->query('//input[@name="contact[phone]"][@aria-invalid="true"]')->length,'Exact field error is attached to phone');
    same(PhoneNumber::DIGITS_ONLY,trim($dom->query('//input[@name="contact[phone]"]/ancestor::div[@data-field][1]//p[@class="domains-error"]')->item(0)?->textContent??''),'A second number is refused, not dropped');
    same('42 Corrected Street',$dom->query('//input[@name="contact[address1]"]')->item(0)->getAttribute('value'),'Submitted valid fields retained inline');
    same($before,$op->fresh()->getRawOriginal(),'Invalid whole contact preserves encrypted paid snapshot');
    same($account,ContactDetails::collect($user),'Invalid recovery cannot save account fields');
    $typed='+1 206-555-0199 ext 12';
    $response=$actions->contacts($post($op,['phone'=>$typed,'city'=>'']+$contact,$save),$op->domain_id);
    same([422,$typed],[$response->getStatusCode(),storefrontDom($response->getContent())->query('//input[@name="contact[phone]"]')->item(0)->getAttribute('value')],'Another field\'s error keeps the typed extension');
    $contact['phone']=$typed;$response=$actions->contacts($post($op,$contact,$save),$op->domain_id);
    same(302,$response->getStatusCode(),'Valid inline recovery proceeds');$fixed=$op->fresh();
    same(['queued',null],[$fixed->state,$fixed->safe_code],'order.fix-contact: Corrected registration enters the existing queue path');
    same('42 Corrected Street',$fixed->payload['contacts']['tech']['address1'],'Whole validated order contact replaces all roles');
    same(1,count(\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery::readmissions($fixed)),'Exactly one audited replacement');
    same($save,\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery::readmissions($fixed)[0]['saved_account'],'Explicit account choice audited');
    same($save?'+1.2065550199':'',ContactDetails::collect($user)['registrant']['phone'],'cart.contact-saved: Account changes only with the separate checkbox');
    same($save?'+1.2065550199 ext 12':null,$user->properties()->where('key','phone_ext')->value('value'),'The account keeps the extension beside the number');
    Queue::assertPushed(RunOperation::class,fn($job)=>$job->operationId===$fixed->id);
    $raw=$fixed->getRawOriginal();$actions->contacts($post($fixed,$contact),$fixed->domain_id);
    same($raw,$fixed->fresh()->getRawOriginal(),'Repeated submitted contact form cannot replace a queued snapshot');
}
// A saved row can name a registrar this extension doesn't know. Each step refuses it, and takes the same input for Enom.
$known=$fixed->domain;$stranger=clone $known;$stranger->registrar_key='other';
$refusal=static function(\Closure $step):?string { try { $step();return null; } catch (\DomainException $e) { return $e->getMessage(); } };
$order=OrderContact::roles($contact);
same([null,'Contact schema unavailable.'],[$refusal(fn()=>ContactDetails::validate('enom',$order)),$refusal(fn()=>ContactDetails::validate('other',$order))],'Contacts for an unknown registrar are refused');
$check=static fn($d)=>fn()=>\Paymenter\Extensions\Servers\Domains\Registration\Execution\AcquisitionSetup::validate($d,$fixed,[],false);
expect($refusal($check($known))===null&&$refusal($check($stranger))!==null,'Order setup for an unknown registrar is refused');
same('Unsupported owner setup.',$refusal(fn()=>$ports->forDomain($stranger)),'No changes run at an unknown registrar');
$cart=commerceCart($user);$name=placeholderComFixtureName('checkout-save-placeholder.com');commerceAdd($cart,$native->product($tlds[0],'register'),$name);
$contact=commerceOrderContact($user);$contact['address1']='42 Account Street';$contact['phone']='(206) 555-0142 x7';
Illuminate\Support\Once::flush();
Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false)
    ->call('checkout',['contact'=>$contact,'save_account'=>true])->assertHasNoErrors();
same('42 Account Street',ContactDetails::collect($user)['registrant']['address1'],'Checkout saves account only with explicit consent');
same(['phone'=>'+1.2065550142','phone_ext'=>'+1.2065550142 ext 7'],$user->properties()->whereIn('key',['phone','phone_ext'])->orderBy('key')->pluck('value','key')->all(),'Checkout saves the extension too');
same(config('app.countries.US'),$user->properties()->where('key','country')->value('value'),'Saved account country remains a native select value');
same('42 Account Street',Domain::where('domain',$name)->sole()->operations()->sole()->payload['contacts']['tech']['address1'],'Consent preserves the validated order snapshot');
// The next checkout corrects only the address and saves the account again.
$cart=commerceCart($user);commerceAdd($cart,$native->product($tlds[0],'register'),placeholderComFixtureName('checkout-address-placeholder.com'));
app('request')->cookies->set('cart',$cart->ulid);Illuminate\Support\Once::flush();storefrontViews();app('view')->getFinder()->flush();
$contact['phone']=storefrontDom(view('domains::checkout-contact')->render())->query('//input[@name="contact[phone]"]')->item(0)->getAttribute('value');
same('+1 206-555-0142 ext 7',$contact['phone'],'Checkout starts from the phone with its extension');
$contact['address1']='43 Account Street';Illuminate\Support\Once::flush();
Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false)
    ->call('checkout',['contact'=>$contact,'save_account'=>true])->assertHasNoErrors();
same(['address'=>'43 Account Street','phone'=>'+1.2065550142','phone_ext'=>'+1.2065550142 ext 7'],$user->properties()->whereIn('key',['address','phone','phone_ext'])->orderBy('key')->pluck('value','key')->all(),'An address-only save keeps the extension');
OrderContact::saveAccount($user,ContactDetails::collect($user)['registrant'],str_repeat(' ',64).'(206) 555-0142 x7 ');
same('+1.2065550142 ext 7',$user->properties()->where('key','phone_ext')->value('value'),'Spaces around the typed phone keep the extension');
$user->properties()->where('key','phone')->update(['value'=>'+1.2065550143']);
same('+1.2065550143',ContactDetails::draft($user)['phone'],"An earlier number's extension is not shown beside a new one");
same([], $state->calls, 'Inline contact recovery performs no direct provider sends');
same(0, $state->reads, 'Inline contact recovery performs no direct provider reads');
$nativeSuccessful=true;echo "Inline paid contact recovery, exact errors, account consent, audit and immediate dispatch passed.\n";
