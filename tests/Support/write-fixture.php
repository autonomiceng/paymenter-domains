<?php
// Synthetic Enom 444f31c send-boundary scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/operation-fixture.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, CredentialAuthenticator, RegistrationProtocol};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Capabilities, CostUnit, Disposition, DriverResult, Environment, Evidence, Money, QuoteEvidence,
    RequestContext, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{DomainOperations, RegistrationBridge};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;

$transport = (object) ['calls' => [], 'fail' => false];
$dispatch = (object) ['before' => null];
$preflight = (object) ['calls' => 0, 'during' => null];
$protocol = null;
$build = static function (AccountBinding $binding, Operation $operation, ?WriteFeatures $features = null,
    ?WriteAcceptance $acceptance = null, ?AccountBindings $readBindings = null) use (&$engine, &$protocol, $claims, $preflight, $clock, $dispatch, $transport) {
    $features ??= new WriteFeatures(registration: true);
    $acceptance ??= new WriteAcceptance($binding, true, true, 25, static fn () => true, catalogue: $GLOBALS['caps'] ?? null);
    if ($readBindings === null) {
        $registry = new RegistrarRegistry;
        $verifier = new class implements AccountVerifier, CredentialAuthenticator {
            public function verify(Environment $env, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
            public function authenticate(Environment $env, #[SensitiveParameter] array $credentials): void {}
        };
        $query = OperationClaims::query($operation, $operation->domain);
        $registry->register($binding->registrarKey, ['token'], $verifier,
            static function (AccountBinding $account) use ($query, $operation, $clock, $preflight): FakeRegistrar {
                $now = $clock->now();
                $quote = new QuoteEvidence($query, new Money('6.00', 'USD'), CostUnit::TermTotal, 'synthetic', $now, $now->modify('+120 seconds'));
                $reader = new FakeRegistrar($account, new Capabilities($account, []),
                    new DriverResult($account, Disposition::Accepted, SendState::Sent, ResultReason::Acknowledged,
                        new Evidence(quote: $quote, balance: new Money('100.00', 'USD'), available: true, premium: false)));
                $reader->beforeRead = static function (string $method) use ($operation, $preflight): void {
                    same(0, DB::transactionLevel(), 'Preflight network never under database locks');
                    $preflight->calls++;
                    if ($method === 'availability' && $preflight->during) { ($preflight->during)($operation->fresh()); }
                };
                return $reader;
            }, authenticator: $binding->registrarKey === 'namesilo' ? $verifier : null);
        $readBindings = new AccountBindings($registry);
    }
    $protocol = new class($binding, $transport) extends RegistrationProtocol {
        public function __construct(AccountBinding $binding, private readonly object $fixture)
        {
            parent::__construct($binding, static function (string $origin, string $command, array $parameters, int $timeout): string {
                if ($command !== 'syntheticRegister') { throw new LogicException('Unexpected registrar exchange.'); }
                return (string) $timeout;
            });
        }
        protected function sendRegistration(AdmittedOperation $op, RequestContext $context, #[SensitiveParameter] array $payload, string $origin, int $timeoutMs): DriverResult
        {
            $this->requireInFlight($op, $context, $payload, $origin, $timeoutMs);
            same(0, DB::transactionLevel(), 'No wire work under financial locks');
            $timeoutMs = (int) $this->request($op, $context, $origin, 'syntheticRegister', []);
            $this->fixture->calls[] = compact('op', 'context', 'payload', 'origin', 'timeoutMs');
            if ($this->fixture->fail) { throw new RuntimeException('Secret synthetic raw registrar URL and response'); }
            return new DriverResult($op->binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unresolved);
        }
    };
    $resolveEngine = static function () use (&$engine, $dispatch): DomainOperations {
        if ($dispatch->before) {
            // Inject the case after sealing, at the bridge's engine resolver, using the real descriptor and context.
            $grants = (new ReflectionProperty(DomainOperations::class, 'grants'))->getValue($engine);
            same(1, count($grants), 'Post-seal case has one live grant');
            foreach ($grants as $admitted => $grant) { ($dispatch->before)($admitted, $grant['context']); }
        }
        return $engine;
    };
    $dispatch->before = null;
    $bridge = new RegistrationBridge($binding, $features, $acceptance, $resolveEngine, $protocol);
    $engine = new DomainOperations($claims, new RegistrationPreflight($readBindings, $features, $acceptance), $bridge, $clock);
    Cache::forget('domains-write-slot:'.$binding->fingerprint);
    return $bridge;
};
$enomBinding = AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole());
$nsBinding = AccountBindings::binding(Account::where('server_id', $tlds[1]->server_id)->sole());
