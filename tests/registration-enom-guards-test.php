<?php
// Enom registration: forged composition never sends and an unsure purchase recovers; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/registration-enom.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrationTransport;
use Paymenter\Extensions\Servers\Domains\Data\Action;
use Paymenter\Extensions\Servers\Domains\Data\DriverResult;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Data\Query;
use Paymenter\Extensions\Servers\Domains\Data\RequestBudget;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
$cases = [];
$cases['composition'] = static function () use (&$makeEngine, &$binding, &$exchange, &$attacker, &$target, &$op, &$ctx, &$o, &$c, &$p, &$s, &$t, &$forged, &$clock, &$before, &$registration, &$protocol, &$new, &$bridge, &$fresh, &$acceptance, &$engine, &$claims, &$preflight, &$features, &$rogue, &$accepted, &$result, &$runRegistration): void {
    $makeEngine($binding,$exchange);
    // Protected scope is shared by sibling subclasses: concrete guard must reject before the first port call.
    $attacker = new class extends RegistrationTransport {
        public function attack($target, $op, $ctx): DriverResult { return $target->sendRegistration($op, $ctx, [], 'https://resellertest.enom.com/interface.asp', 25000); }
        protected function sendRegistration(AdmittedOperation $o, RequestContext $c, array $p, string $s, int $t): DriverResult { throw new LogicException; }
    };
    $forged = new AdmittedOperation($binding, new Query(reservedFixtureName('forged.example.com'), Action::Register, 1), 'forged', 'claim', 1, 'funding', str_repeat('a', 64), new Money('1.00', 'USD'));
    $ctx = new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+25 seconds'), new RequestBudget(10), $clock);
    $before = $registration->calls; commerceReject(fn () => $attacker->attack($protocol, $forged, $ctx)); same($before, $registration->calls, 'Sibling forged descriptor has zero wire calls');
    // Gate identity is mandatory before claim, not just equal gate values.
    $makeEngine($binding, $exchange); $op = $new('composition.example.com');
    commerceReject(fn () => $bridge->requireComposition($fresh, new WriteFeatures(registration: true), $acceptance, $protocol));
    commerceReject(fn () => $bridge->requireComposition($fresh, new WriteFeatures(registration: true), new WriteAcceptance($binding, true, true, 25,catalogue: $GLOBALS['caps']??null), $protocol));
    $engine = new DomainOperations($claims, $preflight, $bridge, $clock);
    commerceReject(fn () => $engine->execute($op->id)); same(null, $op->fresh()->acquisitionAttempt()?->attempt(), 'Synthetic preflight cannot authorize protocol');
    try { $engine->consume($forged, $ctx, null); expect(false, 'Null acceptance prohibited'); } catch (TypeError) {}
    // A non-bridge writer cannot route a real protocol through an otherwise valid engine grant.
    $features = new WriteFeatures(registration: true); $makeEngine($binding, $exchange, $features);
    $rogue = new class($protocol, $features, $acceptance) implements \Paymenter\Extensions\Servers\Domains\Contracts\AdmittedRegistrarDriver {
        public $engine;
        public function __construct(private $protocol, private $features, private $accepted) {}
        public function register(AdmittedOperation $op, RequestContext $ctx): DriverResult { return $this->protocol->register($op, $ctx, $this->engine, $this->features, $this->accepted); }
        public function transferIn(AdmittedOperation $op, RequestContext $ctx): DriverResult { throw new LogicException; }
        public function renew(AdmittedOperation $op, RequestContext $ctx): DriverResult { throw new LogicException; }
    };
    $engine = new DomainOperations($claims, $fresh, $rogue, $clock); $rogue->engine = $engine;
    $before = $registration->calls; $result = $runRegistration($new('rogue-writer.example.com'));
    same('uncertain', $result->state, 'Refused production composition stays sealed'); same($before, $registration->calls, 'Nonbridge writer sends zero requests');
    echo "Enom registration scenario passed.\n";
};
$cases['recovery'] = static function () use (&$registration, &$makeEngine, &$binding, &$exchange, &$op, &$new, &$money, &$nativeMoney, &$result, &$runRegistration, &$observation, &$reconcile, &$calls, &$engine, &$original, &$purchases, &$reuseOperationCatalogue, &$user, &$clock, &$wire, &$state, &$env, &$command, &$parameters, &$uid, &$token, &$timeoutMs, &$s, &$hook, &$expiry, &$item, &$data, &$ns, &$registry, &$verify, &$e, &$c, &$fixtureEnding, &$readBindings, &$claims, &$caps, &$ports, &$fundedRegistration, &$restoredRegistration, &$prepare, &$name, &$mode, &$nameservers, &$refreshCatalogue, &$preflight, &$fixtureTimer, &$claimed, &$domain, &$ctx, &$sealed, &$freshOperation, &$installedFixture, &$fixtureActivation, &$fixtureEnvironment, &$activeCommerceFixture, &$fixtureRegistrars, &$fixtureNameSiloLocal, &$useFundedRegistration, &$now, &$transfers, &$transferCheck, &$eligibility, &$bindings, &$offers, &$admission, &$native, &$invoiceBinding, &$restoredOperation, &$key, &$value, &$product, &$tlds, &$installed, &$paid, &$setup, &$action, &$term, &$code, &$fixtureSendCount, &$runtime, &$previous, &$cart, &$legacyContacts, &$checkout, &$sends, &$complimentary, &$pay, &$request, &$submit, &$rows, &$table, &$row, &$during, &$fail, &$supported, &$ageSeconds, &$premium, &$freshSeconds, &$cost, &$context, &$writer, &$blockedUntil, &$disabled, &$reservations, &$ready, &$last, &$consume, &$wrongBinding, &$disposition, &$saved, &$answer, &$assertNoSend, &$before, &$fixtureOffers, &$body, &$staff, &$account, &$q, &$rev, &$transfer, &$storefront, &$fixture, &$server, &$b, &$costs, &$identity, &$credentials, &$tld, &$prices, &$retained, &$terms, &$price, &$intent, &$covered, &$kind, &$invoice, &$reason, &$invoiceStatus, &$wait, &$label, &$total, &$settled, &$policy, &$paidAt, &$utc, &$at, &$audit, &$old, &$net, &$amount, &$expected, &$observed, &$actual, &$operationId, &$query, &$steps, &$operation, &$cookies, &$cookiePath, &$queued, &$componentStack, &$established, &$payment, &$page, &$required, &$params, &$beforeOrderId, &$legacy, &$contact, &$plan, &$owner, &$status, &$hosting, &$service, &$site, &$example, &$parsed, &$eligible, &$activation, &$environment, &$ending, &$active, &$authorize, &$registrars, &$nameSiloLocal, &$identities, &$standard, &$snapshot, &$catalogue, &$runtimePorts, &$reads, &$verifier, &$factory, &$driver, &$review, &$role, &$actor, &$class, &$n, &$a, &$first, &$changes, &$call, &$caller, &$until, &$t, &$p, &$reset, &$template, &$r, &$producer, &$after, &$due, &$accounts, &$limit, &$out, &$operationSnapshot, &$prefix, &$seeded, &$path, &$baseline, &$connection, &$pdo, &$sql, &$objects, &$object, &$models, &$model, &$restores, &$consumed, &$schema, &$fallbacks, &$selection, &$register, &$target, &$revision, &$actions, &$port, &$stops, &$raw, &$f, &$endings, &$known, &$facts, &$rates, &$rate, &$beforeRead, &$reconciliationReferences, &$transferable, &$readClaims, &$capabilities, &$response, &$method, &$milliseconds, &$read, &$attempt, &$instant, &$start, &$count, &$begin, &$end, &$doc, &$list, &$fields, &$ids, &$date, &$id, &$payload, &$root, &$fragment, &$bill, &$years, &$placed): void {
    // One real bridge Purchase requests three years; both response and later owned readback prove only one.
    require __DIR__.'/Support/reconciliation-fixture.php';
    $registration->mode = 'clean'; $registration->calls = []; $registration->purchases = []; $makeEngine($binding, $exchange);
    $op = $new('three-year-short-readback.example.com', term: 3); $money = $nativeMoney();
    $result = $runRegistration($op);
    same([3], array_column($registration->purchases, 'NumYears'), 'order.once: M8 exactly one Purchase requests the paid three-year term');
    same(['pending', 'registration_evidence_required', '2027-10-18'],
        [$result->state, $result->safe_code, ($result->acquisitionAttempt()?->attempt() ?? [])['registration']['response_expiry']], 'M8 short Purchase remains financially unresolved');
    $observation->name = $op->domain->domain; $observation->years = 3; $observation->expiryYears = 1; $observation->reference = '1234';
    same($result->acquisitionAttempt()?->reply()['evidence']['evidence']['registration']['orderReference'], $observation->reference, 'Observed order matches the Purchase response');
    $result = $reconcile->run($op->id);
    same([\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Renewal,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Lock,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Privacy,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Expiry,
        \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Order], $observation->calls,
        'M8 original order and dedicated one-year expiry are actually observed');
    same(['pending', 'registration_evidence_required', 'original_attempt_unresolved', null, null, null, null, $op->domain->domain],
        [$result->state, $result->safe_code, $result->policy['reconciliation']['reason'], $result->confirmed_expires_at,
            $result->domain->provider_expires_at, $result->domain->renewal_policy['billing_anchor'] ?? null,
            $result->cost['actual'] ?? null, $result->domain->reservation_name], 'M8 one-year readback cannot confirm three years or release the name');
    $calls = [$registration->reads, $registration->calls, $observation->calls]; $engine->execute($op->id);
    same([$calls, $money], [[$registration->reads, $registration->calls, $observation->calls], $nativeMoney()], 'M8 unresolved short term cannot replay or change native finance');
    // The real Purchase retained an ID but no expiry: later reads must settle without another Purchase.
    $registration->mode = 'missingexpiry'; $registration->calls = []; $makeEngine($binding, $exchange);
    $op = $new('captured-missing-expiry.example.com'); $result = $runRegistration($op);
    same('missing', $result->acquisitionAttempt()?->reply()['evidence']['evidence']['registration']['expiryIssue'], 'Missing expiry stores only its bounded reason');
    $original = $result->acquisitionAttempt()?->attempt(); $purchases = count($registration->purchases);
    $observation->name = $op->domain->domain; $observation->years = 1; $observation->expiryYears = null; $observation->reference = '1234';
    // Registration preflight authorized USD 6.00; later order proof must match it exactly.
    $observation->fault = 'captured-charge';
    $result = $reconcile->run($op->id);
    same('succeeded', $result->state, 'Captured unknown/sent Purchase recovers from its exact full order proof');
    same('unknown', $result->acquisitionAttempt()?->reply()['evidence']['execution']['disposition'], 'Recovery preserves the original classification');
    same($original, array_diff_key($result->acquisitionAttempt()?->attempt(), ['reconciliation' => true]), 'Recovery preserves the seal and original reply facts');
    $engine->execute($op->id); $reconcile->run($op->id);
    same($purchases, count($registration->purchases), 'Captured recovery never repeats Purchase');


    echo "Enom registration scenario passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
