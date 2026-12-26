<?php
// Adapted from autonomiceng/paymenter-enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api;

/** Closed read-only protocol: no purchase or management mutations can be dispatched. */
enum ReadCommand: string
{
    case Balance = 'GetBalance';
    case Tlds = 'GetTLDList';
    case ProductPrice = 'PE_GetProductPrice';
    case RetailPricing = 'PE_GetRetailPricing';
    case DomainPricing = 'PE_GetDomainPricing';
    case TldInfo = 'GetTLDDetails';
    case Attributes = 'GetExtAttributes';
    case Check = 'Check';
    case Info = 'GetDomainInfo';
    case Expiry = 'GetDomainExp';
    case RenewalInfo = 'GetExtendInfo';
    case Contacts = 'GetContacts';
    case Verification = 'RAA_GetInfo';
    case Lock = 'GetRegLock';
    case Privacy = 'GetWPPSInfo';
    case Renewal = 'GetRenew';
    case Inventory = 'GetDomains';
    case Expired = 'GetExpiredDomains';
    case Order = 'GetOrderDetail';
    case Transfer = 'TP_GetOrder';
    case TransferOrders = 'TP_GetOrdersByDomain';
    case Orders = 'GetOrderList';
    case Transactions = 'GetTransHistory';
    case Nameservers = 'GetDNS'; case Hosts = 'GetHosts'; case Srv = 'GetDomainSRVHosts';
    case Ds = 'GetDnsSec'; case HostStatus = 'CheckNSStatus';

    /** OrderID and TransferOrderID share a format, but identify different orders. */
    public static function validOrderId(mixed $value): bool
    { return is_string($value) && preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1; }

    /** Exact parameters for the named read; no shared credential/mutation overrides. */
    public function validate(#[\SensitiveParameter] array $parameters): void
    {
        $expected = match ($this) {
            self::Balance, self::Tlds, self::Expired => [],
            self::Inventory => ['Tab', 'Display', 'Start'],
            self::Verification => ['DomainName'],
            self::Order => ['OrderID'],
            self::HostStatus => ['CheckNSName'],
            self::Transfer => ['TransferOrderID'],
            self::Orders => ['BeginDate', 'EndDate', 'Start'],
            self::Transactions => ['StartDate', 'EndDate', 'StartPosition'],
            self::ProductPrice => ['TLD', 'ProductType', 'Years'],
            self::RetailPricing => ['TLDOnly', 'Years'],
            self::DomainPricing => ['UseQtyEngine', 'Years'],
            self::TldInfo, self::Attributes => ['TLD'],
            self::Check => ['SLD', 'TLD', 'Version', 'IncludePrice', 'IncludeProperties', 'IncludeEAP'],
            default => ['SLD', 'TLD'],
        };
        if (array_diff(array_keys($parameters), $expected) || array_diff($expected, array_keys($parameters))) {
            throw new \InvalidArgumentException('Invalid named read parameters.');
        }
        foreach ($parameters as $key => $value) {
            $valid = match ($key) {
                'DomainName' => is_string($value) && str_contains($value, '.') && strlen($value) <= 253 && (bool) filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME),
                'CheckNSName' => is_string($value) && strlen($value) <= 253 && (bool) filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME),
                'SLD' => is_string($value) && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $value),
                'TLD' => is_string($value) && strlen($value) <= 189 && preg_match('/^[a-z]{2,63}(?:\.[a-z]{2,63})*$/D', $value),
                'OrderID', 'TransferOrderID' => self::validOrderId($value),
                'BeginDate', 'StartDate', 'EndDate' => is_string($value) && preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $value),
                'Tab' => $value === 'IOwn',
                'Display' => $value === 100,
                'Start', 'StartPosition' => is_int($value) && $value >= 1 && $value <= 9999,
                'ProductType' => in_array($value, [10, 16, 19], true),
                'Years' => is_int($value) && $value >= 1 && $value <= 10,
                'Version' => $value === 2,
                'UseQtyEngine' => in_array($value, [0, 1], true),
                default => $value === 1,
            };
            if (!$valid) { throw new \InvalidArgumentException('Invalid named read value.'); }
        }
    }
    public function bulkPricing(): bool { return in_array($this, [self::RetailPricing, self::DomainPricing], true); }
    // The documented retail XML example omits reseller costs that its Text example includes.
    public function responseType(): string { return $this->bulkPricing() ? 'Text' : 'XML'; }
    public function bodyLimit(): int { return $this === self::Tlds ? 8388608 : 1048576; }
}
