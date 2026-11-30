<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Services\{CardFee,PricingRules};

/** F51: one business default; only a TLD may own a different rule. Retained account snapshots are ignored. */
final class Pricing
{
    public static function hasOwn(Tld $t): bool
    {
        $intent=OfferState::decode($t->catalogue_intent);
        return isset($intent['pricing_rule']);
    }
    public static function own(Tld $t): ?array
    {
        return OfferState::decode($t->catalogue_intent)['pricing_rule'] ?? null;
    }
    public static function rule(?Tld $t=null,?array $default=null,?array $fee=null,bool $lock=false): array
    {
        $rule=$t?self::own($t):null;
        $rule??=$default;
        if($rule===null){return (new PricingRules)->defaultRule($lock,$fee);}
        if(($rule['mode']??null)==='markup_fee_percent'){$rule['card_fee']=$fee??CardFee::read($lock);}
        return \Paymenter\Extensions\Servers\Domains\Services\PricingRule::validate($rule);
    }
    /** An unreadable own rule keeps this offer unpublished. Shared settings must be readable. */
    public static function publicationRule(Tld $tld, array $default, array $fee): ?array
    {
        try { return self::rule($tld, $default, $fee); }
        catch (\DomainException|\InvalidArgumentException $error) {
            if (!self::hasOwn($tld)) { throw $error; }
            return null;
        }
    }
}
