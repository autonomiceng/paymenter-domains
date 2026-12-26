<?php
// Adapted from Enom 444f31c EnomApi::register and DomainOperations::send; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrationProtocol;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Discrepancy, Disposition, DriverResult, Evidence, NameserverEvidence, RegistrationEvidence,
    RequestContext, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{RefusalKind, RegistrarReply};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationRefusals;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ProtocolResult, ReadCommand, RegistrationCommand, ResponseParser};
final class Registration extends RegistrationProtocol
{
    /** The most hosts Enom takes for a domain. */
    public const MAX_NAMESERVERS = 12;
    public function __construct(AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange)
    {
        if ($binding->registrarKey !== 'enom') { throw new \InvalidArgumentException('Wrong registration registrar.'); }
        parent::__construct($binding, $exchange);
    }
    /** The parser rejects a purchase only for the recorded "failed to create order" and sign-in replies. No low-funds reply is recorded. */
    public static function refusal(ProtocolResult $purchase, ?RegistrarReply $reply = null): RefusalKind
    {
        return match (true) {
            $purchase->code === ResponseParser::SIGN_IN_REFUSED => RefusalKind::Account,
            $purchase->status === 'rejected' => RefusalKind::Order,
            $reply === null => RefusalKind::NoAnswer,
            default => RefusalKind::Unknown,
        };
    }
    /** The four contact roles sent with a purchase or transfer order. */
    public static function contactParameters(#[\SensitiveParameter] mixed $contacts): array
    {
        $fields = ['first_name' => 'FirstName', 'last_name' => 'LastName', 'organization_name' => 'OrganizationName',
            'address1' => 'Address1', 'address2' => 'Address2', 'city' => 'City', 'state_province' => 'StateProvince',
            'postal_code' => 'PostalCode', 'country' => 'Country', 'email_address' => 'EmailAddress', 'phone' => 'Phone'];
        $parameters = [];
        foreach (ContactDetails::validate('enom', $contacts) as $role => $contact) {
            $prefix = $role === 'auxbilling' ? 'AuxBilling' : ucfirst($role);
            foreach ($fields as $local => $wire) { $parameters[$prefix.$wire] = $contact[$local]; }
        }
        return $parameters;
    }
    protected function sendRegistration(AdmittedOperation $op, RequestContext $ctx, #[\SensitiveParameter] array $payload, string $origin, int $timeoutMs): DriverResult
    {
        $this->requireInFlight($op, $ctx, $payload, $origin, $timeoutMs);
        $contacts = self::contactParameters($payload['contacts'] ?? null);
        $parts = explode('.', $op->query->name, 2); $name = ['SLD' => $parts[0], 'TLD' => $parts[1]];
        $servers = $payload['nameservers'] ?? [];
        $parameters = $name + ['NumYears' => $op->query->years, 'UnLockRegistrar' => 0, 'RenewName' => 0,
            'EmailNotify' => 0, 'UseCreditCard' => 'no', 'QueueOrder' => 0, 'AllowQueuing' => 0, 'IgnoreNSFail' => 'No']
            + ($servers ? self::nameservers($servers) : ['UseDNS' => 'default']) + $contacts;
        $parameters += RegistryInputs::validate('enom', $parts[1], $payload['registry_schema'], $payload['registry']);
        $parser = new ResponseParser;
        $submittedAt = $ctx->now();
        $diagnostic = null;
        $purchase = $parser->parse(RegistrationCommand::Purchase, $this->request($op, $ctx, $origin, 'Purchase', $parameters),
            static function (?string $code, #[\SensitiveParameter] mixed $message) use (&$diagnostic): void {
                $diagnostic = RegistrarReply::capture($code, $message);
            });
        if (!$purchase->succeeded()) { return RegistrationRefusals::result($op, self::refusal($purchase, $diagnostic), $diagnostic); }
        $reference = $purchase->value('orderid');
        $reference = ReadCommand::validOrderId($reference) ? $reference : null;
        $expiry = Expiry::read($purchase, $expiryIssue); $status = $purchase->value('orderstatus');
        $facts = new RegistrationEvidence($op->query, $reference, $expiry, null, [], expiryIssue: $expiryIssue);
        if ($purchase->code === '1300' || (is_string($status) && in_array(strtolower($status), ['pending', 'processing', 'queued'], true))) {
            return new DriverResult($op->binding, Disposition::Pending, SendState::Sent, ResultReason::Processing, new Evidence(registration: $facts));
        }
        if ($purchase->code !== '200' || $reference === null || $expiry === null) {
            return new DriverResult($op->binding, Disposition::Unknown, SendState::Sent, ResultReason::Unresolved, new Evidence(registration: $facts));
        }
        $corrections = []; $nameservers = null;
        if ($servers) {
            $corrections[] = 'nameservers';
            try {
                $ns = $name + self::nameservers($servers);
                $parser->parse(RegistrationCommand::Nameservers, $this->request($op, $ctx, $origin, 'ModifyNS', $ns));
            } catch (\Throwable) { /* A failed ancillary send cannot undo the accepted purchase. */ }
            try {
                // Ack alone never clears correction work. GetDNS must exactly match desired state.
                $read = $parser->parse(RegistrationCommand::NameserverReadback, $this->request($op, $ctx, $origin, 'GetDNS', $name));
                $actual = $read->value('dns');
                if (is_string($actual)) { $actual = [$actual]; }
                if ($read->status === 'success' && is_array($actual) && array_is_list($actual)
                    && count(array_filter($actual, 'is_string')) === count($actual)) {
                    try { $nameservers = NameserverEvidence::observed($actual, 'enom_getdns', $ctx->now()); }
                    catch (\Throwable) { $nameservers = null; }
                    if ($nameservers !== null) {
                        $observed = $nameservers->nameservers; $expected = array_values(self::nameservers($servers));
                        sort($observed); sort($expected);
                        if ($observed === $expected) { $corrections = []; }
                    }
                }
            } catch (\Throwable) { /* Accepted purchase survives every ancillary failure. */ }
        }
        if ($nameservers === null && $servers) {
            try { $nameservers = NameserverEvidence::requested($servers, 'registration_request', $submittedAt); }
            catch (\Throwable) { /* Invalid submitted data cannot be shown as a nameserver fact. */ }
        }
        $facts = new RegistrationEvidence($op->query, $reference, $expiry, null, $corrections, $nameservers);
        return new DriverResult($op->binding, $corrections ? Disposition::AcceptedWithDiscrepancy : Disposition::Accepted,
            SendState::Sent, $corrections ? ResultReason::Fallback : ResultReason::Acknowledged, new Evidence(registration: $facts),
            $corrections ? [Discrepancy::Nameservers] : []);
    }
    /** Frozen Enom hostname grammar, independent of NameSilo's external-host purchase rule. */
    public static function nameservers(array $servers): array
    {
        if (!$servers) { return []; }
        if (!array_is_list($servers) || count($servers) < 2 || count($servers) > self::MAX_NAMESERVERS) { throw new \InvalidArgumentException('Invalid nameservers.'); }
        $result = [];
        foreach ($servers as $i => $host) {
            if (!is_string($host) || strlen($host) > 253 || str_ends_with($host, '..')
                || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
                throw new \InvalidArgumentException('Invalid nameserver.');
            }
            $host = strtolower(rtrim($host, '.'));
            if (filter_var($host, FILTER_VALIDATE_IP)) { throw new \InvalidArgumentException('Invalid nameserver.'); }
            $result['NS'.($i + 1)] = $host;
        }
        if (count(array_unique($result)) !== count($result)) { throw new \InvalidArgumentException('Duplicate nameservers.'); }
        return $result;
    }

}
