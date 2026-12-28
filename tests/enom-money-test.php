<?php
// Synthetic scenarios ported from Enom 444f31c registrar-money/catalogue-contracts/renewal-admission.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Catalogue\Cost;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Expiry;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, AttemptEvidence, CostUnit, Discrepancy, Disposition, DriverResult, Environment,
    Evidence, ExpiryPrecision, Money, Query, QuoteEvidence, RenewalStatus,
    ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\{DispatchSeal, ExecutionRecord, PersistedExecution};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ProtocolResult, ReadCommand, ResponseParser, Transport, Environment as EnomEnvironment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, OrderCharge, Pricing, ReadAdapter};
$clock = new class implements Clock { public DateTimeImmutable $at; public function now(): DateTimeImmutable { return $this->at; } };
$clock->at = new DateTimeImmutable('2026-10-18T12:00:00Z');
$binding = new AccountBinding('enom', 1, Environment::Test, 'offline');
$context = fn (int $budget = 8) => requestContext($binding, CallConsumer::Staff, $clock, 3600, $budget);
$wire = new class implements Transport {
    public array $data = []; public array $calls = []; public bool $fail = false; public bool $reject = false; public ?ReadCommand $failCommand = null; public ?ReadCommand $rejectCommand = null;
    public function send(EnomEnvironment $environment, ReadCommand $command, #[\SensitiveParameter] array $parameters,
        #[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $token, int $timeoutMs): string
    {
        $this->calls[] = [$command, $parameters];
        if ($this->fail || $this->failCommand === $command) { throw new RuntimeException('private-token'); }
        if (str_starts_with($this->data[$command->name] ?? '', '<interface-response>')) { return $this->data[$command->name]; }
        return '<interface-response><Command>'.$command->value.'</Command><ErrCount>'.(($this->reject || $this->rejectCommand === $command) ? '1' : '0').'</ErrCount><Done>true</Done>'.($this->data[$command->name] ?? '').'</interface-response>';
    }
};
$driver = new Driver(new ReadAdapter($binding, 'offline', 'private-token', $wire), ['com']);
$query = new Query('example.com', Action::Register, 3);
$wire->data['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>8.9550</Price></ProductPrice>';
$quote = $driver->quote($query, $context());
same('26.8650', $quote->evidence()->quote?->cost?->amount, 'Selected-term annual rate multiplied exactly without rounding');
same(CostUnit::TermTotal, $quote->evidence()->quote?->unit, 'Neutral quote total has exact units');
same(null, $quote->evidence()->premium, 'Catalogue cost never proves ordinary-name eligibility');
same(['TLD' => 'com', 'ProductType' => 10, 'Years' => 2], end($wire->calls)[1], 'Three-year quote reads the documented two-to-four-year price bracket');
foreach([4=>2,5=>5]as$term=>$bucket){$driver->quote(new Query('example.com',Action::Register,$term),$context());same($bucket,end($wire->calls)[1]['Years'],'Direct quote selects the documented bracket at '.$term.' years');}
$cost = Cost::advisory($quote, $binding, $query, 'com', $clock->now());
same('26.8650', $cost->total, 'The order uses the exact quoted total');
same('2026-10-18T12:05:00+00:00', $cost->freshUntil->format(DATE_ATOM), 'Explicit local five-minute freshness');
$price = $driver->productPrice('com', 'register', 3, $context());
same('success', $price->status, 'Selected-term source read succeeds');
same('8.9550', Pricing::annual($price->facts()['price'] ?? null), 'Direct source rate mapping');
foreach (['0' => '0.0000', '0008.95' => '8.9500', '8.95000000' => '8.9500'] as $input => $expected) {
    same($expected, Pricing::annual((string) $input), 'Exact zero/padding normalization');
}
foreach ([1.2, null, '8.95000001', '8.95001', '-1', '1e2', '1,000', '1.000000000'] as $invalid) { same(null, Pricing::annual($invalid), 'Unsupported decimal fails closed'); }
foreach (['8.95000', '8.95000000', '8.95001', '8.95000001'] as $unsupported) {
    $wire->data['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>'.$unsupported.'</Price></ProductPrice>';
    same('unknown', $driver->productPrice('com', 'register', 3, $context())->status, 'Unsupported precision is failed read, never withdrawal');
}
$wire->data['ProductPrice'] = '<ProductPrice><ProductEnabled>false</ProductEnabled></ProductPrice>';
same('no_price', $driver->productPrice('com', 'register', 3, $context())->status, 'Source confirmed no-price alone withdraws');
same(Disposition::Unknown, $driver->quote($query, $context())->disposition, 'No-price is not a known zero quote');
$wire->fail = true;
same('unknown', $driver->productPrice('com', 'register', 3, $context())->status, 'Failed source read cannot withdraw a price');
$wire->fail = false; $wire->reject = true;
same('unknown', $driver->productPrice('com', 'register', 3, $context())->status, 'Rejected source read cannot withdraw a price');
$wire->reject = false;
$wire->data['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>0.0000</Price></ProductPrice>';
same('0.0000', Pricing::annual($driver->productPrice('com', 'renew', 1, $context())->facts()['price'] ?? null), 'Known annual zero survives');
$wire->data['ProductPrice'] = str_replace('</ProductPrice>', '<Currency>CAD</Currency></ProductPrice>', $wire->data['ProductPrice']);
same('unknown', $driver->productPrice('com', 'renew', 1, $context())->status, 'Currency contradiction cannot withdraw');
foreach ([['query' => new Query(reservedFixtureName('example.net'), Action::Register, 3)], ['currency' => 'CAD'], ['cost' => null], ['total' => '26.865001'],
    ['total' => '26.8651'], ['at' => $clock->now()->modify('+1 second')], ['until' => $clock->now()]] as $fault) {
    $q = $fault['query'] ?? $query; $at = $fault['at'] ?? $clock->now();
    $cost = array_key_exists('cost', $fault) ? null : new Money($fault['total'] ?? '26.8650', $fault['currency'] ?? 'USD');
    $bad = new DriverResult($binding, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged,
        new Evidence(quote: new QuoteEvidence($q, $cost, CostUnit::TermTotal, 'enom_product_price', $at, $fault['until'] ?? null)));
    try { Cost::advisory($bad, $binding, $query, 'com', $clock->now()); throw new LogicException('Expected refusal'); } catch (DomainException) {}
}
try { Cost::advisory($quote, new AccountBinding('enom', 2, Environment::Test, 'offline'), $query, 'com', $clock->now()); throw new LogicException('Expected binding refusal'); } catch (InvalidArgumentException) {}
// Replay the observed flat reply and empty Check currency through the real driver.
$captured = require __DIR__.'/Support/enom-captured-renewal.php';
$wire->data['Info'] = '<GetDomainInfo><DomainName DomainNameID="456">example.com</DomainName><Status><Belongs-To>offline</Belongs-To><Expiration>10/22/2027 5:00:00 AM</Expiration></Status></GetDomainInfo>';
$wire->data += $captured;
$capturedResult = $driver->renewalAssessment(new Query('example.com', Action::Renew, 1), $context(3));
same(Disposition::Accepted, $capturedResult->disposition, 'Captured flat renewal reply is accepted');
same(RenewalStatus::Ordinary, $capturedResult->evidence()->renewal, 'Captured future flat expiry establishes ordinary renewal');
same('8.9500', $capturedResult->evidence()->quote?->cost?->amount, 'Captured empty Check currency preserves exact one-year USD price');
$wire->data = array_diff_key($wire->data, $captured, ['Info' => true]);
$info = '<GetDomainInfo><DomainName DomainNameID="456">example.com</DomainName><Status><Belongs-To>offline</Belongs-To><Expiration>10/12/2028 11:14:00 PM</Expiration></Status></GetDomainInfo>';
$extend = '<Expiration>10/12/2028</Expiration><Price>8.95</Price><RegistrarHold>False</RegistrarHold><MaxExtension>8</MaxExtension>';
$check = '<Domains><Domain><Name>example.com</Name><RRPCode>211</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Prices><Currency/><Renewal>8.95</Renewal></Prices></Domain></Domains>';
$wire->data += ['Info' => $info, 'RenewalInfo' => $extend, 'Check' => $check];
$renew = new Query('example.com', Action::Renew, 2);
$wire->data['ProductPrice'] = '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>7.25</Price></ProductPrice>';
same(null, $driver->renewalAssessment($renew, $context(3))->evidence()->quote, 'Annual checks alone cannot price two years');
$result = $driver->renewalAssessment($renew, $context(4));
same(RenewalStatus::Ordinary, $result->evidence()->renewal, 'Owned precise future expiry and limits establish ordinary provider state');
same('14.5000', $result->evidence()->quote?->cost?->amount, 'Renewal uses the selected bracket rate for both years');
foreach(['<RegistrarHold>True</RegistrarHold>','<Price>99.00</Price>','<Currency>EUR</Currency>','<MaxExtension>1</MaxExtension>',''] as $wrapped) {
    $wire->data['RenewalInfo']=$extend.'<GetExtendInfo>'.$wrapped.'</GetExtendInfo>';
    $reply=(new ResponseParser)->parse(ReadCommand::RenewalInfo,'<interface-response><Command>GetExtendInfo</Command><ErrCount>0</ErrCount><Done>true</Done>'.$wire->data['RenewalInfo'].'</interface-response>');
    same(null,\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Renewal::limits($reply),'Wrapped renewal facts never supply flat limits');
    $assessment=$driver->renewalAssessment($renew,$context(4))->evidence();
    same(RenewalStatus::Unknown,$assessment->renewal,'Unsupported wrapped renewal evidence stays unknown');
    same(null,$assessment->quote,'Conflicting wrapped evidence never supplies a quote');
}
$wire->data['RenewalInfo']=$extend;
same('2028-10-13T06:14:00+00:00', $result->evidence()->domain?->expiry?->value, 'Pacific date reconciles against authenticated precise UTC next day');
same(ExpiryPrecision::Instant, $result->evidence()->domain?->expiry?->precision, 'No date precision lost');
foreach (['06:13:59' => true, '06:15:00' => true, '06:15:01' => false] as $time => $agrees) {
    $wire->data['RenewalInfo'] = str_replace('10/12/2028', '2028-10-13T'.$time.'Z', $extend);
    same($agrees ? RenewalStatus::Ordinary : RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal,
        'Renewal admits at most one minute of clock skew');
}
$wire->data['RenewalInfo'] = $extend;
foreach (['foreign' => str_replace('offline', 'other', $info), 'date' => str_replace('10/12/2028 11:14:00 PM', '10/12/2028', $info)] as $fault => $payload) {
    $wire->data['Info'] = $payload; $before = count($wire->calls);
    same(RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Unproved owner/date precision cannot establish renewal eligibility');
    if ($fault === 'foreign') { same($before + 1, count($wire->calls), 'No private follow-up for foreign ownership'); }
}
foreach (['2028-10-13T00:00:00Z', '2028-10-13T06:14:00Z', '2028-10-13T06:59:59.999999Z'] as $instant) {
    $wire->data['Info'] = str_replace('<Expiration>', '<Expiration utc="'.$instant.'">', $info);
    $result = $driver->renewalAssessment($renew, $context());
    same(RenewalStatus::Unknown, $result->evidence()->renewal, 'Unobserved UTC attribute cannot pass scalar-only expiry reconciliation');
    same(null, $result->evidence()->quote, 'Unproved expiry shape cannot establish complete renewal quote');
}
$wire->data['Info'] = str_replace('10/12/2028 11:14:00 PM', '2028-10-13T06:14:00.000001Z', $info);
same(RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Unsupported fractional expiry cannot be silently truncated');
$wire->data['Info'] = $info;
$wire->data['RenewalInfo'] = str_replace('10/12/2028', '2028-10-13T06:14:00Z', $extend)
    .'<GetExtendInfo><Expiration>10/14/2028</Expiration></GetExtendInfo>';
same(RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Conflicting wrapped expiry refuses before matching instant shortcut');
$wire->data['RenewalInfo'] = '<GetExtendInfo>'.$extend.'</GetExtendInfo>';
same(RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Unevidenced wrapped renewal reply stays unknown');
foreach ([str_replace('10/12/2028', '10/13/2028', $extend), str_replace('False', 'unknown', $extend),
    $extend.'<RegistryExpDate>2028-10-12T08:00:00Z</RegistryExpDate>'] as $bad) {
    $wire->data['RenewalInfo'] = $bad;
    same(RenewalStatus::Unknown, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Conflicting expiry/unknown hold never ordinary');
}
foreach (['<Currency>CAD</Currency>', '<Currency/>', '<Currency>?</Currency>', '<Currency>USD</Currency><Currency>USD</Currency>'] as $currency) {
    $wire->data['RenewalInfo'] = $extend.$currency;
    same(null, $driver->renewalAssessment($renew, $context())->evidence()->quote, 'Malformed or conflicting flat currency stays unknown');
}
$wire->data['RenewalInfo'] = $extend;
$wire->data['Check'] = str_replace('<Currency/>', '<Currency>CAD</Currency>', $check);
same(null, $driver->renewalAssessment($renew, $context())->evidence()->quote, 'Foreign currency is not USD quote');
$wire->data['Check'] = str_replace('<Renewal>8.95', '<Renewal>9.95', $check);
same(null, $driver->renewalAssessment($renew, $context())->evidence()->quote, 'Contradictory annual prices remain unknown');
$wire->data['Check'] = $check;
$failed = $driver->quote($renew, $context(1));
same(Disposition::Unknown, $failed->disposition, 'Required renewal read budget failure is Unknown');
same(RenewalStatus::Unknown, $failed->evidence()->renewal, 'Budget exhaustion cannot authorize renewal');
foreach ([['8', '1', RenewalStatus::Ineligible], ['False', 'True', RenewalStatus::Ineligible]] as [$from, $to, $status]) {
    $wire->data['RenewalInfo'] = str_replace($from, $to, $extend);
    foreach ([null, ReadCommand::ProductPrice, ReadCommand::Check] as $wire->rejectCommand) {
        same($status, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'A refused term or an unexpired hold decides, even when no price can be read');
    }
}
$wire->rejectCommand = null;
$wire->data['RenewalInfo'] = str_replace('8.95', '100000000.00', $extend);
$wire->data['Check'] = str_replace('8.95', '100000000.00', $check);
same(null, $driver->renewalAssessment($renew, $context())->evidence()->quote, 'Oversized price is unknown cost without arithmetic exception');
$wire->data['RenewalInfo'] = $extend; $wire->data['Check'] = $check;
$clock->at = new DateTimeImmutable('2028-10-14T12:00:00Z');
$wire->data['Expired'] = '<DomainCount>1</DomainCount><DomainDetail><DomainName>example.com</DomainName><DomainNameID>456</DomainNameID><Status>Expired</Status><Expiration-Date>10/12/2028</Expiration-Date></DomainDetail>';
same(RenewalStatus::Ineligible, $driver->renewalAssessment($renew, $context())->evidence()->renewal, 'Grace is one year only');
$annual = new Query('example.com', Action::Renew, 1);
same(RenewalStatus::Grace, $driver->renewalAssessment($annual, $context(5))->evidence()->renewal, 'Exact expired listing corroborates grace');
foreach ([str_replace('10/12/2028', '10/13/2028', $wire->data['Expired']), str_replace('456', '457', $wire->data['Expired']), str_replace('Expired', 'Unknown', $wire->data['Expired']), ''] as $bad) {
    $saved = $wire->data['Expired']; $wire->data['Expired'] = $bad;
    same(RenewalStatus::Unknown, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Unknown/restorable/foreign listing never grace');
    $wire->data['Expired'] = $saved;
}
expect(str_contains($wire->data['Expired'], '<Status>Expired</Status>'), 'Status replacement fixture must contain the real status field');
foreach (['RGP', 'Redemption', 'RedemptionPeriod', 'Restorable'] as $state) {
    $saved = $wire->data['Expired']; $wire->data['Expired'] = str_replace('<Status>Expired</Status>', '<Status>'.$state.'</Status>', $saved);
    same(RenewalStatus::Redemption, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Exact restoration inventory is distinct from grace');
    $wire->data['Expired'] = $saved;
}
$saved = $wire->data['Expired'];
$wire->data['Expired'] = str_replace('<Status>Expired</Status>', '<Status>Extended RGP</Status>', $saved);
same(RenewalStatus::ExtendedRedemption, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Documented Extended RGP requires separate support handling');
$wire->data['Expired'] = $saved;
$wire->data['RenewalInfo'] = str_replace('False', 'True', $extend);
same(RenewalStatus::Grace, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Expired grace can retain hold as in source admission');
$wire->data['RenewalInfo'] = $extend;
foreach (['2028-10-12T23:30:00-07:00', '2028-10-13T06:30:00Z'] as $instant) {
    $clock->at = new DateTimeImmutable($instant);
    same(RenewalStatus::Grace, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Same expired instant reads inventory in local and UTC clock zones');
}
$saved = $wire->data['Expired'];
$wire->data['Expired'] = '<DomainCount>201</DomainCount>'.str_repeat('<DomainDetail><DomainName>example.com</DomainName></DomainDetail>', 201);
same(RenewalStatus::Unknown, $driver->renewalAssessment($annual, $context())->evidence()->renewal, 'Over-budget expired inventory never establishes grace');
$wire->data['Expired'] = $saved;
foreach ([ReadCommand::RenewalInfo, ReadCommand::Check, ReadCommand::Expired] as $command) {
    $wire->failCommand = $command;
    same(Disposition::Unknown, $driver->quote($annual, $context())->disposition, 'Every required renewal read failure reports Unknown');
}
$wire->failCommand = null;
foreach (['transport', 'provider'] as $failure) {
    foreach ([ReadCommand::RenewalInfo, ReadCommand::Expired, ReadCommand::Check] as $index => $failed) {
        $wire->failCommand = $failure === 'transport' ? $failed : null; $wire->rejectCommand = $failure === 'provider' ? $failed : null; $before = count($wire->calls);
        $result = $driver->renewalAssessment($annual, $context());
        same([Disposition::Unknown, $failure === 'transport' ? SendState::PossiblySent : SendState::Sent, RenewalStatus::Unknown, null, null],
            [$result->disposition, $result->sendState, $result->evidence()->renewal, $result->evidence()->quote, $result->evidence()->domain],
            'First failed renewal prerequisite preserves unresolved result without financial proof');
        same(array_slice([ReadCommand::Info, ReadCommand::RenewalInfo, ReadCommand::Expired, ReadCommand::Check], 0, $index + 2),
            array_column(array_slice($wire->calls, $before), 0), 'Failed renewal prerequisite stops before expired inventory/Check follow-ups');
    }
}
$wire->failCommand = null; $wire->rejectCommand = null;
$execution = new PersistedExecution($binding, new Query('example.com', Action::Register, 1), 'original', Disposition::Accepted, SendState::Sent, '9001');
$attempt = fn (Action $action = Action::Register, ?Money $expected = null, ExecutionRecord $record = ExecutionRecord::Recorded) => new AttemptEvidence(
    $binding, new Query('example.com', $action, 1), 'original', 1, $record, SendState::Sent, $clock->now(), $clock->now(),
    expectedCharge: $expected, seal: DispatchSeal::Sealed, providerReference: '9001');
$header = ['orderid' => '9001', 'result' => 'true', 'orderbillamount' => '$8.95', 'billdate' => '11/7/2026 5:40:05 AM',
    'orderdetail' => ['description' => 'example.com', 'producttype' => 'Register', 'quantity' => '1', 'status' => 'Successful', 'orderstatus' => 'Closed', 'amountpaid' => '8.95', 'expirydatetime' => '11/7/2027 5:37:00 AM']];
$order = fn (array $h) => new ProtocolResult('success', data: ['order' => $h]);
$instant=$header['orderdetail']['expirydatetime'];
$info=new ProtocolResult('success',data:['getdomaininfo'=>['status'=>['expiration'=>$instant]]]);
foreach ([$header['orderdetail'],[$header['orderdetail']]] as $detail) {
    $extend=new ProtocolResult('success',data:['expiration'=>$instant,'order'=>['orderdetail'=>$detail]]);
    same(null,Expiry::reconcile($extend,Expiry::read($info),$info),'An order expiry is never the scalar GetExtendInfo reply');
}
$candidate = OrderCharge::read($attempt(), $execution, $order($header));
same('8.95', $candidate?->charge?->amount, 'Single exact closed item proves actual USD charge');
same('2026-11-07T12:40:05+00:00', $candidate?->processedAt?->value, 'Enom TEST BillDate is read as Mountain time');
// Both order fields accept exactly one optional dollar sign, independently.
foreach (['8.95', '$8.95'] as $total) {
    foreach (['8.95', '$8.95'] as $paid) {
        $data = $header; $data['orderbillamount'] = $total; $data['orderdetail']['amountpaid'] = $paid;
        same('8.95', OrderCharge::read($attempt(), $execution, $order($data))?->charge?->amount,
            'Order dollar acceptance: '.$total.' / '.$paid);
    }
}
foreach (['double_dollar' => '$$8.95', 'bare_dollar' => '$', 'leading_space' => ' $8.95',
    'negative_prefix' => '-$8.95', 'negative_amount' => '$-8.95', 'trailing_dollar' => '8.95$',
    'null' => null, 'integer' => 895, 'float' => 8.95, 'boolean' => true, 'array' => ['8.95'], 'object' => new stdClass] as $case => $invalid) {
    foreach (['amountpaid', 'orderbillamount'] as $field) {
        $data = $header;
        if ($field === 'amountpaid') { $data['orderdetail'][$field] = $invalid; }
        else { $data[$field] = $invalid; }
        same(null, OrderCharge::read($attempt(), $execution, $order($data)), 'Order dollar refusal: '.$field.' / '.$case);
    }
}
foreach (['amountpaid', 'orderbillamount'] as $field) {
    $data = $header;
    if ($field === 'amountpaid') { $data['orderdetail'][$field] = '$9.95'; }
    else { $data[$field] = '$9.95'; }
    same(null, OrderCharge::read($attempt(), $execution, $order($data)), 'Order dollar mismatch: '.$field);
}
same(null, Pricing::cents('$8.95'), 'Order dollar decoration never loosens quote parsing');
foreach (['orderid' => '9002', 'result' => 'false', 'orderbillamount' => '$9.95', 'currency' => 'EUR', 'orderdetail' => [$header['orderdetail'], $header['orderdetail']]] as $field => $value) {
    same(null, OrderCharge::read($attempt(), $execution, $order(array_replace($header, [$field => $value]))), 'Ambiguous header/split order has unknown charge');
}
foreach ([['description', reservedFixtureName('example.net')], ['producttype', 'Domain'], ['quantity', '2'], ['status', 'Failed'], ['orderstatus', 'Open'],
    ['amountpaid', '8.950'], ['currency', '']] as [$field, $value]) {
    $bad = $header; $bad['orderdetail'][$field] = $value;
    same(null, OrderCharge::read($attempt(), $execution, $order($bad)), 'Unbound/ambiguous item never charge proof');
}
foreach ([ExecutionRecord::Absent, ExecutionRecord::RecordedNull] as $record) { same(null, OrderCharge::read($attempt(record: $record), $execution, $order($header)), 'Absent/null execution cannot confirm charge'); }
foreach (['11/1/2026 1:30:00 AM', '3/8/2026 2:30:00 AM', '11/7/2026 5:40 AM', '2/30/2026 5:40:00 AM'] as $date) {
    $bad = $header; $bad['billdate'] = $date;
    same(null, OrderCharge::read($attempt(), $execution, $order($bad))?->processedAt, 'Ambiguous/nonexistent/calendar-invalid/minute-only billing time cannot prove original instant');
}
$transferOrder = static function (?string $expiry, string $expiration = '', bool $list = false) use ($header, $attempt): ?array {
    $order = $header; $order['orderdetail'] = ['producttype' => 'Transfer', 'expirydatetime' => $expiry] + $header['orderdetail'];
    if ($expiry === null) { unset($order['orderdetail']['expirydatetime']); }
    if ($list) { $order['orderdetail'] = [$order['orderdetail']]; }
    $reply = new ProtocolResult('success', data: ['expiration' => $expiration, 'order' => $order]);
    $proof = OrderCharge::candidate($attempt(Action::Transfer), $reply);
    return $proof ? [$proof->charge?->amount, $proof->afterExpiry?->value] : null;
};
$valid = '11/7/2027 5:37:00 AM';
same(['8.95', '2027-11-07T13:37:00+00:00'], $transferOrder($valid), 'An empty expiration leaves the transfer item expiry intact');
same([['8.95', null], ['8.95', null], null], array_map($transferOrder, [null, '', '13/45/2027 5:37:00 AM']), 'A transfer order may name no expiry, but not an unreadable one');
same(null, $transferOrder($valid, '2027-11-08'), 'Conflicting transfer expiries cannot prove a charge');
same([$transferOrder($valid), null], [$transferOrder($valid, list:true), $transferOrder($valid, '2027-11-08', list:true)],
    'A singleton transfer list also requires agreement between the item expiry and the other dates');
$renewHeader = $header; $renewHeader['orderdetail']['producttype'] = 'Renew';
same('8.95', OrderCharge::read($attempt(Action::Renew), new PersistedExecution($binding, new Query('example.com', Action::Renew, 1), 'original', Disposition::Accepted, SendState::Sent, '9001', 'ordinary'), $order($renewHeader))?->charge?->amount, 'Exact Extend/Renew pair accepted');
same('8.95', OrderCharge::read($attempt(Action::Renew), new PersistedExecution($binding, new Query('example.com', Action::Renew, 1), 'original', Disposition::Accepted, SendState::Sent, '9001', 'grace'), $order($renewHeader))?->charge?->amount, 'Explicit grace execution requires the same exact singleton Renew charge evidence');
same(null, OrderCharge::read($attempt(Action::Renew), new PersistedExecution($binding, new Query('example.com', Action::Renew, 1), 'original', Disposition::Accepted, SendState::Sent, '9001'), $order($renewHeader)), 'Unknown renewal mode cannot invent an ordinary charge contract');
same(null, OrderCharge::read($attempt(Action::Renew), $execution, $order($renewHeader)), 'Retained registration cannot authorize a renewal charge');
$wire->data['Order'] = '<Order><OrderID>9001</OrderID><Result>true</Result><OrderBillAmount>$8.95</OrderBillAmount><OrderDetail><Description>example.com</Description><ProductType>Register</ProductType><Quantity>1</Quantity><Status>Successful</Status><OrderStatus>Closed</OrderStatus><AmountPaid>8.95</AmountPaid></OrderDetail></Order>';
$result = $driver->orderCharge($attempt(expected: new Money('8.9400', 'USD')), $execution, $context(1));
same(Disposition::AcceptedWithDiscrepancy, $result->disposition, 'Actual versus authorized cost discrepancy retained');
same([Discrepancy::Charge], $result->discrepancies, 'Charge discrepancy is explicit');
same('8.95', $result->evidence()->charge?->amount, 'Actual charge never replaced by quote');
same(['OrderID' => '9001'], end($wire->calls)[1], 'Only named read for captured order');
$summary = json_encode($result).print_r($result, true).var_export((array) $result, true);
foreach (['example.com', '8.95', '9001', 'private-token'] as $private) { expect(!str_contains($summary, $private), 'Private charge evidence excluded from summaries'); }
echo "Enom money: exact terms, no-price versus failure, renewal evidence and bound actual charges passed.\n";
