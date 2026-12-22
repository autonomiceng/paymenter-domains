<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost, OfferState};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
/** The current normalized cost is stored in price columns; retail is independently published. */
final class CurrentCost
{
    public static function read(object $p): ?Cost
    {
        if($p->cost_enabled===null){return null;}
        if(!in_array($p->cost_enabled,[true,false,0,1,'0','1'],true)||!$p->observed_at||!$p->fresh_until){throw new \DomainException('Invalid current cost.');}
        $amount=$p->wholesale===null?null:OfferState::money($p->wholesale,4);
        if($p->wholesale!==null&&$amount===null){throw new \DomainException('Invalid current cost.');}
        return new Cost($p->action,(int)$p->term,(bool)$p->cost_enabled,$amount,CostUnit::from($p->cost_source_unit),$p->source,
            new \DateTimeImmutable((string)$p->observed_at,new \DateTimeZone('UTC')),
            new \DateTimeImmutable((string)$p->fresh_until,new \DateTimeZone('UTC')),$p->currency,normalized:true);
    }
    /** A newer observation of the same cost: only its age differs. */
    public static function repeats(Cost $old, Cost $new): bool
    { return [$old->enabled,$old->total,$old->sourceUnit,$old->source]===[$new->enabled,$new->total,$new->sourceUnit,$new->source]; }
    /** Save only the age of repeated costs, by price row id, with one write per age. @param array<int,Cost> $costs */
    public static function retime(array $costs): void
    {
        $ages=[];
        foreach($costs as $id=>$c){['observed_at'=>$at,'fresh_until'=>$until]=self::values($c);$ages[$at][$until][]=$id;}
        foreach($ages as $at=>$untils){foreach($untils as $until=>$ids){
            \Illuminate\Support\Facades\DB::table('domains_prices')->whereIn('id',$ids)->update(['observed_at'=>$at,'fresh_until'=>$until]);
        }}
    }
    public static function values(Cost $c): array
    {
        return ['cost_enabled'=>$c->enabled,'cost_source_unit'=>$c->sourceUnit->value,'wholesale'=>$c->total,'unit'=>'term_total','source'=>$c->source,
            'observed_at'=>$c->observedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'fresh_until'=>$c->freshUntil->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
    }
}
