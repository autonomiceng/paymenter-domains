<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
require dirname(__DIR__).'/native-app.php';require __DIR__.'/commerce.php';require __DIR__.'/native-commerce.php';require __DIR__.'/installed.php';require_once __DIR__.'/staff-panel.php';
use App\Models\{Invoice,Service};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{NativePresenter, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{HolderPricing, NativeCatalogue, PriceCatalogue};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
// Real fresh installed routing; synthetic registry evidence stays independent of native ownership/finances.
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
$entry=new Domains;$entry->installed();extract(commerceFixture(true,static fn()=>null));
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);app()->instance(NativeCatalogue::class,$native);app()->instance(PriceCatalogue::class,$prices);
// Use the normal installed adapters rather than binding module-only private ports into the container.
$prices=new PriceCatalogue();$native=new NativeCatalogue();
foreach([PriceCatalogue::class=>$prices,NativeCatalogue::class=>$native] as $type=>$value){app()->instance($type,$value);}
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,'domains.enom_writes.renewal'=>true]);
$enom=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole());
\App\Models\Server::find($enom->serverId)->settings()->updateOrCreate(['key'=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::KEY],['type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$enom->fingerprint,...\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal::protocol($enom)])]);
require_once __DIR__.'/installed-module-routing.php';installedFixtureRenewalReviews();
app()->offsetUnset(RuntimePorts::class);\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::reset();
// FreshInstallation inspects these adapters before the module fixture replaces its bindings.
foreach([\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class,CheckoutEligibility::class,CartAdmission::class,InvoiceBinding::class,HolderPricing::class,OwnedDomains::class,NativePresenter::class] as $type){app()->forgetInstance($type);}
$entry->boot();installedPanel();
