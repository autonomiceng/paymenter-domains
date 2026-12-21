<?php
// Normal installed adapters around independent synthetic account/offer evidence.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
function installedModuleRouting($bindings,$precheck): array
{
    $prices=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue();
    $native=new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue();
    foreach([
        \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class=>$bindings,
        \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue::class=>$prices,
        \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::class=>$native,
    ] as $type=>$value){app()->instance($type,$value);}
    app()->instance(\Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck::class,$precheck);
    config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,
        'domains.enom_writes.registration'=>true,'domains.enom_writes.renewal'=>true,'domains.enom_writes.transfer'=>true]);
    // Explicit local fixture premise; never inferred from the read reply or staff sales intent.
    foreach(\Paymenter\Extensions\Servers\Domains\Models\Account::where('registrar_key','enom')->get() as $account){
        $binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
        foreach([\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::class,\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::class] as $type){
            \App\Models\Server::findOrFail($binding->serverId)->settings()->updateOrCreate(['key'=>$type::KEY],
                ['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$binding->fingerprint,...$type::protocol($binding)])]);
        }
    }
    installedFixtureRenewalReviews();
    foreach([
        \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts::class,
        \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class,
        \Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility::class,
        \Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class,
        \Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,
        \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing::class,
        \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class,
        \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter::class,
    ] as $type){app()->forgetInstance($type);}
    \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();
    (new \Paymenter\Extensions\Servers\Domains\Domains)->boot();
    return [$prices,$native];
}

/** Synthetic financial ports retain the real installed scheduler producer. */
function installedRuntimePorts(): \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts
{
    $ports=new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
    $ports->registerInitialManagedRecordObservations(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::initialManagedRecordObservations(...));
    return $ports;
}

/** Checkout includes annual renewal pricing, so its installed fixture reviews that switch explicitly. */
function installedFixtureRenewalReviews(): void
{
    // A one-registrar wire composition does not enroll its unused synthetic neighbour.
    if(!app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::class)->hasRegistrar('namesilo')){return;}
    foreach(\Paymenter\Extensions\Servers\Domains\Models\Account::where('registrar_key','namesilo')->get() as $account){
        $binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
        $actor=\App\Models\User::where('email','fixture-enrollment@example.test')->sole();
        $type=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
        $review=new $type($actor->id,$binding->serverId,null,'test_renewal',$type::ticket($actor->id,$binding->serverId,null,'test_renewal',$type::stamp($binding->serverId,null)),'Synthetic installed annual renewal review');
        \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\NameSiloFeatureSettings::review($review,['accept'=>true,'verified'=>true],'renewal');
        expect(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\NameSiloFeatureSettings::accepted($binding,'renewal'),'Installed synthetic annual renewal acceptance is explicit');
    }
}
