<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Contracts\{InventorySource, Clock, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, ExpiryPrecision, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\AdoptionReadback;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{AdoptionReadCommand as Command, AdoptionTransport, Transport};

/** The inventory command is separate from the four commands allowed during exact verification. */
final class EnomAdoptionReader implements InventorySource
{
    private readonly ReadAdapter $client;
    private readonly ReadAdapter $inventory;
    public function __construct(public readonly AccountBinding $binding, #[\SensitiveParameter] string $uid,
        #[\SensitiveParameter] string $token, #[\SensitiveParameter] Transport $wire,
        private readonly Clock $clock = new SystemClock, private readonly ?ReadLimiter $limiter = null)
    {
        $this->client = new ReadAdapter($binding, $uid, $token, new AdoptionTransport($wire));
        $this->inventory = new ReadAdapter($binding, $uid, $token, $wire);
    }

    public function inventoryPage(int $page, RequestContext $context): array
    {
        $start = 1 + ($page - 1) * 100;
        $reply = $this->inventory->read(Api\ReadCommand::Inventory, ['Tab' => 'IOwn', 'Display' => 100, 'Start' => $start], $context);
        $data = $reply->value('getdomains');
        $total = $data['domaincount'] ?? null;
        $end = min((int) $total, $start + 99);
        if (!$reply->succeeded() || strtolower($data['tab'] ?? '') !== 'iown' || strtolower($data['result'] ?? '') !== 'true'
            || ($data['startposition'] ?? null) !== (string) $start || ($data['endposition'] ?? null) !== (string) $end
            || ($data['nextrecords'] ?? null) !== (string) ($end < $total ? $end + 1 : 0)) {
            throw new \DomainException('Incomplete domain list.');
        }
        $container = $data['domain-list'] ?? null;
        if ($container === '') { $container = []; }
        if (!is_array($container) || array_diff(array_keys($container), ['domain', '@attributes'])) {
            throw new \DomainException('Invalid domain list.');
        }
        $rows = $container['domain'] ?? [];
        if (!is_array($rows)) { throw new \DomainException('Invalid domain rows.'); }
        if (isset($rows['sld'])) { $rows = [$rows]; }
        $list = [];
        foreach ($rows as $row) {
            if (!is_string($row['sld'] ?? null) || !is_string($row['tld'] ?? null)
                || !preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D', $row['expiration-date'] ?? '', $day)) {
                throw new \DomainException('Invalid domain row.');
            }
            $list[] = ['domain' => $row['sld'].'.'.$row['tld'], 'expires' => sprintf('%04d-%02d-%02d', $day[3], $day[1], $day[2])];
        }
        return [$total, $list];
    }

    public function binding(): AccountBinding { return $this->binding; }

    public function read(string $name, string $suffix): AdoptionReadback
    {
        CanonicalName::requireCanonical($name); $nameParts = CanonicalName::parse($name, [$suffix]);
        $parts = ['SLD' => $nameParts['sld'], 'TLD' => $nameParts['tld']];
        $start = $this->clock->now();
        $context = new RequestContext($this->binding, \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Staff, RequestOrigin::Interactive, $start->modify('+90 seconds'), new RequestBudget(6), $this->clock, $this->limiter);
        $failure = fn (string $code) => AdoptionReadback::refused($this->binding, $code);
        try {
            $info = $this->client->read(Command::Info->protocol(), $parts, $context);
            if ($info->status !== 'success') { return $failure('read_failed'); }
            $identity = Identity::read($this->binding, $name, $parts, $info);
            if ($identity?->owned !== true || $identity->providerReference === null) { return $failure('identity_unconfirmed'); }
            $exp = $this->client->read(Command::Expiry->protocol(), $parts, $context);
            $renew = $this->client->read(Command::Renewal->protocol(), $parts, $context);
            $extend = $this->client->read(Command::RenewalInfo->protocol(), $parts, $context);
            foreach ([$info, $exp, $renew, $extend] as $reply) {
                if ($reply->status !== 'success') { return $failure('read_failed'); }
            }
            $auto = Driver::autoRenew($renew);
            if ($auto !== false) { return $failure($auto === true ? 'auto_renew_on' : 'auto_renew_unknown'); }
            $expiry = $identity->expiry;
            if ($expiry === null || $expiry->precision !== ExpiryPrecision::Instant) { return $failure('expiry_unconfirmed'); }
            $dedicated = Expiry::read($exp);
            if ($dedicated === null || $dedicated->precision !== $expiry->precision || $dedicated->value !== $expiry->value
                || Expiry::reconcile($extend, $expiry, $info) === null) { return $failure('expiry_disagrees'); }
            if (new \DateTimeImmutable($expiry->value) <= $this->clock->now()) { return $failure('expired'); }
            if (new \DateTimeImmutable($expiry->value) > $start->modify('+10 years')) { return $failure('state_unconfirmed'); }
            $limits = Renewal::limits($extend);
            if ($limits === null || $limits['hold'] !== false) { return $failure('state_unconfirmed'); }
            foreach (['getdomaininfo.status.redemption', 'getdomaininfo.status.onhold', 'redemption'] as $path) {
                $flag = ($path === 'redemption' ? $extend : $info)->value($path);
                if ($flag !== null && Driver::flag($flag) !== false) { return $failure('state_unconfirmed'); }
            }
            if ($this->clock->now() >= $context->deadline) { return $failure('read_failed'); }
            return AdoptionReadback::verified($this->binding, [ 'name' => $name,
                'provider_id' => $identity->providerReference, 'expiry' => $expiry, 'auto_renew' => false,
                'ordinary' => true, 'registrar_hold' => false, 'redemption' => false, 'read_start' => $start->format(DATE_ATOM), 'read_end' => $this->clock->now()->format(DATE_ATOM), 'command_set_version' => 1]);
        } catch (\Throwable) { return $failure('read_failed'); }
    }
    public function __debugInfo(): array { return ['environment' => $this->binding->environment->value]; }
    public function __serialize(): array { throw new \LogicException('Reader cannot be serialized.'); }
}
