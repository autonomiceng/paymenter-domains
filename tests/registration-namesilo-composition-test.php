<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-base.php';
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrationTransport;
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, DriverResult, Money, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, ContactStepRetries};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\ProfileAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, PurchaseSendState};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client, Driver};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, TransportResponse};
$makeEngine($binding,$exchange);
$attacker = new class extends RegistrationTransport {
    public function attack($target, $op, $ctx): DriverResult { return $target->sendRegistration($op, $ctx, [], 'https://ote.namesilo.com/apibatch', 25000); }
    protected function sendRegistration(AdmittedOperation $o, RequestContext $c, array $p, string $s, int $t): DriverResult { throw new LogicException; }
};
$forged = new AdmittedOperation($binding, new Query('forged-placeholder.com', Action::Register, 1), 'forged', 'claim', 1, 'funding', str_repeat('a', 64), new Money('1.00', 'USD'));
$ctx = new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+25 seconds'), new RequestBudget(10), $clock);
$before = $registration->calls; commerceReject(fn () => $attacker->attack($protocol, $forged, $ctx)); same($before, $registration->calls, 'NameSilo sibling guard makes zero calls');
foreach (['different', 'missing', 'closure', 'account', 'registrar'] as $mode) {
    $features = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(registration: true); $makeEngine($binding, $exchange, $features);
    $other = offlineRegistrationProfiles($binding, $claims, $clock, $exchange);
    if ($mode === 'different') { $protocol = new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration($binding, $other, $exchange); }
    if ($mode === 'account') { $protocol = new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration(new \Paymenter\Extensions\Servers\Domains\Data\AccountBinding('namesilo', $binding->serverId, $binding->environment, 'other-account'), $profiles, $exchange); }
    if ($mode === 'registrar') { $protocol = new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($bindingFor(0), $exchange); }
    if ($mode === 'closure') { $acceptance = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($binding, true, true, 25, static fn ($op) => $profiles->hasProof($op),catalogue: $GLOBALS['caps']??null); }
    $fresh = new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight($freshBindings, $features, $acceptance, $mode === 'missing' ? null : $profiles);
    $bridge = new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding, $features, $acceptance, static function () use (&$engine) { return $engine; }, $protocol);
    $engine = new \Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations($claims, $fresh, $bridge, $clock);
    $op = $nsNew(placeholderComFixtureName('profile-composition-'.$mode.'-placeholder.com')); $before = $registration->calls;
    commerceReject(fn () => $engine->execute($op->id)); same(null, $op->fresh()->acquisitionAttempt()?->attempt(), 'Profile composition refused before claim');
    same($before, $registration->calls, 'Mismatched profile composition makes zero calls');
}
$makeEngine($binding, $exchange); $op = $nsNew(placeholderComFixtureName('missing-servers-placeholder.com')); $before = $registration->calls;
// A new order starts on NameSilo's own nameservers, so this one has them taken away.
$op->update(['payload' => ['nameservers' => []] + $op->payload]);
$result = $engine->execute($op->id); same($op->state, $result->state, 'Missing desired setup remains editable before claim');
same(null, $result->acquisitionAttempt()?->attempt(), 'Missing desired servers consume no acquisition attempt');
same($op->safe_code, $result->safe_code, 'No unrecoverable hold is invented before owner setup');
same($before, $registration->calls, 'No profile or purchase without desired servers');

// Each registration needs its own charge in NameSilo TEST history, even when the contact ID repeats.
config(['domains.namesilo_account.environment' => 'test']);
$history = new class implements DeadlineTransport {
    public string $number, $date, $name, $expiry;
    public function send($e, $c, $r, string $key): TransportResponse { throw new LogicException; }
    public function sendWithin($e, $c, $r, string $key, int $ms): TransportResponse {
        $order = ['order_number' => $this->number, 'order_date' => $this->date, 'method' => 'Account Funds', 'total' => '6.00'];
        $reply = match ($r->command) {
            'listOrders' => ['order' => [$order]],
            'orderDetails' => $order + ['order_details' => [['description' => $this->name.' - Registration',
                'years_qty' => '1', 'price' => '6.00', 'status' => 'Processed', 'subtotal' => '6.00']]],
            'getDomainInfo' => ['created' => substr($this->date, 0, 10), 'expires' => $this->expiry,
                'status' => 'Active', 'locked' => 'Yes', 'private' => 'Yes', 'auto_renew' => 'No'],
            default => throw new LogicException('Only order and ownership reads permitted'),
        };
        return new TransportResponse(200, json_encode(['request' => ['operation' => $r->command], 'reply' => ['code' => 300, 'detail' => 'success'] + $reply]));
    }
};
$readers = new RegistrarRegistry;
$readers->register('namesilo', ['token'], $verifier, fn ($b, $c) => new Driver(new Client($b, $c['token'], $history), ['renew'], $clock, 120),
    authenticator: new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {
        public function authenticate(\Paymenter\Extensions\Servers\Domains\Data\Environment $environment, array $credentials): void { /* Synthetic local authentication. */ }
    });
$reconcile = new OperationReconciliation($claims, new AccountBindings($readers), $clock);
$complete = static function (Operation $op, string $number) use ($history, $reconcile, $clock, $assertRetained): void {
    $assertRetained($op, []);
    $sent = new DateTimeImmutable($op->acquisitionAttempt()->attempt()['dispatch_attempted_at']);
    $history->date = $sent->setTimezone(new DateTimeZone('UTC'))->modify('+1 second')->format('Y-m-d H:i:s');
    $history->expiry = $sent->modify('+1 year')->format('Y-m-d');
    $history->name = $op->domain->domain;
    $history->number = $number;
    $clock->instant = $clock->now()->modify('+600 seconds');
    $done = $reconcile->run($op->id);
    same(['succeeded', 'active', $number, '6.00'], [$done->state, $done->domain->status, $done->provider_order_id,
        $done->cost['actual']['amount'] ?? null], 'Own charge and ownership complete this paid registration');
};
$listed = true;
$wire = static function ($origin, $command, $params, $timeout) use ($exchange, &$listed): string {
    $body = $exchange($origin, $command, $params, $timeout);
    if ($command === 'registerDomain') {
        $reply = json_decode($body, true);
        $reply['reply']['order_amount'] = '6.00';
        return json_encode($reply);
    }
    return !$listed && $command === 'contactList' && $params !== []
        ? '{"request":{"operation":"contactList"},"reply":{"code":300,"contact":[]}}' : $body;
};
$makeEngine($binding, $wire);
$registration->calls = [];
$first = $runRegistration($nsNew(placeholderComFixtureName('profile-first-placeholder.com')));
same(['contactAdd', 'contactList', 'registerDomain', 'getDomainInfo'], $registration->calls, 'First order verifies and buys once');
$complete($first, '901');
$proof = ProfileAttempt::load($first->id);
same('verified', $proof->state(), 'First order has its own profile proof');

// The second add returns the same ID, but its listing is empty until the last scheduled check.
$registration->id = (int) $proof->providerId - 1;
$registration->calls = [];
$listed = false;
$makeEngine($binding, $wire);
$op = $nsNew(placeholderComFixtureName('profile-composition-recovery-placeholder.com'));
$held = $runRegistration($op)->fresh();
$send = OperationAttempts::purchaseSend($held);
same(['held', ContactProfileHold::CODE, null], [$held->state, $held->safe_code, \Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::worker($held)], 'Preflight refusal saves its contact hold');
same(PurchaseSendState::Released, $send->state, 'Preflight refusal releases the unsealed purchase worker');
same(null, $held->acquisitionAttempt()?->reply(), 'No purchase reply is invented on a contact refusal');
same(['contactAdd', 'contactList'], $registration->calls, 'Contact refusal reaches no purchase');
same('created', ProfileAttempt::load($held->id)->state(), 'Contact ledger retains the received create reply');

$dispatch = new RuntimeDispatch($clock);
$expected = ['contactAdd', 'contactList'];
foreach (ContactStepRetries::WAITS as $index => $wait) {
    same(null, $dispatch->route($held, false), 'A scheduled contact read waits for its due time');
    $clock->instant = $clock->now()->modify('+'.$wait.' seconds');
    same('acquisition', $dispatch->route($held, false)[2] ?? null, 'The due check queues the original order');
    $listed = $index === array_key_last(ContactStepRetries::WAITS);
    $makeEngine($binding, $wire);
    $held = $engine->execute($held->id)->fresh();
    $expected[] = 'contactList';
    if (!$listed) {
        same($expected, $registration->calls, 'No early purchase or repeated add');
        same('created', ProfileAttempt::load($held->id)->state(), 'First order proof cannot authorize the second purchase');
    }
}
same([...$expected, 'registerDomain', 'getDomainInfo'], $registration->calls, 'Final check verifies the saved contact before one purchase');
$complete($held, '902');
$second = ProfileAttempt::load($held->id);
same(['verified', $proof->providerId], [$second->state(), $second->providerId], 'Second order verifies the same ID');
expect($second->observedAt > $proof->observedAt && $second->facts->token->attemptId !== $proof->facts->token->attemptId,
    'Each purchase has its own dated proof and contact reply');
$nativeSuccessful=true;echo "Native NameSilo registration scenario passed.\n";
