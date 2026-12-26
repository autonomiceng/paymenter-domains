<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureTransferRegistrars=['enom'];
require __DIR__.'/Support/owned.php';
require __DIR__.'/Support/web-visit.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Route};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
$store=activeFixtureStorefront($offers, $native,$bindings,activeFixtureEligibility($bindings,$clock, $offers),$clock);
app()->instance(Storefront::class,$store);storefrontViews();
$route=Route::getRoutes()->getByName('domains.domains.transfer');
expect($route!==null,'A real transfer entry is registered');
expect(in_array('web',$route->gatherMiddleware(),true)&&!in_array('auth',$route->gatherMiddleware(),true),'Transfer entry supports guests in the native web session');
// Each visit is a real web-kernel request. A signed-in customer comes back only through the saved session cookie.
$visit=webVisit(...);
$path=static fn(string $url):string=>(string)parse_url($url,PHP_URL_PATH);
$back=static function(string $html)use($path):array {
    $links=[];foreach(storefrontDom($html)->query('//nav[@aria-label="Breadcrumb"]//a') as $link){$links[]=[$path($link->getAttribute('href')),trim($link->textContent)];}
    return $links;
};
$list=[$path(route('domains.domains.index')),'Domains'];
$response=$visit(null,'/domains/transfer');
same([200,200,200],[$response->getStatusCode(),$visit(null,'/domains/register')->getStatusCode(),$visit(null,'/domains/pricing')->getStatusCode()],'shop.guest: Guest reaches the real pages without a login redirect');
$transfer=storefrontDom($response->getContent());
same(1,$transfer->query('//nav[@aria-label="Get a domain"]//a[@aria-current="true" and normalize-space()="Transfer"]')->length,'Transfer tab is current');
same([],$back($response->getContent()),'Guest transfer has no breadcrumb: the Register tab is the way to registration');
// A site that asks for verified email keeps the domain list from customers who have not verified yet.
config(['settings.mail_must_verify'=>true]);
$user->forceFill(['email_verified_at'=>now()])->save();$unverified=commerceUser();$unverified->forceFill(['email_verified_at'=>null])->save();
same(200,$visit($user,'/domains')->getStatusCode(),'A verified customer can open the domain list');
same(302,$visit($unverified,'/domains')->getStatusCode(),'An unverified customer is sent to verify before the domain list');
foreach(['verified'=>[$user,[$list]],'unverified'=>[$unverified,[]]] as $case=>[$who,$expected]){
    $response=$visit($who,'/domains/transfer');same(200,$response->getStatusCode(),'Signed-in '.$case.' customer reaches transfer');
    same($expected,$back($response->getContent()),'Transfer links back only to a domain list the '.$case.' customer can open');
    $response=$visit($who,'/domains/register');same(200,$response->getStatusCode(),'Signed-in '.$case.' customer reaches registration');
    same($case==='verified'?[$list]:[],$back($response->getContent()),'Registration links back only to a domain list the '.$case.' customer can open');
    $response=$visit($who,'/domains/pricing');same(200,$response->getStatusCode(),'Signed-in '.$case.' customer reaches prices');
    same($case==='verified'?[$list]:[],$back($response->getContent()),'Prices link back only to a domain list the '.$case.' customer can open');
}
config(['settings.mail_must_verify'=>false]);
same([$list],$back($visit($unverified,'/domains/transfer')->getContent()),'Without required verification every signed-in customer goes back to the domain list');
Auth::logout();
$data=storefrontData();$search=storefrontDom(view('domains::search',$data)->render());
same(1,$search->query('//nav[@aria-label="Get a domain"]//a[@aria-current="true" and normalize-space()="Register"]')->length,'Register tab is current');
$row = $search->query('//li[@data-state="available"]')->item(0);
same(['10', '$1,234.00'], [$search->evaluate('string(.//select[@name="term"]/option[@selected]/@value)', $row),
    $search->evaluate('string(.//*[@data-register-total])', $row)], 'The selected ten-year term shows its exact total');
same(['1200', '3000', '123400'], array_map(static fn ($option) => $option->getAttribute('data-cents'),
    iterator_to_array($search->query('.//select[@name="term"]/option', $row))), 'shop.years: Each search term provides its exact quote to the order form');
same(0,$transfer->query('//form[@role="search"]/@novalidate')->length,'Transfer keeps native required validation');
same(1,$transfer->query('//input[@name="name" and @required and @pattern]')->length,'Whitespace names fail native form validation');
foreach(['/domains/register','/domains/transfer'] as $page){
    same(false,str_contains($visit(null,$page)->getContent(),'role="alert"'),'A first visit shows no error');
    foreach(['','%20%20'] as $empty){
        $errors=storefrontDom($visit(null,$page.'?name='.$empty)->getContent())->query('//p[@role="alert"]');
        same([1,'Enter a domain name.'],[$errors->length,trim($errors->item(0)?->textContent??'')],'An empty search says what to enter');
    }
}
$nativeSuccessful=true;echo "Native guest transfer entry, tabs and exact year choices passed.\n";
