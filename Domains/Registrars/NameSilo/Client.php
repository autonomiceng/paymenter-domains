<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{CurlTransport, DeadlineTransport, Environment as WireEnvironment,
    RegistrarClient, RegistrarRequest, RegistrarResult, ReplyState, RequestContext as WireContext};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, ProviderSendGuard};

/** @internal Only an accepted AccountBindings reader factory may bind credentials. No identity probe exists here. */
final class Client
{
    private readonly \SensitiveParameterValue $client;
    private readonly \SensitiveParameterValue $credentials;
    public function __construct(#[\SensitiveParameter] public readonly AccountBinding $binding,
        #[\SensitiveParameter] string $apiKey, #[\SensitiveParameter] ?DeadlineTransport $transport = null)
    {
        if ($binding->registrarKey !== 'namesilo') { throw new \InvalidArgumentException('NameSilo binding required.'); }
        $this->credentials = new \SensitiveParameterValue(['api_key' => $apiKey]);
        $this->client = new \SensitiveParameterValue(new RegistrarClient($apiKey,
            $binding->environment === Environment::Live ? WireEnvironment::Live : WireEnvironment::Sandbox, $transport ?? self::readTransport()));
    }

    /** The host policy runs immediately before the client enters the physical exchange. */
    public static function readTransport(): DeadlineTransport
    {
        return new CurlTransport(static function (WireEnvironment $environment, string $command): void {
            ProviderSendGuard::beforeSend('namesilo', $environment === WireEnvironment::Live ? 'live' : 'test', $command);
        });
    }
    public function read(RegistrarRequest $request, #[\SensitiveParameter] RequestContext $context): RegistrarResult
    {
        $result = $context->withinRead($this->binding, function (int $remaining) use ($request, $context): RegistrarResult {
            $wireContext = ($this->binding->environment === Environment::Live ? WireEnvironment::Live : WireEnvironment::Sandbox)
                ->route($request->command, $context->origin !== RequestOrigin::Interactive);
            $result = $this->client->getValue()->execute($request, $wireContext, min(25000, $remaining),
                deferOnReservationLimit: $context->deferOnReservationLimit, deferOnDailyLimit: $context->deferOnDailyLimit);
            match ($result->replyState) {
                ReplyState::NotSent => $context->exchangeNotSent(),
                ReplyState::Interrupted => $context->exchangeFailed(),
                ReplyState::Decoded => null,
            };
            return $result;
        });
        if ($context->limited()) { app(AccountBindings::class)->loginRefused($this->binding, $this->credentials->getValue(), $result->loginRefused); }
        $context->requireReadSuccess($result->failure());
        return $result;
    }
    public function __debugInfo(): array { return ['registrar' => 'namesilo']; }
    public function __serialize(): array { throw new \LogicException('Registrar clients cannot be serialized.'); }
    public function __clone(): void { throw new \LogicException('Registrar clients cannot be cloned.'); }
}
