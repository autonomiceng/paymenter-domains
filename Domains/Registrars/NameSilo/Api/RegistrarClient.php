<?php
// Adapted from Enom Api/RegistrarClient.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LiveReservationLimit, ReadRefusal};

final class RegistrarClient implements \JsonSerializable
{
    private readonly \SensitiveParameterValue $credential;
    private readonly \SensitiveParameterValue $transport;

    public function __construct(#[\SensitiveParameter] string $apiKey, private readonly Environment $environment,
        #[\SensitiveParameter] Transport $transport)
    {
        if ($apiKey === '' || strlen($apiKey) > 256 || preg_match('/[\x00-\x20\x7f]/', $apiKey)) {
            throw new \InvalidArgumentException('Invalid registrar credential.');
        }
        $this->credential = new \SensitiveParameterValue($apiKey);
        $this->transport = new \SensitiveParameterValue($transport);
    }

    public function execute(RegistrarRequest $request, RequestContext $context, ?int $timeoutMs = null,
        bool $deferOnReservationLimit = false): RegistrarResult
    {
        try {
            $key = $this->credential->getValue();
            $transport = $this->transport->getValue();
            if ($timeoutMs !== null && !$transport instanceof DeadlineTransport) {
                return new RegistrarResult(Outcome::Unknown, replyState: ReplyState::NotSent);
            }
            $response = $timeoutMs === null ? $transport->send($this->environment, $context, $request, $key)
                : $transport->sendWithin($this->environment, $context, $request, $key, $timeoutMs);
            if ($response->httpStatus === 200) {
                return (new ResponseParser)->parse($response->body(), $request, $key);
            }
        } catch (LiveReservationLimit $limit) {
            // Transfer polling accounts for this refusal outside the physical read scope.
            if ($deferOnReservationLimit) { throw new LiveReservationLimit; }
            return new RegistrarResult(Outcome::Unknown, replyState: ReplyState::NotSent,
                cause: $limit->dailyCap === null ? null : 'call_cap_reached:'.$limit->dailyCap);
        } catch (ReadNotSent) {
            return new RegistrarResult(Outcome::Unknown, replyState: ReplyState::NotSent);
        } catch (ReadRefusal $deferred) {
            // Any other local refusal, such as a used-up daily read share, is the caller's deferral.
            throw $deferred;
        } catch (\Throwable) {
            // Do not retain/chain errors, raw response, URL or transport diagnostic text.
        }
        return new RegistrarResult(Outcome::Unknown, cause: 'transport_unavailable');
    }

    public function jsonSerialize(): array { return ['environment' => $this->environment->value]; }
    public function __debugInfo(): array { return $this->jsonSerialize(); }
    public function __serialize(): array { return $this->jsonSerialize(); }
    public function __unserialize(array $data): void { throw new \LogicException('Clients cannot be restored.'); }
    public function __toString(): string { return 'NameSilo '.$this->environment->value; }
}
