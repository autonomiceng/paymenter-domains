<?php
// Adapted from Enom Api/RegistrarResult.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailed;

final class RegistrarResult implements \JsonSerializable
{
    private readonly \SensitiveParameterValue $payload;

    public function __construct(public readonly Outcome $outcome, public readonly ?int $code = null,
        #[\SensitiveParameter] array $data = [], public readonly ?RejectionScope $scope = null,
        public readonly ReplyState $replyState = ReplyState::Interrupted, public readonly ?string $cause = null)
    {
        $this->payload = new \SensitiveParameterValue($data);
    }

    /** Only sanitized reply fields; no raw body, request, IP or provider diagnostic messages. */
    public function value(string $path, mixed $default = null): mixed
    {
        $value = $this->payload->getValue();
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) { return $default; }
            $value = $value[$key];
        }
        return $value;
    }
    public function succeeded(): bool { return $this->outcome === Outcome::Success; }
    public function loginRefused(): bool { return $this->outcome === Outcome::Rejected && in_array($this->code, ResponseParser::LOGIN_REFUSALS, true); }
    /** Null on success, else the failure with its fixed cause: the client's cap or no-reply cause, NameSilo's reply code,
     * or an unreadable reply (no usable code; 300 is success). An unsent read has only a cap cause. */
    public function failure(): ?ReadFailed
    {
        if ($this->succeeded()) { return null; }
        if ($this->cause !== null || $this->replyState === ReplyState::NotSent) { return new ReadFailed($this->cause); }
        return new ReadFailed(in_array($this->code, [null, 300], true) ? 'response_unavailable' : 'reply_code:'.$this->code);
    }
    /** Sanitized literal suffix keys, including compound endings; server-side only. */
    public function catalogueRows(): array { return $this->payload->getValue(); }
    public function jsonSerialize(): array { return ['outcome' => $this->outcome->value, 'code' => $this->code, 'scope' => $this->scope?->value]; }
    public function __debugInfo(): array { return $this->jsonSerialize(); }
    public function __serialize(): array { return $this->jsonSerialize(); }
    public function __unserialize(array $data): void { throw new \LogicException('Results cannot be restored.'); }
    public function __toString(): string { return $this->outcome->value; }
}
