<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Cost, Edit, Facts, FactsObserved, FeedObserved, Intent, Query};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit};
use Paymenter\Extensions\Servers\Domains\Models\Tld;

function usOffer(CallerPorts $fixturePorts, AccountBinding $binding, DateTimeImmutable $now, string $action): Tld
{
    $enom = $binding->registrarKey === 'enom';
    $schema = ['usnc', 'usap'];
    if ($enom) {
        $schema = [];
        foreach (['us_nexus'=>['C11','C12','C21','C31','C32'], 'global_cc_us'=>[], 'us_purpose'=>['P1','P2','P3','P4','P5']] as $field=>$values) {
            $schema[] = ['name'=>$field, 'child'=>$field === 'global_cc_us', 'options'=>array_map(fn($value)=>['value'=>$value,
                'requires'=>in_array($value,['C31','C32'],true)?['global_cc_us']:[]], $values)];
        }
    }
    $facts = new Facts(['register'=>[1], 'renew'=>[1], 'transfer'=>[1]], $schema, true, false, false, 'synthetic', $now, $now->modify('+1 day'));
    expect($facts->saleInputs($binding->registrarKey,'us',$action,true), 'Checkout can collect .us details for '.$binding->registrarKey.' '.$action);
    $query = new Query($binding, ['us'], $action);
    $revision = fn()=>$fixturePorts->readOffers($query, Context::Staff)[0]->revision;
    $costs = [];
    foreach (['register'=>'6.0000','renew'=>'8.0000','transfer'=>'7.0000'] as $kind=>$price) {
        $costs[] = new Cost($kind, 1, true, $price, CostUnit::TermTotal, 'synthetic', $now, $now->modify('+1 day'));
    }
    $fixturePorts->apply(new FeedObserved($binding,'us',$costs),$revision());
    $fixturePorts->apply(new FactsObserved($binding,'us',$facts),$revision());
    $fixturePorts->apply(Edit::override($binding,'us',new Intent(sell:true,transfers:$action === 'transfer')),$revision());
    $fixturePorts->apply(Edit::seller($binding,'us',[$action]),$revision());
    return Tld::where(['server_id'=>$binding->serverId,'tld'=>'us'])->sole();
}
