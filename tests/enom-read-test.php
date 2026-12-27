<?php
// Synthetic read scenarios adapted from paymenter-enom 444f31c provider-contracts/contacts-regressions.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Disposition, Environment, ExpiryPrecision, Query, SendState, Support};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, ResponseParser, Transport, Environment as EnomEnvironment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, Expiry, ReadAdapter};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
function body(string $command, string $payload = ''): string { return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$payload.'</interface-response>'; }
$binding = new AccountBinding('enom', 1, Environment::Test, 'synthetic-uid');
$wire = new class implements Transport {
    public array $payloads = []; public array $calls = []; public bool $fail = false; public bool $reject = false; public ?ReadCommand $failCommand = null; public bool $cap = false; public ?ReadCommand $rejectCommand = null;
    public function send(EnomEnvironment $environment, ReadCommand $command, #[\SensitiveParameter] array $parameters,
        #[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $token, int $timeoutMs): string
    {
        $this->calls[] = [$command, $parameters];
        if ($this->cap) { throw new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused('over_limit', 1000); }
        if ($this->fail || $this->failCommand === $command) { throw new RuntimeException('synthetic-secret timeout'); }
        $result = body($command->value, $this->payloads[$command->name] ?? '');
        return ($this->reject || $this->rejectCommand === $command) ? str_replace('<ErrCount>0', '<ErrCount>1', $result) : $result;
    }
};
$context = fn (int $budget = 20) => requestContext($binding, CallConsumer::Staff, null, 3600, $budget);
$registry = new RegistrarRegistry;
$verifier = new class implements AccountVerifier {
    public function verify(Environment $environment, #[\SensitiveParameter] array $credentials): string { return $credentials['uid']; }
};
$registry->register('enom', ['uid', 'token'], $verifier, fn (AccountBinding $accepted, array $credentials) => new Driver(
    new ReadAdapter($accepted, $credentials['uid'], $credentials['token'], $wire), ['com', 'co.uk']));
[$verified] = $registry->verify('enom', 1, Environment::Test, ['uid' => 'synthetic-uid', 'token' => 'synthetic-secret']);
$driver = $registry->reader($verified, ['uid' => 'synthetic-uid', 'token' => 'synthetic-secret']);
expect($driver instanceof Driver && $binding->matches($driver->binding()), 'Neutral registry returns bound read-only driver');
// The installed preview and reconciliation wrappers must retain the surviving reader contract.
$preview=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\CataloguePreview($driver);
$reconciliation = new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\CataloguePreview($driver, allowsReconciliation: true);
foreach([$preview,$reconciliation] as $wrapper){
    $wrappedRegistry=new RegistrarRegistry;$wrappedRegistry->register('enom',['uid','token'],$verifier,static fn()=>$wrapper);
    $calls=count($wire->calls);same($wrapper,$wrappedRegistry->reader($binding,['uid'=>'synthetic-uid','token'=>'synthetic-secret']),'Installed wrapper survives normal reader validation');
    same($calls,count($wire->calls),'Wrapper admission itself makes no provider request');
}

// Acquisition follow-on renewal is an account/TLD quote for a name not owned yet.
// Ordinary renewalAssessment must keep its owned-domain semantics.
foreach ([$driver, $preview, $reconciliation] as $reader) {
    expect($reader instanceof \Paymenter\Extensions\Servers\Domains\Contracts\AcquisitionPriceReader,
        'Installed Enom readers need a bounded acquisition price port');
    $wire->payloads['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>8.0000</Price></ProductPrice>';
    $before = count($wire->calls); $query = new Query('unowned-placeholder.com', Action::Renew, 1);
    $quote = $reader->acquisitionQuote($query, $context(1));
    same(Disposition::Accepted, $quote->disposition, 'Unowned-name follow-on renewal has an account price');
    same('8.0000', $quote->evidence()->quote->cost->amount, 'Renewal account quote retains exact cost');
    expect($query->matches($quote->evidence()->quote->query), 'Follow-on quote retains exact name/action/term');
    same([[ReadCommand::ProductPrice, ['TLD' => 'com', 'ProductType' => 16, 'Years' => 1]]], array_slice($wire->calls, $before),
        'One bounded product-price read; no domain ownership or renewal assessment calls');
}

foreach (['0' => '0.00', '1,234.50' => '1234.50', '12.3' => '12.3', '999,999,999,999,999,999.99'=>'999999999999999999.99'] as $input => $amount) {
    $wire->payloads['Balance'] = '<AvailableBalance>'.$input.'</AvailableBalance>';
    $result = $driver->balance($context()); same($amount, $result->evidence()->balance?->amount, 'Source grouped USD balance exact');
}
foreach (['', '-1', '1,23.00', '1e3', '1.234', '9999999999999999999.00', '999,999,999,999,999,999,999.00'] as $bad) {
    $wire->payloads['Balance'] = '<AvailableBalance>'.$bad.'</AvailableBalance>';
    $result = $driver->balance($context()); same(Disposition::Unknown, $result->disposition, 'Bad balance unknown'); same(null, $result->evidence()->balance, 'Unknown is never zero');
}
$wire->payloads['Tlds'] = '<TLDList><TLD>COM</TLD><TLD>co.uk</TLD><TLD>com</TLD></TLDList>';
same(['com', 'co.uk'], $driver->catalogue($context())->facts()['tlds'], 'Compound endings normalized/deduplicated');
$wire->payloads['Tlds'] = '<TLDList><TLD>com</TLD><TLD>bad ending</TLD></TLDList>';
same('unknown', $driver->catalogue($context())->status, 'Malformed catalogue never partly accepted');
$wire->payloads['Tlds'] = '<TLDList/>'; same('unknown', $driver->catalogue($context())->status, 'No invented empty catalogue');
$details = '<TLDs><TLD><TLD>com</TLD><Registration><Minimum>2</Minimum><Maximum>10</Maximum><Unit>Year</Unit><DNSRequired>true</DNSRequired></Registration><AllowWPPS>1</AllowWPPS><AbleToLock>0</AbleToLock><Renewal><AutoRenewOnly>unknown</AutoRenewOnly></Renewal></TLD></TLDs>';
$wire->payloads['TldInfo'] = $details;
$facts = $driver->tldCapabilities('com', $context())->facts();
same(range(2, 10), $facts['capabilities']->get('register')->terms, 'Source per-TLD registration terms');
same(Support::Unsupported, $facts['capabilities']->get('lock')->support, 'Explicit unsupported flag');
same(Support::Unknown, $facts['capabilities']->get('ds')->support, 'Missing capability unknown');
same('paid', $facts['capabilities']->privacy->value, 'Privacy paid, never inferred free');
same(null, $facts['auto_renew_only'], 'Unrecognized provider flag remains unknown');
$wire->payloads['TldInfo'] = str_replace('<TLD>com</TLD>', '<TLD>net</TLD>', $details);
same('unknown', $driver->tldCapabilities('com', $context())->status, 'Different ending rejected');
$field = '<Attribute><Name>nexus</Name><Required>1</Required><IsChild>0</IsChild><UserDefined>false</UserDefined><Options><Option><Value>citizen</Value><Title> Citizen </Title><Requires><Attribute><Name>country_detail</Name></Attribute></Requires></Option></Options></Attribute>';
$child = '<Attribute><Name>country_detail</Name><Required>2</Required><IsChild>1</IsChild><UserDefined>true</UserDefined></Attribute>';
$wire->payloads['Attributes'] = '<Attributes>'.$field.$child.'</Attributes>';
$schema = $driver->registrySchema('com', $context())->facts();
same(true, $schema['supported'], 'Readable schema supported'); same(['country_detail'], $schema['fields'][0]['options'][0]['requires'], 'Dependencies preserved');
same(true, $schema['fields'][1]['child'], 'Conditional child preserved');
foreach ([str_replace('country_detail', 'missing_child', $field).$child, str_replace('<Required>1', '<Required>invalid', $field).$child,
    str_replace('<Name>nexus', '<Name>uid', $field).$child, str_replace('<Value>citizen</Value>', '<Value/>', $field).$child] as $bad) {
    $wire->payloads['Attributes'] = '<Attributes>'.$bad.'</Attributes>';
    same('unknown', $driver->registrySchema('com', $context())->status, 'Malformed schema closes ending');
}
$registryFields = \Paymenter\Extensions\Servers\Domains\Registrars\Enom\RegistryFields::class;
$parseFields = fn (string $xml) => $registryFields::normalize((new ResponseParser)->parse(ReadCommand::Attributes, body('GetExtAttributes', '<Attributes>'.$xml.'</Attributes>')));
$secondOption = '<Option><Value>resident</Value><Title>Resident</Title><Description>Second choice</Description></Option>';
$twoOptions = str_replace('</Options>', $secondOption.'</Options>', $field);
$expectedOptions = $parseFields($twoOptions.$child);
same(['citizen', 'resident'], array_column($expectedOptions[0]['options'], 'value'), 'Provider option order retained');
same('Citizen', $expectedOptions[0]['options'][0]['label'], 'Option title normalized');
same('Second choice', $expectedOptions[0]['options'][1]['description'], 'Option description retained');
$expectedFields = $parseFields($field.$child);
same($expectedFields, $parseFields($field.$field.$child), 'Identical registry duplicates collapse');
$wire->payloads['Attributes'] = '<Attributes/>'; same([], $driver->registrySchema('com', $context())->facts()['fields'], 'Explicit no registry requirements retained');
foreach (['register' => 10, 'renew' => 16, 'transfer' => 19] as $action => $type) {
    $wire->payloads['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>0.0000</Price></ProductPrice>';
    $price = $driver->productPrice('com', $action, 2, $context()); same('success', $price->status, 'Known zero is valid lexical price');
    same('0.0000', $price->facts()['price'], 'No float price conversion'); same(['TLD' => 'com', 'ProductType' => $type, 'Years' => 2], end($wire->calls)[1], 'Exact action/term wire');
}
foreach (['false'] as $disabled) {
    $wire->payloads['ProductPrice'] = '<ProductPrice><ProductEnabled>'.$disabled.'</ProductEnabled><Price>10.00</Price></ProductPrice>';
    same('no_price', $driver->productPrice('com', 'register', 1, $context())->status, 'Explicit disablement alone maps to no price');
}
foreach (['<Price>10.00</Price>', '<ProductEnabled><Value>true</Value></ProductEnabled><Price>10.00</Price>',
    '<ProductEnabled>true</ProductEnabled>', '<ProductEnabled>true</ProductEnabled><Price>1e3</Price>',
    '<ProductEnabled>yes</ProductEnabled><Price>10</Price>'] as $malformed) {
    $wire->payloads['ProductPrice'] = '<ProductPrice>'.$malformed.'</ProductPrice>';
    same('unknown', $driver->productPrice('com', 'register', 1, $context())->status, 'Malformed price reply is a failed read');
}
$wire->reject = true; same('unknown', $driver->productPrice('com', 'register', 1, $context())->status, 'Other provider non-success is failed read');
$wire->reject = false; $wire->fail = true; same('unknown', $driver->productPrice('com', 'register', 1, $context())->status, 'Timeout never no price'); $wire->fail = false;
$check = '<Domains><Domain><Name>example.com</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains>';
$wire->payloads['Check'] = $check;
$result = $driver->availability(new Query('example.com', Action::Register, 1), $context());
same(true, $result->evidence()->available, 'Recognized available response'); same(false, $result->evidence()->premium, 'All exclusions known false');
foreach (['<Properties/>'] as $empty) {
    $wire->payloads['Check'] = str_replace('</Domain>', $empty.'</Domain>', $check);
    foreach ([1, 10] as $years) {
        $result = $driver->availability(new Query('example.com', Action::Register, $years), $context());
        same(Disposition::Accepted, $result->disposition, 'Empty Properties keeps default 1..10 registration bounds');
        same(true, $result->evidence()->available, 'Empty Properties keeps normal availability');
        same(false, $result->evidence()->premium, 'Empty Properties keeps explicit premium exclusions');
    }
    $wire->payloads['Check'] = str_replace('210', '211', $wire->payloads['Check']);
    $result = $driver->availability(new Query('example.com', Action::Transfer, 1), $context());
    same(Disposition::Accepted, $result->disposition, 'Transfer uses the same empty Properties normalization');
    same(null, $result->evidence()->available, 'Empty Properties never invents transfer eligibility or a refusal');
}
$wire->payloads['Check'] = str_replace('</Domain>', '<Properties><MinRegYear>1</MinRegYear><MaxRegYear>1</MaxRegYear></Properties></Domain>', $check);
$result = $driver->availability(new Query('example.com', Action::Register, 3), $context());
same(Disposition::Accepted, $result->disposition, 'A successful Check reports name availability separately from the requested term');
same([1], $result->evidence()->registrationTerms?->terms, 'Name-specific maximum limits offered terms');
same(true, $driver->availability(new Query('example.com', Action::Register, 1), $context())->evidence()->available, 'Allowed name-specific term retained');
$wire->payloads['Check'] = str_replace('</Domain>', '<Properties><MinRegYear>bad</MinRegYear></Properties></Domain>', $check);
same(Disposition::Unknown, $driver->availability(new Query('example.com', Action::Register, 1), $context())->disposition, 'Malformed term restriction is unknown');
$wire->payloads['Check'] = str_replace('</Domain>', '<Properties><MinRegYear>2</MinRegYear><MaxRegYear>5</MaxRegYear></Properties></Domain>', $check);
$result = $driver->availability(new Query('example.com', Action::Register, 1), $context());
same(Disposition::Accepted, $result->disposition, 'A longer-only name remains available');
same([2,3,4,5], $result->evidence()->registrationTerms?->terms, 'Nested bounds exclude one year');
same(true, $driver->availability(new Query('example.com', Action::Register, 3), $context())->evidence()->available, 'Nested allowed multi-year term retained');
$wire->payloads['Check'] = str_replace('<IsEAP>0', '<IsEAP>1', $check); same(true, $driver->availability(new Query('example.com', Action::Register, 1), $context())->evidence()->premium, 'EAP is premium');
$wire->payloads['Check'] = str_replace('<IsEAP>0</IsEAP>', '', $check); same(null, $driver->availability(new Query('example.com', Action::Register, 1), $context())->evidence()->premium, 'Absent exclusion is unknown');
foreach ([str_replace('example.com', 'other-placeholder.com', $check), str_replace('210', '999', $check), str_replace('</Domains>', substr($check, 9, -10).'</Domains>', $check)] as $bad) {
    $wire->payloads['Check'] = $bad; same(Disposition::Unknown, $driver->availability(new Query('example.com', Action::Register, 1), $context())->disposition, 'Bad Check cardinality/domain/status');
}
$info = '<GetDomainInfo><DomainName DomainNameID="123" SLD="example" TLD="com">example.com</DomainName><Status><Belongs-To>SyNtHeTiC-uId</Belongs-To><Expiration>2027-04-03</Expiration></Status></GetDomainInfo>';
$wire->payloads['Info'] = $info; $wire->payloads['Renewal'] = '<auto-renew>1</auto-renew>'; $wire->payloads['Lock'] = '<reg-lock>0</reg-lock>';
$wire->payloads['Privacy'] = '<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>1</WPPSExists><WPPSEnabled>0</WPPSEnabled></GetWPPSInfo>';
$domain = $driver->readDomain('example.com', $context())->evidence()->domain;
same(true, $domain?->owned, 'Exact domain/UID/ID prove ownership'); same('123', $domain?->providerReference, 'Provider ID retained privately');
same('2027-04-03', $domain?->expiry?->value, 'Source expiry normalized'); same(ExpiryPrecision::Date, $domain?->expiry?->precision, 'Date-only never invented midnight');
same(true, $domain?->providerAutoRenew, 'Auto-renew independently read'); same(false, $domain?->locked, 'Known false lock preserved'); same(false, $domain?->privacy, 'Known false privacy preserved');
$wire->payloads['Renewal'] = '<auto-renew>1</auto-renew><renewname>0</renewname>';
$wire->payloads['Privacy'] = '<GetWPPSInfo><WPPSAllowed>0</WPPSAllowed><WPPSExists>0</WPPSExists><WPPSEnabled>1</WPPSEnabled></GetWPPSInfo>';
$domain = $driver->readDomain('example.com', $context())->evidence()->domain; same(null, $domain?->providerAutoRenew, 'Conflicting renew flags unknown'); same(null, $domain?->privacy, 'Contradictory privacy unknown');
$before = count($wire->calls); $partial = $driver->readDomain('example.com', $context(1)); $domain = $partial->evidence()->domain;
same(Disposition::Unknown,$partial->disposition,'Incomplete flags never grant admission'); same(SendState::PossiblySent,$partial->sendState,'Budget failure provenance retained');
same(true, $domain?->owned, 'Partial read preserves proven owner'); same(null, $domain?->locked, 'Budget exhaustion leaves flag unknown'); same($before + 1, count($wire->calls), 'Each extra read checks shared budget');
foreach ([str_replace('example.com', 'other-placeholder.com', $info), str_replace('SLD="example"', 'SLD="other"', $info), str_replace('DomainNameID="123"', 'DomainNameID="0"', $info), str_replace('</GetDomainInfo>', '<DomainNameID>456</DomainNameID></GetDomainInfo>', $info), str_replace('<Belongs-To>SyNtHeTiC-uId</Belongs-To>', '', $info)] as $bad) {
    $wire->payloads['Info'] = $bad; same(Disposition::Unknown, $driver->readDomain('example.com', $context())->disposition, 'Unproven ownership never positive');
}
$wire->payloads['Info'] = str_replace('SyNtHeTiC-uId', 'other-owner', $info); $before = count($wire->calls);
$domain = $driver->readDomain('example.com', $context())->evidence()->domain;
same(false, $domain?->owned, 'Explicit other owner retained'); same(null, $domain?->expiry, 'Other-account private facts withheld'); same($before + 1, count($wire->calls), 'Other owner triggers no further reads');
$parser = new ResponseParser;
foreach ([['2027-01-03 12:00:00', '2027-01-03T20:00:00+00:00'], ['2027-07-03 12:00:00', '2027-07-03T19:00:00+00:00']] as [$date, $utc]) {
    $expiry = Expiry::read($parser->parse(ReadCommand::Info, body('GetDomainInfo', '<RegistryExpDate>'.$date.'</RegistryExpDate>'))); same($utc, $expiry?->value, 'Source Pacific/DST converted to UTC');
}
require_once __DIR__.'/Support/ConsumerFixtures.php';
$fixtureExpiry=\Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures::enomExpiry(
    body('GetDomainInfo','<GetDomainInfo><Status><Expiration>7/3/2027 12:00:00 PM</Expiration></Status></GetDomainInfo>'),
    body('GetExtendInfo','<Expiration>7/3/2027</Expiration>'));
same(['expiry'=>'2027-07-03T19:00:00+00:00','reconciled'=>'2027-07-03T19:00:00+00:00'],$fixtureExpiry,'Fixture parser reconciles both provider replies');
$expiry = Expiry::read($parser->parse(ReadCommand::Info, body('GetDomainInfo', '<ExpirationDate utc="2027-03-02 12:00:00">2027-03-02 04:00:00</ExpirationDate>'))); same('2027-03-02T12:00:00+00:00', $expiry?->value, 'UTC attribute authoritative');
foreach (['<RegistryExpDate>2027-02-30</RegistryExpDate>', '<RegistryExpDate>2027-03-02</RegistryExpDate><ExpirationDate>2027-03-03</ExpirationDate>', '<ExpirationDate utc="bad">2027-03-02</ExpirationDate>'] as $bad) {
    same(null, Expiry::read($parser->parse(ReadCommand::Info, body('GetDomainInfo', $bad))), 'Invalid/conflicting expiry unknown');
}
$wire->payloads['Info'] = $info;
$contact = '<GetContacts><Registrant><RegistrantFirstName>private-name</RegistrantFirstName><EmailAddress/><Phone source="registry">+1.5551234</Phone></Registrant><Tech><TechContactMatch>NotCollected</TechContactMatch></Tech><Billing><FirstName>account-only</FirstName></Billing><PendingVerification>1</PendingVerification></GetContacts>';
$wire->payloads['Contacts'] = $contact; $result = $driver->contacts('example.com', $context()); $contacts = $result->facts();
same('private-name', $contacts['contacts']['registrant']['first_name'], 'Source prefixed contact read'); same('', $contacts['contacts']['registrant']['email_address'], 'Explicit empty distinct from missing'); same(null, $contacts['contacts']['admin'], 'Missing role stays unknown'); same(false, $contacts['collected']['tech'], 'NotCollected role preserved'); expect(!isset($contacts['contacts']['billing']), 'Account billing never domain role');
same(true, $contacts['pending_verification'], 'Verification flag independent');
$diagnostic = print_r($result, true).json_encode($result).var_export((array) $result, true);
foreach (['private-name', '5551234', 'account-only'] as $private) { expect(!str_contains($diagnostic, $private), 'Contact data excluded from diagnostics'); }
$wire->payloads['Contacts'] = str_replace('<RegistrantFirstName>private-name</RegistrantFirstName>', '<RegistrantFirstName>private-name</RegistrantFirstName><FirstName>conflict</FirstName>', $contact);
same('unknown', $driver->contacts('example.com', $context())->status, 'Conflicting contact aliases unknown');
$before = count($wire->calls); same(Disposition::Unknown, $driver->quote(new Query('example.com', Action::Register, 1), $context())->disposition, 'Missing quote price stays unknown');
$before = count($wire->calls);
foreach (['<Transferable>true</Transferable>' => [true, null], '<Transferable>false</Transferable>' => [false, 'name_unavailable'], '<Transferable>unknown</Transferable>' => [null, 'registrar_read_failed'], '' => [null, 'registrar_read_failed']] as $property => [$eligible, $refusal]) {
    $wire->payloads['Check'] = '<Domains><Domain><Name>example.com</Name><RRPCode>211</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><MinRegYear>2</MinRegYear>'.$property.'</Properties></Domain></Domains>';
    $read = $driver->availability(new Query('example.com', Action::Transfer, 1), $context());
    same($eligible, $read->evidence()->available, 'Transfer needs explicit positive property');
    // Only a stated no is a negative: unknown transferability must not end the order.
    $held = null; try { WriteMoney::requireAvailable($read); } catch (WriteHeld $e) { $held = $e; }
    same([$refusal, $eligible === null ? ['step' => 'availability', 'cause' => 'incomplete'] : null], [$held?->reason, $held?->read], 'Transfer refusal matches what the registrar stated');
}
$wire->payloads['Check'] = '<Domains><Domain><Name>example.com</Name><RRPCode>210</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><Transferable>true</Transferable></Properties></Domain></Domains>';
same(false, $driver->availability(new Query('example.com', Action::Transfer, 1), $context())->evidence()->available, 'Unregistered name is not transferable');
$wire->payloads['Check'] = '<Domains><Domain><Name>example.com</Name><RRPCode>211</RRPCode><IsPremium>1</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Properties><Transferable>true</Transferable></Properties></Domain></Domains>';
same(true, $driver->availability(new Query('example.com', Action::Transfer, 1), $context())->evidence()->premium, 'Premium transfer is flagged');
$before = count($wire->calls);
try { $driver->balance(requestContext(new AccountBinding('enom', 2, Environment::Test, 'other'), CallConsumer::Staff, null, 3600, 1)); throw new LogicException('Expected binding refusal'); } catch (InvalidArgumentException) {}
same($before, count($wire->calls), 'Wrong binding never dispatched');
foreach (['' => 'missing', '<DomainInfo><RegistryExpDate></RegistryExpDate></DomainInfo>' => 'missing',
    '<RegistryExpDate>bad</RegistryExpDate>' => 'invalid',
    '<RegistryExpDate>2027-04-03</RegistryExpDate><ExpirationDate>2028-04-03</ExpirationDate>' => 'conflicting'] as $payload => $expectedIssue) {
    $issue = null;
    same(null, Expiry::read($parser->parse(ReadCommand::Info, body('GetDomainInfo', $payload)), $issue), 'Unusable expiry remains unknown');
    same($expectedIssue, $issue, 'Only bounded expiry reason survives');
}
echo "Enom reads: catalogue, exact lexical price, ownership, expiry, nullable flags and contact isolation passed.\n";
$wire->payloads['Expiry'] = '<RegistryExpDate>2027-04-03</RegistryExpDate>';
same('2027-04-03', $driver->expiry('example.com', $context())->facts()['expiry']->value, 'Named GetDomainExp strict date read');
$wire->payloads['Expiry'] = '<RegistryExpDate>bad</RegistryExpDate>'; same('unknown', $driver->expiry('example.com', $context())->status, 'Invalid GetDomainExp not acknowledged');
$wire->payloads['Expiry'] = '<ExpirationDate>2027-04-04T00:00:00Z</ExpirationDate>';
same('2027-04-04T00:00:00+00:00', $driver->expiry('example.com', $context())->facts()['expiry']->value, 'Keep the dedicated timestamp for order proof when ownership reports only a Pacific date');
$aliases = '<RegistryExpDate>2027-04-04T00:00:00Z</RegistryExpDate><ExpirationDate>2027-04-03</ExpirationDate>';
$wire->payloads['Info'] = $aliases.str_replace('2027-04-03', '2027-04-03T23:59:59Z', $info);
same('2027-04-03T23:59:59+00:00', $driver->expiry('example.com', $context())->facts()['expiry']->value, 'Expiry refresh retains the authenticated instant across UTC midnight');
$wire->payloads['Expiry'] = '<ExpirationDate>2027-04-04T23:59:59Z</ExpirationDate>';
same('unknown', $driver->expiry('example.com', $context())->status, 'A different day cannot confirm expiry');
$wire->payloads['Info'] = str_replace('23:59:59', '23:58:59', $wire->payloads['Info']);
$wire->payloads['Expiry'] = '<ExpirationDate>2027-04-03T23:58:59Z</ExpirationDate>';
same('unknown', $driver->expiry('example.com', $context())->status, 'A calendar date between conflicting timestamps cannot mask a discrepancy');
$wire->payloads['Info'] = $info;
$savedExpiry=$wire->payloads['Expiry'];
foreach (['','<Expiration>bad</Expiration>','<Expiration>2027-04-03</Expiration><Expiration>2028-04-03</Expiration>'] as $expiryPayload) {
    $wire->payloads['Expiry']=$expiryPayload;
    $result=$driver->expiry('example.com',$context());
    same('unknown',$result->status,'Missing, invalid or ambiguous expiry cannot acknowledge the read');
    same([],$result->facts(),'Unknown expiry exposes no successful facts');
}
$wire->payloads['Expiry']=$savedExpiry;
$wire->payloads['Info'] = str_replace(['example.com', 'TLD="com"'], ['example.co.uk', 'TLD="co.uk"'], $info);
$before = count($wire->calls); $driver->contacts('example.co.uk', $context());
same(['SLD' => 'example', 'TLD' => 'co.uk'], end($wire->calls)[1], 'Explicit longest compound suffix reaches named command');
try { $driver->readDomain('sub.example.com', $context()); throw new LogicException('Expected subdomain refusal'); } catch (InvalidArgumentException) {}
same($before + 2, count($wire->calls), 'Subdomain cannot be mistaken for registrable SLD');

foreach (['', '<Attributes>malformed</Attributes>', '<Attributes><Metadata>unknown</Metadata></Attributes>'] as $bad) {
    $wire->payloads['Attributes'] = $bad; same('unknown', $driver->registrySchema('com', $context())->status, 'Missing/malformed schema never optional');
}
$wire->fail = true;
same(SendState::PossiblySent, $driver->balance($context())->sendState, 'Timeout preserves possibly sent state');
$wire->fail = false; $wire->reject = true;
same(SendState::Sent, $driver->balance($context())->sendState, 'Provider refusal proves read was sent, never financial rejection');
$wire->reject = false;
same(SendState::PossiblySent, $driver->balance($context(0))->sendState, 'Context refusal never proves historical financial rejection');
$wire->payloads['Check'] = '<Domains><Domain><Name>example.com</Name></Domain></Domains>';
same(Disposition::Unknown, $driver->availability(new Query('example.com', Action::Register, 1), $context())->disposition, 'Missing Check code unknown');

$wire->payloads['Attributes'] = '<Attributes>'.str_replace('<Requires><Attribute><Name>country_detail</Name></Attribute></Requires>', '<Requires/>', $field).$child.'</Attributes>';
same([], $driver->registrySchema('com', $context())->facts()['fields'][0]['options'][0]['requires'], 'Explicit empty dependencies retained');

$wire->payloads['Info'] = str_replace('DomainNameID="123"', 'DomainNameID="123" domainnameid="456"', $info);
same(Disposition::Unknown, $driver->readDomain('example.com', $context())->disposition, 'Case-folded duplicate provider attributes cannot overwrite identity');

$wire->payloads['Attributes'] = '<ResponseCount>0</ResponseCount><MinPeriod>1</MinPeriod><MaxPeriod>10</MaxPeriod>';
$emptySchema = $driver->registrySchema('com', $context());
same('success', $emptySchema->status, 'Frozen .com no-Attributes response is a known empty schema');
same([], $emptySchema->facts()['fields'], 'Known empty schema has no invented fields');
same(true, $emptySchema->facts()['supported'], 'Known empty schema remains supported');

foreach (['expiry' => ReadCommand::Expiry, 'contacts' => ReadCommand::Contacts] as $method => $command) {
    foreach ([str_replace('SyNtHeTiC-uId', 'retail-subaccount', $info), str_replace('example.com', 'other-placeholder.com', $info),
        str_replace('DomainNameID="123"', 'DomainNameID="0"', $info), str_replace('<Belongs-To>SyNtHeTiC-uId</Belongs-To>', '', $info)] as $unowned) {
        $wire->payloads['Info'] = $unowned; $before = count($wire->calls);
        same('unknown', $driver->$method('example.com', $context())->status, 'Private read refuses unproven ownership');
        same($before + 1, count($wire->calls), 'Unproven owner allows only identity read');
        same(ReadCommand::Info, end($wire->calls)[0], 'No private read dispatched for another owner');
    }
    $wire->payloads['Info'] = $info; $before = count($wire->calls);
    same('unknown', $driver->$method('example.com', $context(1))->status, 'Private read cannot bypass ownership budget');
    same($before + 1, count($wire->calls), 'Ownership consumes shared read budget');
    $wire->payloads['Expiry'] = '<RegistryExpDate>2027-04-03</RegistryExpDate>';
    $wire->payloads['Contacts'] = $contact; $before = count($wire->calls);
    $read = $driver->$method('example.com', $context(2));
    same('success', $read->status, 'Owned private read needs exactly identity plus named request');
    same($before + 2, count($wire->calls), 'No unrelated flag reads needed for private read');
    same($command, end($wire->calls)[0], 'Owned private read reaches exact named command');
    same('example.com', $read->facts()['name'], 'Private read retains proven name');
    same('123', $read->facts()['provider_reference'], 'Private read retains proven provider identity');
    same(true, $read->facts()['owned'], 'Private facts carry positive ownership marker');
}

// Renewal snapshots retain fresh identity/auto-renew without inventing omitted flags.
$wire->payloads['Info'] = $info; $wire->payloads['Renewal'] = '<RenewName>0</RenewName>';
$wire->payloads['Lock'] = '<Reg-Lock>1</Reg-Lock>';
$wire->payloads['Privacy'] = '<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>0</WPPSExists><WPPSEnabled>0</WPPSEnabled></GetWPPSInfo>';
$before = count($wire->calls); $narrow = $driver->readRenewalDomain('example.com', $context(2));
same([ReadCommand::Info, ReadCommand::Renewal], array_column(array_slice($wire->calls, $before), 0), 'Narrow renewal reads exactly fresh identity then auto-renew');
same([Disposition::Accepted, true, false, null, null, '123'], [$narrow->disposition, $narrow->evidence()->domain?->owned,
    $narrow->evidence()->domain?->providerAutoRenew, $narrow->evidence()->domain?->privacy,
    $narrow->evidence()->domain?->locked, $narrow->evidence()->domain?->providerReference], 'Omitted renewal flags remain independently unknown');
$before = count($wire->calls); $generic = $driver->readDomain('example.com', $context(4));
same([ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Lock, ReadCommand::Privacy], array_column(array_slice($wire->calls, $before), 0), 'Generic snapshot still fetches all flags');
same([false, false, true], [$generic->evidence()->domain?->providerAutoRenew, $generic->evidence()->domain?->privacy,
    $generic->evidence()->domain?->locked], 'Generic snapshot flags stay complete');
foreach (['<RenewName>?</RenewName>', '<RenewName>0</RenewName><auto-renew>1</auto-renew>'] as $unknown) {
    $wire->payloads['Renewal'] = $unknown;
    same(null, $driver->readRenewalDomain('example.com', $context(2))->evidence()->domain?->providerAutoRenew, 'Unknown/conflicting renewal flags stay unknown');
}
$wire->payloads['Renewal'] = '<RenewName>0</RenewName>';
foreach (['transport'] as $failure) {
    foreach ([ReadCommand::Renewal, ReadCommand::Lock, ReadCommand::Privacy] as $index => $failed) {
        $wire->failCommand = $failure === 'transport' ? $failed : null; $wire->rejectCommand = $failure === 'provider' ? $failed : null; $before = count($wire->calls);
        $failedRead = $driver->readDomain('example.com', $context());
        same([Disposition::Unknown, $failure === 'transport' ? SendState::PossiblySent : SendState::Sent, true, null, null, null], [$failedRead->disposition, $failedRead->sendState,
            $failedRead->evidence()->domain?->owned, $failedRead->evidence()->domain?->providerAutoRenew,
            $failedRead->evidence()->domain?->privacy, $failedRead->evidence()->domain?->locked], 'First failed generic prerequisite preserves identity and unknown flags');
        same(array_slice([ReadCommand::Info, ReadCommand::Renewal, ReadCommand::Lock, ReadCommand::Privacy], 0, $index + 2),
            array_column(array_slice($wire->calls, $before), 0), 'No generic flags after first failed prerequisite');
    }
}
$wire->rejectCommand = null;
$wire->failCommand = ReadCommand::Renewal; $before = count($wire->calls);
$failedRead = $driver->readRenewalDomain('example.com', $context());
same([Disposition::Unknown, SendState::PossiblySent, null], [$failedRead->disposition, $failedRead->sendState,
    $failedRead->evidence()->domain?->providerAutoRenew], 'Failed narrow renewal cannot authorize auto-renew off');
same([ReadCommand::Info, ReadCommand::Renewal], array_column(array_slice($wire->calls, $before), 0), 'Failed narrow renewal does no extra reads');
$wire->failCommand = null; $wire->cap = true;
try { $driver->readRenewalDomain('example.com', $context()); throw new LogicException('Expected typed cap'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused $limit) { same('call_cap_reached:1000', $limit->cause(), 'A refused read keeps the limit that stopped it'); }
$wire->cap = false;

require __DIR__.'/Support/enom-captured-audit.php';

$wire->payloads['Tlds']='<TLDList><TLD>com</TLD><TLD>xn--3ds443g</TLD><TLD>123</TLD><TLD>a.123</TLD></TLDList>';
same(['com'],$driver->catalogue($context())->facts()['tlds'],'Hostname-shaped unsupported endings remain skippable');
