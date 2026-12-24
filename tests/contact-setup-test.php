<?php
// Scenarios adapted from Enom 444f31c tests/Enom/registration-setup.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/staff-tlds.php';
require_once __DIR__.'/Support/management-attempts.php';
use App\Models\{CustomProperty, Invoice, InvoiceTransaction, Role, User};
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    CheckoutEligibility, ContactSetup, InvoiceBinding, RegistryInputs,
};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
$fixtureEnding = 'test';
extract(commerceFixture(true, ending: $fixtureEnding));
$clock ??= new FakeClock($now); $admission = activeFixtureAdmission($native, $offers, activeFixtureEligibility($bindings, $clock, $offers));
$admission->boot(); $invoiceBinding=new InvoiceBinding($admission,$native,$clock);$invoiceBinding->boot();app()->instance(InvoiceBinding::class,$invoiceBinding);
$user = commerceUser(); $user->update(['email' => 'contact@example.com']); $other = commerceUser();
$staff = commerceUser(); $role = Role::create(['name' => 'Domain manager', 'permissions' => ['admin.domains.manage']]); $staff->update(['role_id' => $role->id]);
app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class);\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::register();tldPanel();app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);$panel = Filament\Facades\Filament::getCurrentPanel();
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(fn () => App\Admin\Resources\CustomPropertyResource::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
DB::beginTransaction();
$setupStaff = staffUser(['admin.domains.view']);
CustomProperty::query()->delete();
$define = static fn (string $key) => CustomProperty::create(['key' => $key, 'name' => $key, 'model' => User::class,
    'type' => 'string', 'non_editable' => false, 'required' => true, 'show_on_invoice' => false]);
$checkProperties = static function (array $missing) use ($setupStaff): void {
    $before = DB::table('custom_properties')->orderBy('id')->get()->toJson();
    for ($i = 0; $i < 2; $i++) {
        same($missing, ContactDetails::missingRequiredProperties(), 'Exact missing user property definitions');
        $page = Livewire::actingAs($setupStaff)->test(RegistrarSetup::class)->assertSuccessful();
        if ($missing) {
            $page->assertSee("Customers can't enter ".implode(', ', $missing).' in Account. Add them as custom properties.')
                ->assertSee('Open custom properties')->assertSeeHtml(e(App\Admin\Resources\CustomPropertyResource::getUrl('index')));
        } else {
            $page->assertDontSee("Customers can't enter")->assertDontSee('Open custom properties');
        }
        same($before, DB::table('custom_properties')->orderBy('id')->get()->toJson(), 'Setup check never changes definitions');
        unset($page); gc_collect_cycles();
    }
};
$checkProperties(['address', 'city', 'state', 'zip', 'country', 'phone']);
foreach (['address', 'city', 'state', 'zip', 'country', 'phone'] as $key) { $define($key); }
$checkProperties([]); // Optional company_name and address2 definitions are not required.
CustomProperty::where('key', 'city')->update(['model' => App\Models\Service::class]);
$checkProperties(['city']); // Another model's definition cannot satisfy a user contact key.
CustomProperty::where('key', 'city')->update(['model' => User::class]);
$checkProperties([]);
CustomProperty::query()->update(['model' => App\Models\Service::class]);
$checkProperties(['address', 'city', 'state', 'zip', 'country', 'phone']);
DB::rollBack();
Illuminate\Support\Facades\Auth::logout();
function contactProperty(User $user, string $key, string $value): void
{
    $user->properties()->updateOrCreate(['key' => $key], ['name' => $key, 'value' => $value]);
}
foreach (['company_name' => 'Synthetic Organization', 'address' => '1 Main Street', 'address2' => 'Suite 2', 'city' => 'Seattle',
    'state' => 'WA', 'zip' => '98101', 'country' => 'United States', 'phone' => '(206) 555-0100'] as $key => $value) { contactProperty($user, $key, $value); }
$contacts = ContactDetails::collect($user);
$enom = ContactDetails::validate('enom', $contacts); $ns = ContactDetails::validate('namesilo', $contacts);
same(ContactDetails::ROLES, array_keys($enom), 'Four explicit Enom roles');
same('US', $enom['registrant']['country'], 'Country label normalized');
same('+1.2065550100', $enom['registrant']['phone'], 'Frozen Enom phone format');
same('2065550100', $ns['registrant']['phone'], 'NameSilo national phone omits prefix');
same($ns, ContactDetails::validate('namesilo', $ns), 'Validation is idempotent');
foreach ([str_repeat('a', 32), str_repeat('é', 16)] as $name) {
    $input = $contacts; $input['registrant']['first_name'] = $name;
    same($name, ContactDetails::validate('namesilo', $input)['registrant']['first_name'], 'First name accepts exactly 32 bytes');
}
$input = $contacts; $input['registrant']['first_name'] = str_repeat('é', 17);
try { ContactDetails::validate('namesilo', $input); expect(false, 'A 34-byte first name must be refused'); }
catch (ContactValidation $error) {
    same(['contacts.registrant.first_name'], $error->fields, 'Multibyte refusal identifies the first name');
    $messages = (new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormValidation(['contact.first_name']))->messages('example.com', [], 'namesilo');
    same('Enter your first name. Use 32 or fewer characters. Accented and non-Latin letters count as 2 or more.', $messages['contact.first_name'], 'Length guidance explains the byte-based character count');
}
function contactReject(callable $call): void
{
    try { commerceReject($call); }
    catch (RuntimeException $error) { throw new RuntimeException('Expected refusal at contact test line '.debug_backtrace()[0]['line'], 0, $error); }
}
$contactError = static function (array $input, string $field, string $registrar = 'enom'): void {
    try { ContactDetails::validate($registrar, $input); expect(false, 'Expected contact field refusal'); }
    catch (ContactValidation $error) {
        expect(in_array($field, $error->fields, true), 'Refusal identifies exact field');
        expect(!str_contains($error->getMessage(), 'private-value'), 'Safe contact message');
    }
};
foreach (ContactDetails::ROLES as $r) {
    foreach (['first_name', 'last_name', 'address1', 'city', 'postal_code', 'country', 'email_address', 'phone', 'state_province'] as $field) {
        $bad = $enom; $bad[$r][$field] = ''; $contactError($bad, 'contacts.'.$r.'.'.$field);
    }
    foreach (['email_address' => 'private-value', 'phone' => 'private-value', 'address1' => "private-value\n", 'city' => str_repeat('x', 256)] as $field => $value) {
        $bad = $enom; $bad[$r][$field] = $value; $contactError($bad, 'contacts.'.$r.'.'.$field);
    }
    $bad = $enom; unset($bad[$r]); $contactError($bad, 'contacts.'.$r.'.first_name');
}
$bad = $enom; $bad['admin']['first_name'] = str_repeat('x', 33);
ContactDetails::validate('enom', $bad); $contactError($bad, 'contacts.admin.first_name', 'namesilo');
$bad = $enom; $bad['registrant']['state_province'] = 'Washington';
ContactDetails::validate('enom', $bad); $contactError($bad, 'contacts.registrant.state_province', 'namesilo');
foreach (['US', 'CA', 'AU'] as $country) {
    $bad = $enom; $bad['registrant']['country'] = $country; $bad['registrant']['state_province'] = '';
    $contactError($bad, 'contacts.registrant.state_province');
}
contactProperty($user, 'country', 'ca'); contactProperty($user, 'phone', '416 555 0100'); contactProperty($user, 'state', 'ON');
same('4165550100', ContactDetails::validate('namesilo', ContactDetails::collect($user))['tech']['phone'], 'Canadian phone');
contactProperty($user, 'country', 'United Kingdom'); contactProperty($user, 'phone', '+44 20 7946 0123'); contactProperty($user, 'state', '');
same('+44.2079460123', ContactDetails::validate('enom', ContactDetails::collect($user))['tech']['phone'], 'International phone without required state');
$contactError(ContactDetails::collect($user), 'contacts.registrant.state_province', 'namesilo');
expect(ContactSetup::capture($user, $offers->contactTld($tlds[1]->fresh()))['setup_required'], 'NameSilo GB state missing keeps setup incomplete');
expect(!ContactSetup::capture($user, $offers->contactTld($tlds[0]->fresh()))['setup_required'], 'Enom GB blank state remains valid');
$countries = config('app.countries'); config(['app.countries' => ['AA' => 'Duplicate', 'BB' => 'Duplicate']]);
contactProperty($user, 'country', 'Duplicate'); same('', ContactDetails::collect($user)['admin']['country'], 'Ambiguous country never guessed');
config(['app.countries' => $countries]); contactProperty($user, 'country', 'US'); contactProperty($user, 'state', 'WA'); contactProperty($user, 'phone', "\t2065550100");
$contactError(ContactDetails::collect($user), 'contacts.registrant.phone');
contactProperty($user, 'phone', '(206) 555-0100');
// An empty schema cannot establish .us support or open another restricted ending.
foreach (['enom', 'namesilo'] as $registrar) {
    foreach (['us', 'ca', 'eu', 'co.us'] as $ending) {
        expect(!RegistryInputs::supported($registrar, $ending, []), 'Unaccepted registry gate');
        $values=['usnc'=>'C11','usap'=>'P3'];
        contactReject(static fn () => RegistryInputs::validate($registrar,$ending,[],$values));
    }
    foreach ([null, [['name' => 'us_nexus', 'required' => true]]] as $schema) { contactReject(static fn () => RegistryInputs::validate($registrar, 'com', $schema, [])); }
    contactReject(static fn () => RegistryInputs::validate($registrar, 'com', [], ['command' => 'override']));
    $us = \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($registrar); $wire = array_values($us->usFields);
    $fields = $us->describesRegistryFields ? array_map(static fn (string $name): array => ['name' => $name, 'options' => [['value' => 'C11'], ['value' => 'P3']]], $wire) : $wire;
    same(array_combine(array_slice($wire, 0, 2), ['C11', 'P3']), RegistryInputs::usAttributes($registrar, $fields, ['category' => 'C11', 'purpose' => 'P3'], 0), $registrar.' sends .us details under its own names');
    $order = static fn (string $action): Operation => (new Operation)->forceFill(['registrar_key' => $registrar, 'action' => $action]);
    same([$us->profileFirst, $us->profileFirst, false], array_map(static fn (string $action): bool => \Paymenter\Extensions\Servers\Domains\Operations\Authority\ProfileAttempt::applies($order($action)), ['register', 'transfer', 'renew']), $registrar.' orders have a contact profile step only where one must be saved first');
    expect($us->profileFirst || \Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold::allowsPurchaseDisposition($order('register')), $registrar.' purchase waits on no contact profile');
}
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
$facts=fixtureOfferFacts($binding);$unsupported=$facts->endings;$unsupported[$fixtureEnding]['registry']=false;
fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$binding,$unsupported);
contactReject(static fn () => $caps->requireOrder($binding,$fixtureEnding,'register',1));
contactReject(static fn () => $offers->contactTld($tlds[0]->fresh()));
fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$binding,$facts->endings);
// A stated nameserver requirement sells only while the site default can be sent, and the order freezes its hosts.
$savedFacts=$tlds[0]->fresh()->catalogue_facts;$needsNs=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($savedFacts);$needsNs['requiresNameservers']=true;
DB::table('domains_tlds')->where('id',$tlds[0]->id)->update(['catalogue_facts'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json($needsNs)]);
$nsName=reservedFixtureName('site-nameservers.test');$nsProduct=$native->product($tlds[0],'register');
contactReject(static fn()=>commerceAdd(commerceCart($user),$nsProduct,$nsName));
$siteDns=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Site DNS',
    'nameservers'=>['ns1.site.example.net','ns2.site.example.net'],'enabled'=>true,'edited_by'=>$staff->id,'reason'=>'Synthetic site default']));
fixtureBusinessChoice(\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$siteDns->id);
$nsCart=commerceCart($user);commerceAdd($nsCart,$nsProduct,$nsName);
checkedAttempt([1],fn()=>commerceCheckout($user,$nsCart)->assertHasNoErrors(),fn()=>[Domain::where('domain',$nsName)->count()],'Checkout reserves the required-nameserver registration');
$nsOp=Domain::where('domain',$nsName)->sole()->operations()->sole();
StoredWait::unpaid($nsOp,'pending')->check('Required-nameserver checkout waits for payment');
same(['ns1.site.example.net','ns2.site.example.net'],$nsOp->payload['nameservers'],'The registration freezes the site default hosts');
$held=null;try{$caps->requireOrder($binding,$fixtureEnding,'register',1);}catch(\Paymenter\Extensions\Servers\Domains\Operations\WriteHeld $e){$held=$e->reason;}
same('nameservers_required',$held,'Paid acceptance without frozen nameservers holds for them');
fixtureClearBusinessChoice(\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY);
DB::table('domains_tlds')->where('id',$tlds[0]->id)->update(['catalogue_facts'=>$savedFacts]);
// Native checkout binds the real snapshot, no customer contact/EPP/profile IDs enter the cart.
$frozenName = reservedFixtureName('frozen-contact.test');
$product = $native->product($tlds[0], 'register'); $cart = commerceCart($user); commerceAdd($cart, $product, $frozenName);
checkedAttempt([1],fn()=>commerceCheckout($user,$cart)->assertHasNoErrors(),fn()=>[Domain::where('domain',$frozenName)->count()],'Checkout reserves the contact snapshot registration');
$op = Domain::where('domain', $frozenName)->sole()->operations()->sole();
StoredWait::unpaid($op,'pending')->check('Frozen contact checkout waits for payment');
expect(!$op->payload['setup_required'], 'Valid contact setup captured at binding'); ContactSetup::validate($op);
ContactSetup::requireReady($op);
foreach ([['setup_required' => true], ['registry_supported' => false], ['contacts' => []]] as $change) {
    $candidate = clone $op; $candidate->payload = array_replace($op->payload, $change);
    contactReject(static fn () => ContactSetup::requireReady($candidate));
}
$frozen = $op->payload; contactProperty($user, 'address', '2 Updated Street');
same($frozen, $op->fresh()->payload, 'Account edit never updates a queued/unpaid snapshot');
contactReject(static fn () => operationWrite($op, ['payload' => array_replace($frozen, ['contacts' => []])]));
$op->refresh(); // A refused write leaves the caller's in-memory attributes dirty.
$raw = DB::table('domains_operations')->where('id', $op->id)->first();
expect(!str_contains($raw->payload, 'Main Street') && !isset($op->toArray()['payload']), 'Encrypted and hidden snapshots');
expect(!$op->domain->service->properties()->where('key', 'contacts')->exists(), 'No native contact property');
require __DIR__.'/Support/frozen-contact-lifecycle.php';
// Real Livewire + native transactions are needed to prove no unpaid invoice survives either validation gate.
$incomplete=commerceUser();$cart=commerceCart($incomplete);commerceAdd($cart,$product,reservedFixtureName('contact-before-payment.test'));
$beforeCounts=[App\Models\Order::count(),Invoice::count(),App\Models\Service::count(),Domain::count()];
Illuminate\Support\Once::flush();
$page=Livewire::actingAs($incomplete)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false)->call('checkout');
$page->assertHasErrors(['contact.address1','contact.city','contact.postal_code','contact.country','contact.phone']);
same($beforeCounts,[App\Models\Order::count(),Invoice::count(),App\Models\Service::count(),Domain::count()],'Incomplete account cannot create unpaid domain debt');
$form=commerceOrderContact($incomplete);$form['phone']='bad';
$page->call('checkout',['contact'=>[...$form,'state_province'=>''],'save_account'=>true])->assertHasErrors(['contact.phone','contact.state_province']);
same($beforeCounts,[App\Models\Order::count(),Invoice::count(),App\Models\Service::count(),Domain::count()],'A refused contact creates no order');
same(0,$incomplete->properties()->count(),'A refused contact cannot update the account even with consent');
$form['phone']='+1.2065550100';$form['address1']='42 Order Only Street';
$page->call('checkout',['contact'=>$form,'save_account'=>false])->assertHasNoErrors();
$submitted=Domain::where('domain',reservedFixtureName('contact-before-payment.test'))->sole()->operations()->sole();
same('42 Order Only Street',$submitted->payload['contacts']['admin']['address1'],'Submitted whole contact frozen for every role');
same(0,$incomplete->properties()->count(),'Order-only details do not edit the account');
// A direct caller/stale page still goes through the synchronous binding hook before commit.
$cart=commerceCart($user);commerceAdd($cart,$product,reservedFixtureName('contact-stale-bind.test'));
$beforeCounts=[App\Models\Order::count(),Invoice::count(),App\Models\Service::count(),Domain::count()];
$staleContact=true;
Illuminate\Support\Facades\Event::listen(App\Events\InvoiceItem\Creating::class,static function()use(&$staleContact,$user):void {
    if($staleContact){contactProperty($user,'phone','invalid-after-admission');$staleContact=false;}
});
checkedAttempt($beforeCounts,fn()=>commerceCheckout($user,$cart),
    fn()=>[App\Models\Order::count(),Invoice::count(),App\Models\Service::count(),Domain::count()],'Binding recheck rolls back invoice, service, order and reservation');
same(1,$cart->items()->count(),'Failed binding keeps the cart');
// Invalid paid setup is held; invalid unpaid setup cannot gain a paid hold.
contactProperty($user, 'phone', 'private-value');
$heldName = reservedFixtureName('held-contact.test');
$cart = commerceCart($user); commerceAdd($cart, $product, $heldName); commerceLegacyCheckout($user, $cart);
$held = Domain::where('domain', $heldName)->sole()->operations()->sole(); $heldPayload = $held->payload;
contactReject(static fn () => ContactRecovery::hold($held->id)); StoredWait::unpaid($held,'pending')->check('Unpaid cannot recover');
DB::table('invoices')->where('id', $held->invoice_id)->update(['status' => 'paid']);
contactReject(static fn () => ContactRecovery::hold($held->id)); // native paid flag alone is insufficient
InvoiceTransaction::create(['invoice_id' => $held->invoice_id, 'amount' => $held->amount, 'fee' => 0, 'status' => 'succeeded']);
$beforeMoney = serialize([DB::table('invoices')->get(), DB::table('invoice_items')->get(), DB::table('invoice_transactions')->get()]);
ContactRecovery::hold($held->id); $rawHeld = $held->fresh()->getAttributes(); ContactRecovery::hold($held->id);
same('contact_details_required', $held->fresh()->safe_code, 'Supported registry with invalid contacts remains a contact hold');
same($rawHeld, $held->fresh()->getAttributes(), 'Repeated hold is read-only'); same($heldPayload, $held->fresh()->payload, 'Hold freezes invalid original contacts');
contactReject(static fn () => ContactSetup::requireReady($held->fresh()));
DB::table('domains_operations')->where('id', $held->id)->update(['safe_code' => 'funding_review']);
$foreignHold = $held->fresh()->getAttributes(); contactReject(static fn () => ContactRecovery::hold($held->id));
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Cannot release another hold'));
same($foreignHold, $held->fresh()->getAttributes(), 'Foreign hold bytes unchanged');
DB::table('domains_operations')->where('id', $held->id)->update($rawHeld);
contactReject(static fn () => ContactRecovery::replace($other, $held->id, 'Corrected details'));
contactReject(static fn () => ContactRecovery::replace($user, $held->id, 'Corrected details'));
same($heldPayload, $held->fresh()->payload, 'Invalid correction rolls back');
contactProperty($user, 'phone', '(206) 555-0100');
require_once __DIR__.'/Support/fixture-checkpoint.php';
// Rules/country changes can leave stale flags despite valid frozen data: audited recovery must work.
$restore = nativeFixtureCheckpoint();
foreach ([['setup_required' => true, 'registry_supported' => true], ['setup_required' => false, 'registry_supported' => false]] as $flags) {
    ContactSetup::recoveryWrite(static fn () => $held->fresh()->update(['state' => 'queued', 'safe_code' => null,
        'payload' => array_replace($heldPayload, ['contacts' => $enom], $flags)]));
    ContactRecovery::hold($held->id); same('contact_details_required', $held->fresh()->safe_code, 'Stale flags become recoverable hold');
    ContactSetup::requireReady(ContactRecovery::replace($staff, $held->id, 'Revalidated owner contact setup'));
    $restore();
}
// A privileged fixture simulates retained unsupported registry setup; recovery never edits it away.
ContactSetup::recoveryWrite(static fn () => $held->fresh()->update(['payload' => array_replace($heldPayload,
    ['contacts' => $enom, 'registry_schema' => [['name' => 'unaccepted']], 'registry_supported' => false])]));
ContactRecovery::hold($held->id); same('registry_details_unsupported', $held->fresh()->safe_code, 'Unsupported registry stays held');
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Cannot invent registry support'));
DB::table('domains_operations')->where('id', $held->id)->update($rawHeld);
// Positive setup flags never bypass invalid frozen contacts.
ContactSetup::recoveryWrite(static fn () => $held->fresh()->update(['state' => 'queued', 'safe_code' => null,
    'payload' => array_replace($heldPayload, ['setup_required' => false, 'registry_supported' => true])]));
ContactRecovery::hold($held->id); same('contact_details_required', $held->fresh()->safe_code, 'Invalid frozen contacts override positive setup flags');
DB::table('domains_operations')->where('id', $held->id)->update($rawHeld);
// Both defects must classify as unsupported registry, even from an existing contact hold.
$bothPayload = array_replace($heldPayload, ['registry_schema' => [['name' => 'unaccepted']], 'registry_supported' => false]);
ContactSetup::recoveryWrite(static fn () => $held->fresh()->update(['payload' => $bothPayload]));
ContactRecovery::hold($held->id);
same('registry_details_unsupported', $held->fresh()->safe_code, 'Unsupported registry takes precedence over invalid frozen contacts');
same($bothPayload, $held->fresh()->payload, 'Registry classification preserves both frozen defects');
$bothHeld = $held->fresh()->getAttributes(); ContactRecovery::hold($held->id);
same($bothHeld, $held->fresh()->getAttributes(), 'Repeated unsupported registry hold is read-only');
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Contacts cannot repair unsupported registry'));
same($bothHeld, $held->fresh()->getAttributes(), 'Refused contact recovery preserves the registry hold');
DB::table('domains_operations')->where('id', $held->id)->update($rawHeld);
$peer = Operation::create(operationRow(['domain_id' => $held->domain_id, 'service_id' => $held->service_id, 'server_id' => $held->server_id,
    'registrar_key' => $held->registrar_key, 'account_fingerprint' => $held->account_fingerprint, 'authority_generation' => 1,
    'action' => 'contacts', 'term' => 1, 'funding_basis' => 'non_billable_management',
    'state' => 'uncertain', 'operation_key' => 'contact-uncertain-peer']));
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Cannot ignore unresolved peer'));
DB::table('domains_operations')->where('id', $peer->id)->delete(); // fixture-only removal, not a ledger API
foreach ([['cost' => $held->fresh()->cost + ['execution' => null]],
    ['policy' => $held->fresh()->policy + ['dispatch_attempted_at' => null]], ['provider_order_id' => '123'],
    ['completed_at' => now()], MoneyFacts::changes($held->fresh(), 'return-marker'), ['state' => 'uncertain'],
    ['safe_code' => 'different_hold']] as $changes) {
    DB::beginTransaction(); ContactSetup::recoveryWrite(static fn () => $held->fresh()->update($changes)); DB::commit();
    contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Reviewed corrected details'));
    // Test-only restore of exact pre-case bytes; no runtime evidence-rewriting API.
    DB::table('domains_operations')->where('id', $held->id)->update($rawHeld);
}
foreach (['', 'bad', "bad\nreason", str_repeat('x', 501), str_repeat('é',4), "valid\xff"] as $reason) {
    contactReject(static fn () => ContactRecovery::replace($staff, $held->id, $reason));
}
// Native owner/route/lifecycle, generation, reservation and signed-net funding remain authoritative.
$serviceId = $held->service_id; $productId = $held->domain->service->product_id;
foreach ([['services', $serviceId, ['user_id' => $other->id]], ['services', $serviceId, ['status' => 'cancelled']],
    ['services', $serviceId, ['currency_code' => 'EUR']], ['products', $productId, ['server_id' => $tlds[1]->server_id]],
    ['domains_domains', $held->domain_id, ['authority_generation' => 2]],
    ['domains_domains', $held->domain_id, ['reservation_name' => null]]] as [$table, $id, $change]) {
    $before = (array) DB::table($table)->where('id', $id)->first(); DB::table($table)->where('id', $id)->update($change);
    contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Reviewed changed authority'));
    DB::table($table)->where('id', $id)->update($before);
}
$reversal = InvoiceTransaction::create(['invoice_id' => $held->invoice_id, 'amount' => '-0.01', 'fee' => 0, 'status' => 'succeeded']);
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Funding is no longer complete'));
DB::table('invoice_transactions')->where('id', $reversal->id)->delete();
$recovered = ContactRecovery::replace($staff, $held->id, str_repeat('🦦',500));
same('queued', $recovered->state, 'Same paid never-sent obligation readmitted, no new operation');
ContactSetup::requireReady($recovered);
same('2 Updated Street', $recovered->payload['contacts']['tech']['address1'], 'Staff uses OWNER account details');
same($heldPayload['registry_schema'], $recovered->payload['registry_schema'], 'Registry snapshot preserved');
same((int) $staff->id, ContactRecovery::readmissions($recovered)[0]['actor_id'], 'Recovery actor audited');
same($beforeMoney, serialize([DB::table('invoices')->get(), DB::table('invoice_items')->get(), DB::table('invoice_transactions')->get()]), 'Recovery changes no financial rows');
contactReject(static fn () => ContactRecovery::replace($staff, $held->id, 'Repeated recovery refused'));
// Non-billable contacts can close only as audited never-sent terminal disposition, never refund/replay.
$management = static function () use ($op): Operation {
    return Operation::create(operationRow(['domain_id' => $op->domain_id, 'service_id' => $op->service_id, 'server_id' => $op->server_id,
        'registrar_key' => $op->registrar_key, 'account_fingerprint' => $op->account_fingerprint, 'authority_generation' => $op->authority_generation,
        'action' => 'contacts', 'term' => 1, 'funding_basis' => 'non_billable_management',
        'state' => 'held', 'operation_key' => 'contact-close-'.Operation::count(), 'payload' => ['contacts' => $op->payload['contacts']]]));
};
$manage = $management(); contactReject(static fn () => ContactRecovery::closeUnsent($user, $manage->id, 'Stop this change'));
contactReject(static fn () => operationWrite($manage->fresh(), ['payload' => ['contacts' => []]]));
foreach ([['services', $op->service_id, ['user_id' => $other->id]], ['services', $op->service_id, ['status' => 'cancelled']],
    ['products', $op->domain->service->product_id, ['server_id' => $tlds[1]->server_id]]] as [$table, $id, $change]) {
    $before = (array) DB::table($table)->where('id', $id)->first(); DB::table($table)->where('id', $id)->update($change);
    contactReject(static fn () => ContactRecovery::closeUnsent($staff, $manage->id, 'Authority changed before closure'));
    same('held', $manage->fresh()->state, 'Changed authority cannot close contacts');
    DB::table($table)->where('id', $id)->update($before);
}
$closed = ContactRecovery::closeUnsent($staff, $manage->id, 'Abandon the unsent contact change');
same('rejected', $closed->state, 'Terminal disposition retained'); same('non_refundable', ContactRecovery::disposition($closed)['financial'], 'Contacts never create credit');
same('contacts_closed_unsent', $closed->safe_code, 'Explicit terminal proof');
contactReject(static fn () => ContactRecovery::closeUnsent($staff, $manage->id, 'Duplicate disposition'));
same($frozenName, $op->domain->fresh()->reservation_name, 'Management disposition never releases holding');
// Synthetic 301/302 remain purchases with discrepancy; even recorded-null execution blocks recovery.
$parser = new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\ResponseParser;
$fallbackName = reservedFixtureName('example.com');
$request = Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\PurchaseMapping::register($fallbackName, 1, false, '123', ['ns1.example.net', 'ns2.example.net']);
foreach ([301, 302] as $code) {
    $body = json_encode(['request' => ['operation' => 'registerDomain'], 'reply' => ['code' => $code, 'detail' => 'private-value', 'domain' => $fallbackName, 'order_amount' => '9.25']]);
    $reply = $parser->parse($body, $request, 'secret');
    same(Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Outcome::Fallback, $reply->outcome, 'Fallback is a purchased discrepancy');
    $sent = $management(); fixtureManagementSeal($sent, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    contactReject(static fn () => ContactRecovery::closeUnsent($staff, $sent->id, 'Cannot close a fallback'));
    same('held', $sent->fresh()->state, 'Fallback cannot become unsent terminal or refund');
}
same(0, DB::transactionLevel(), 'No leaked transaction'); $nativeSuccessful = true;
echo "Contact snapshots, provider schemas, registry gates, owner profiles and audited unsent recovery passed.\n";
