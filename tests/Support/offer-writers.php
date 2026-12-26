<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Edit,Query};
use Paymenter\Extensions\Servers\Domains\Models\{Account,SalesPolicy,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

function activeFixtureSeller(CallerPorts $ports,string $tld,int $selection,?int $server,bool $register,bool $transfer): void
{
    $policy=SalesPolicy::where('tld',$tld)->firstOrFail();
    if((int)$policy->revision!==$selection){throw new DomainException('Synthetic seller revision changed');}
    $target=$server??$policy->server_id??Tld::where('tld',$tld)->value('server_id');
    $b=AccountBindings::binding(Account::where('server_id',$target)->sole());
    $q=new Query($b,[$tld],'register');$revision=$ports->readOffers($q,Context::Staff)[0]->revision;
    $actions=[];if($register){$actions[]='register';}if($transfer){$actions[]='transfer';}
    $ports->apply(Edit::seller($b,$tld,$server===null?[]:$actions),$revision);
}
/** Pure fixture publication uses the real writer. Staff flows keep their real review/command path. */
function activeFixtureRepublish(CallerPorts $ports,FakeClock $clock,Tld|int $ending,?DateTimeImmutable $now=null,mixed ...$legacy): void
{
    if(array_filter($legacy,static fn($value)=>$value!==null)){throw new DomainException('Typed catalogue command required');}
    if($now!==null&&$now>$clock->now()){$clock->instant=$now;}
    $t=$ending instanceof Tld?$ending:Tld::findOrFail($ending);
    $b=AccountBindings::binding(Account::where('server_id',$t->server_id)->sole());
    $q=new Query($b,[$t->tld],'register');
    $ports->apply(Edit::republish($b,$t->tld),$ports->readOffers($q,Context::Staff)[0]->revision);
}

function activeFixtureEligibility($bindings,$clock,AcquisitionOffers $offers,$transfers=null): \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility
{
    $port=new class($bindings,$clock,$transfers) extends \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility {
        public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
        protected function catalogue(): \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers {return $this->fixtureOffers;}
    };$port->fixtureOffers=$offers;return $port;
}
function activeFixtureAdmission($native,AcquisitionOffers $offers,$eligibility): \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission
{
    $port=new class($native,$eligibility) extends \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission {
        public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
        protected function catalogue(): \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers {return $this->fixtureOffers;}
    };$port->fixtureOffers=$offers;return $port;
}
function activeFixtureStops(CallerPorts $ports,Tld $t,array $stops): void
{
    $b=AccountBindings::binding(Account::where('server_id',$t->server_id)->sole());
    $saved=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($t->fresh()->catalogue_intent);$raw=array_intersect_key($saved,get_object_vars(new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent));$raw['stops']=$stops;
    $q=new Query($b,[$t->tld],'register');
    $ports->apply(Edit::override($b,$t->tld,new \Paymenter\Extensions\Servers\Domains\Catalogue\Intent(...$raw),$saved['pricing_rule']??null),$ports->readOffers($q,Context::Staff)[0]->revision);
}

/** Arrange provider observations through the real Writer, never a saved acceptance setting. */
function fixtureOfferFacts($binding): object
{
    $rows=[];
    foreach(Tld::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->get() as $t){
        $f=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::facts($t->catalogue_facts);
        if($f===null){continue;}
        $rows[$t->tld]=[...$f->terms,'registry'=>$f->registryFields===[],'renewal_safe'=>$f->renewalSafe];
    }
    return (object)['endings'=>$rows];
}
function fixtureObserveOfferFacts(CallerPorts $ports,FakeClock $clock,$binding,array $endings): void
{
    $clock->instant=$clock->now()->modify('+1 second');
    $known=Tld::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->pluck('tld')->all();
    foreach(array_unique([...$known,...array_keys($endings)]) as $name){
        $row=$endings[$name]??[];$q=new Query($binding,[$name],'register');
        $facts=new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(
            ['register'=>$row['register']??[],'renew'=>$row['renew']??[],'transfer'=>$row['transfer']??[]],
            $row['registry_fields']??(($row['registry']??false)?[]:null),$row['renewal_safe']??false,false,false,'synthetic',$clock->now(),$clock->now()->modify('+1 day'));
        $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FactsObserved($binding,$name,$facts),$ports->readOffers($q,Context::Staff)[0]->revision);
    }
}
/** @param list<array{string,int,string}> $rates Action, years and annual cost. */
function fixtureObserveOfferEntry(CallerPorts $ports,FakeClock $clock,\Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,string $tld,array $rates): void
{
    $clock->instant=$clock->now()->modify('+1 second');$costs=[];
    foreach($rates as [$action,$term,$perYear]){
        $costs[]=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost($action,$term,true,$perYear,
            \Paymenter\Extensions\Servers\Domains\Data\CostUnit::Annual,'synthetic',$clock->now(),$clock->now()->modify('+1 day'));
    }
    $q=new Query($binding,[$tld],'register');
    $ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,$tld,$costs),$ports->readOffers($q,Context::Staff)[0]->revision);
}

function activeFixtureStorefront(AcquisitionOffers $offers,$native,$bindings,$eligibility,$clock): \Paymenter\Extensions\Servers\Domains\Storefront\Storefront
{
    // Validate and construct installed routing before replacing its Storefront with this synthetic adapter.
    // A real native holding checkout otherwise inspects the fixed fixture override as an installed route.
    \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers::class);
    $port=new class($native,$bindings,$eligibility,$clock) extends \Paymenter\Extensions\Servers\Domains\Storefront\Storefront {
        public \Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers $fixtureOffers;
        protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers {return $this->fixtureOffers;}
    };$port->fixtureOffers=$offers;return $port;
}
