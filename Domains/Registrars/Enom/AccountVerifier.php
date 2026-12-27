<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier as Verifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Client, Environment as WireEnvironment, ReadCommand, Transport};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{CallReservations, IdentityRefused};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
/** GetBalance authentication confirmed against the Enom reseller test environment, 2026-10.
 * Success does not echo UID: proof is authentication of this exact submitted UID/token pair.
 */
final class AccountVerifier implements Verifier
{
    private readonly Transport $transport;

    public function __construct(private readonly Environment $boundEnvironment, #[\SensitiveParameter] ?Transport $transport = null)
    { $this->transport = $transport ?? ReadAdapter::transport(); }
    public function verify(Environment $environment, #[\SensitiveParameter] array $credentials): string
    {
        if ($environment !== $this->boundEnvironment) { throw new IdentityRefused(IdentityRefused::ENVIRONMENT_REFUSED); }
        try {
            if (array_diff(array_keys($credentials), ['uid', 'token']) || count($credentials) !== 2
                || !is_string($credentials['uid'] ?? null) || !is_string($credentials['token'] ?? null)) { throw new \InvalidArgumentException; }
            $uid = AccountBinding::canonicalIdentity('enom', $credentials['uid']);
            $token = $credentials['token'];
            if (trim($token) === '' || strlen($token) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $token)) { throw new \InvalidArgumentException; }
            // Exactly one named account-only read, ten seconds total, no fallback/retry.
            $client = new Client(WireEnvironment::from($environment->value), $credentials['uid'], $token, $this->transport);
            // The account isn't saved yet, so there is no request context to say that staff asked.
            $reply = CallReservations::forConsumer(CallConsumer::Staff, static fn () => $client->read(ReadCommand::Balance, [], 10000));
        } catch (\Throwable) { throw new IdentityRefused(IdentityRefused::UNAVAILABLE); }
        if ($reply->status === 'rejected' && $reply->code === IdentityRefused::CREDENTIALS_REFUSED) { throw new IdentityRefused(IdentityRefused::CREDENTIALS_REFUSED); }
        if ($reply->status !== 'success' || $reply->value('errcount') !== '0'
            || strtolower((string)$reply->value('done')) !== 'true' || Balance::read($reply) === null) { throw new IdentityRefused(IdentityRefused::UNAVAILABLE); }
        return $uid;
    }
    public function __debugInfo(): array { return ['environment' => $this->boundEnvironment->value]; }
    public function __serialize(): array { throw new \LogicException('Identity verifiers cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new \LogicException('Identity verifiers cannot be unserialized.'); }
    public function __clone(): void { throw new \LogicException('Identity verifiers cannot be cloned.'); }
}
