<?php
// Adapted from Enom 444f31c renewal admission and d1392a8 Extend/UpdateExpiredDomains; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Data\{CostUnit, DateEvidence, DomainSnapshot, Evidence, ExpiryPrecision, Query, QuoteEvidence, RenewalEvidence, RenewalStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RefusalKind;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ProtocolResult, RegistrationCommand, ResponseParser};

/** Renewal assessment and command mapping. Operations owns admission and the send grant. */
final class Renewal
{
    public static function command(RenewalStatus $mode, Query $query): array
    {
        $command = $mode === RenewalStatus::Grace ? RegistrationCommand::GraceRenew : RegistrationCommand::Renew;
        [$sld, $tld] = explode('.', $query->name, 2);
        $params = $command === RegistrationCommand::GraceRenew ? ['DomainName' => $query->name, 'NumYears' => 1]
            : ['SLD' => $sld, 'TLD' => $tld, 'NumYears' => $query->years];
        return [$command->value, $params + ['UseCreditCard' => 'no'],
            static fn (#[\SensitiveParameter] string $body): RenewalEvidence|RefusalKind => self::acknowledgement($command, $query, $body)];
    }

    private static function acknowledgement(RegistrationCommand $command, Query $query, #[\SensitiveParameter] string $body): RenewalEvidence|RefusalKind
    {
        $reply = (new ResponseParser)->parse($command, $body); $ref = $reply->value('orderid');
        $grace = $command === RegistrationCommand::GraceRenew && $reply->value('reactivatedomainname.status') === 'true';
        if ($grace) {
            $nested = $reply->value('reactivatedomainname.orderid');
            if ($ref !== null && $ref !== $nested) { return RefusalKind::Unknown; }
            $ref = $nested;
        }
        if ($reply->status !== 'success' || (!$grace && !in_array($reply->code, ['200', '1300'], true))) { return Registration::refusal($reply); }
        return new RenewalEvidence($query, is_string($ref) && preg_match('/^[1-9][0-9]{0,19}$/D', $ref) ? $ref : null);
    }

    /** What the term limit, the expiry and the expired list settle without a price. Only Ordinary and Grace can still be sent. */
    public static function standing(Query $query, DomainSnapshot $domain, ProtocolResult $authenticatedInfo, ProtocolResult $extend,
        ?ProtocolResult $expired, \DateTimeImmutable $now): RenewalStatus
    {
        $limits = self::limits($extend);
        if ($limits === null) { return RenewalStatus::Unknown; }
        if ($query->years > $limits['maximum']) { return RenewalStatus::Ineligible; }
        $expiry = Expiry::reconcile($extend, $domain->expiry, $authenticatedInfo);
        // A calendar day alone cannot establish which side of expiry this instant occupies.
        if (!$expiry || $expiry->precision !== ExpiryPrecision::Instant) { return RenewalStatus::Unknown; }
        if (new \DateTimeImmutable($expiry->value) > $now) { return $limits['hold'] ? RenewalStatus::Ineligible : RenewalStatus::Ordinary; }
        $status = self::expiredStatus($expired, $query, $domain, $expiry);
        return $status === RenewalStatus::Grace && $query->years !== 1 ? RenewalStatus::Ineligible : $status;
    }

    /** Prices a renewal whose standing is Ordinary or Grace. */
    public static function assess(Query $query, DomainSnapshot $domain, RenewalStatus $status, ProtocolResult $extend, ProtocolResult $check,
        \DateTimeImmutable $now, \DateTimeImmutable $freshUntil, ?ProtocolResult $lifecycle = null, ?string $tld = null,
        ?QuoteEvidence $bracket = null): Evidence
    {
        $unknown = new Evidence(domain: $domain);
        $row = $check->value('domains.domain');
        if (is_array($row) && array_is_list($row)) { $row = count($row) === 1 ? $row[0] : null; }
        if (!is_array($row) || !is_string($row['name'] ?? null) || strtolower($row['name']) !== $query->name || ($row['rrpcode'] ?? null) !== '211') { return $unknown; }
        $premium = array_map(Driver::flag(...), [$row['ispremium'] ?? null, $row['isplatinum'] ?? null, $row['iseap'] ?? null]);
        $ordinary = !in_array(null, $premium, true) && !in_array(true, $premium, true);
        if (!$ordinary) { return $unknown; }
        $price = Pricing::cents($extend->value('price')); $prices = $row['prices'] ?? null;
        $quote = null; $currency = $extend->value('currency', 'USD');
        if ($price !== null && Pricing::annual($price) !== null && Pricing::checkUsd($prices) && Pricing::cents($prices['renewal'] ?? null) === $price
            && (is_string($currency) && strtoupper($currency) === 'USD')) {
            // Check and GetExtendInfo establish ordinary renewal eligibility and the annual rate only.
            $quote = $query->years > 1 ? $bracket : new QuoteEvidence($query, Pricing::total($price, 1), CostUnit::TermTotal,
                $status === RenewalStatus::Grace ? 'enom_check_extend_expired' : 'enom_check_extend', $now, $freshUntil);
        }
        return new Evidence(domain: $domain, quote: $quote, premium: false, renewal: $status,
            renewalUntil: $status === RenewalStatus::Ordinary ? new \DateTimeImmutable($domain->expiry->value) : self::deadline($lifecycle, $tld, $domain->expiry, $now));
    }
    /** TEST-observed fields only; Live use additionally requires account-specific confirmation of this contract. */
    private static function deadline(?ProtocolResult $reply, ?string $tld, DateEvidence $expiry, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if($reply?->status!=='success'){return null;}
        $row=$reply->value('tlds.tld');
        if(!is_array($row)||array_is_list($row)||!is_string($row['tld']??null)||$row['tld']!==$tld){return null;}
        $r=$row['renewal']??null;
        if(!is_array($r)||Driver::flag($r['reactivate']??null)!==true||Driver::flag($r['autorenewonly']??null)!==false
            ||($r['renewbeforeexpmonths']??null)!=='0'||($r['deletetype']??null)!=='0'){return null;}
        // Cancellation/refund GracePeriod is not a post-expiry renewal window.
        if(!is_string($r['deleteday']??null)||!preg_match('/^[1-9][0-9]{0,2}$/D',$r['deleteday'])){return null;}
        $until=(new \DateTimeImmutable($expiry->value))->modify('+'.$r['deleteday'].' days');
        return $until>$now?$until:null;
    }
    public static function limits(ProtocolResult $extend): ?array
    {
        // Only the captured flat GetExtendInfo shape supplies limits and price evidence.
        if ($extend->status !== 'success' || $extend->value('getextendinfo') !== null) { return null; }
        $hold = Driver::flag($extend->value('registrarhold'));
        $maximum = $extend->value('maxextension');
        return $hold !== null && is_string($maximum) && preg_match('/^(?:[1-9]|10)$/D', $maximum)
            ? ['hold' => $hold, 'maximum' => (int) $maximum] : null;
    }
    private static function expiredStatus(?ProtocolResult $reply, Query $query, DomainSnapshot $domain, DateEvidence $expiry): RenewalStatus
    {
        if ($reply?->status !== 'success') { return RenewalStatus::Unknown; }
        $rows = $reply->value('domaindetail'); $count = $reply->value('domaincount');
        if (!is_array($rows) || !is_string($count) || !preg_match('/^[0-9]+$/D', $count)) { return RenewalStatus::Unknown; }
        $rows = array_is_list($rows) ? $rows : [$rows];
        if (count($rows) > 200 || (int) $count !== count($rows)) { return RenewalStatus::Unknown; }
        $matches = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['domainname'] ?? null)) { return RenewalStatus::Unknown; }
            if (strtolower($row['domainname']) === $query->name) { $matches[] = $row; }
        }
        if (count($matches) !== 1 || ($matches[0]['domainnameid'] ?? null) !== $domain->providerReference) { return RenewalStatus::Unknown; }
        $row = $matches[0]; $state = is_string($row['status'] ?? null) ? strtolower($row['status']) : null;
        $date = Expiry::read(new ProtocolResult('success', data: ['expirationdate' => $row['expiration-date'] ?? null]));
        if (!$date || substr($date->value, 0, 10) !== substr($expiry->value, 0, 10)) { return RenewalStatus::Unknown; }
        if ($state === 'extended rgp') { return RenewalStatus::ExtendedRedemption; }
        if (in_array($state, ['rgp', 'redemption', 'redemptionperiod', 'restorable'], true)) { return RenewalStatus::Redemption; }
        return $state === 'expired' && $date && substr($date->value, 0, 10) === substr($expiry->value, 0, 10)
            ? RenewalStatus::Grace : RenewalStatus::Unknown;
    }
}
