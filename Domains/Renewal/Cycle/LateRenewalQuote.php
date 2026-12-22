<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PriceCatalogue, PricingRule};
/** Frozen late-renewal price and precise cutoff, shared by billing, execution and retirement. */
final class LateRenewalQuote
{
    public static function price(array $l,array $quote,array $regular): array
    {
        $rate=$l['prices']->where('action','renew')->where('term',1)->where('currency','USD')->where('account_fingerprint',$l['domain']->account_fingerprint)->first();
        $cost = isset($l['offer']) ? $l['offer']['cost']?->total : ($rate?->wholesale === null ? null : PriceCatalogue::cost($rate->wholesale));
        if($cost===null){throw new \DomainException('No current registrar renewal cost is available.');}
        if(PricingRule::units($regular['annual_net'])<PricingRule::units($cost)){throw new \DomainException('Renewal margin Missing. Fix renewal pricing and try again.');}
        // Keep the regular dollar profit after the card fee, including fixed-price holders. A regular price that
        // loses money only to the fee still covers the late cost and fee: never turn it into an extra loss.
        $fee=CardFee::read();
        $profit=CardFee::profit($regular['annual_net'],$cost,$fee);
        $margin=str_starts_with($profit,'-')?0:PricingRule::units($profit);
        $lateCost=PricingRule::decimal(PricingRule::units($quote['cost']['amount'])+$margin,4);
        $net=PricingRule::decimal(CardFee::minimum($lateCost,'0',$fee));
        $alert=CardFee::losesMoney($net,$quote['cost']['amount'],$fee)?'below_cost':($regular['staff_alert']??null);
        return [...$regular,'annual_net'=>$net,'annual_gross'=>NativeDomainGuard::gross($net,$l['tax']),'late'=>true,'margin'=>PricingRule::decimal($margin,4),'staff_alert'=>$alert];
    }
    public static function deadline(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): ?\DateTimeImmutable
    {
        $late=$op->policy['renewal']['late']??null;
        if($late===null){return null;}
        try{$v=$late['deadline'];$at=is_string($v)?\DateTimeImmutable::createFromFormat(DATE_ATOM,$v):false;if(!$at||$at->format(DATE_ATOM)!==$v){throw new \DomainException;}return $at;}catch(\Throwable){throw new \DomainException('Late renewal deadline Missing. Contact support.');}
    }
}
