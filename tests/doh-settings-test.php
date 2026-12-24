<?php
// Native encrypted settings and stock Filament, fake HTTPS only. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php'; require __DIR__.'/Support/staff-panel.php';
// DNS resolver settings also present the extension-owned site DNS default.
\Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema::install();

use App\Models\Setting;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\{Auth,DB};
use Filament\Facades\Filament;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Rights;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings as Page;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\DnsReader;
use Paymenter\Extensions\Servers\Domains\Dns\{
    DnsContext, DnsQuery, DnsResolverSettings, DohEndpoint, DohTransport, NativeDnsReader,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
$calls = $nativeCalls = 0; $response = ['status' => 200, 'body' => '{"Status":0,"Question":[{"name":"example.com","type":1}],"Answer":[{"name":"example.com","type":1,"TTL":60,"data":"192.0.2.1"}]}'];
$transport = new DohTransport(function ($request, $options) use (&$calls, &$response) { $calls++; if ($response instanceof Throwable) { throw $response; } return (new MockHandler([new Response($response['status'], [], $response['body'])]))($request, $options); });
$settings = new DnsResolverSettings($transport, new NativeDnsReader(function () use (&$nativeCalls) { $nativeCalls++; return []; }));
app()->instance(DnsResolverSettings::class, $settings);
Runtime::register();
same([null, null, false], $settings->configuration(), 'Missing settings native only');
same('native_fallback', app(DnsReader::class)->read(new DnsQuery('example.com', 'A'), new DnsContext)->source, 'Default binding uses settings composition');
same(0, $calls, 'Missing config starts no HTTPS');
$settings->save(DohEndpoint::URL, DohEndpoint::IP);
$row = Setting::where('key', DnsResolverSettings::KEY)->sole(); expect($row->encrypted, 'First save encrypted');
expect(!str_contains($row->getRawOriginal('value'), 'cloudflare'), 'Endpoint encrypted at rest');
same(DohEndpoint::URL, $settings->configuration()[0]->url, 'Native decrypt readback');
same(0, $calls, 'Saving no query');
$row->value = '{'; $row->save(); same(null, $settings->configuration()[0], 'Invalid setting native only');
same([null, "Saved settings can't be read. Checks use the server's resolver.", false], $settings->configuration(), 'Invalid reason visible');
$settings->save(DohEndpoint::URL, DohEndpoint::IP);
$row = Setting::where('key', DnsResolverSettings::KEY)->sole(); $row->encrypted = false; $row->save();
same(null, $settings->configuration()[0], 'Unencrypted setting refused'); $settings->save(DohEndpoint::URL, DohEndpoint::IP);
try { $settings->save('http://example.com', '1.1.1.1'); expect(false, 'Invalid setting refused at write'); } catch (InvalidArgumentException) {}
same(DohEndpoint::URL, $settings->configuration()[0]->url, 'Invalid save preserves setting');
foreach (['::ffff:10.0.0.1', '::ffff:127.0.0.1', '::127.0.0.1', '64:ff9b::a00:1','64:ff9b:1::','64:ff9b:1:ffff:ffff:ffff:ffff:ffff','0064:FF9B:0001:ABCD:0000:0000:0A00:0001'] as $ip) {
    $endpointRefused=$settingsRefused=false;
    try { new DohEndpoint(DohEndpoint::URL,$ip); } catch (InvalidArgumentException) { $endpointRefused=true; }
    try { $settings->save(DohEndpoint::URL,$ip); } catch (InvalidArgumentException) { $settingsRefused=true; }
    same([true,true],[$endpointRefused,$settingsRefused],'Nonpublic embedded IPv4 refuses endpoint and settings: '.$ip);
    same(DohEndpoint::IP,$settings->configuration()[0]->ip,'Rejected save preserves public bootstrap');
    $saved=Setting::where('key',DnsResolverSettings::KEY)->sole();$saved->value=json_encode(['url'=>DohEndpoint::URL,'ip'=>$ip]);$saved->save();
    same(null,$settings->configuration()[0],'Retained nonpublic embedded IPv4 refuses at read: '.$ip);
    $settings->save(DohEndpoint::URL,DohEndpoint::IP);
}
foreach(['64:ff9b:0:ffff::1','64:ff9b:2::1','2606:4700:4700::1111'] as $ip){
    same($ip,(new DohEndpoint(DohEndpoint::URL,$ip))->ip,'Adjacent global prefix remains eligible: '.$ip);
}

staffPanel(); $panel = Filament::getCurrentPanel();
$rights = [Staff::VIEW, Rights::VIEW, Rights::MANAGE]; $staff = staffUser($rights); Auth::setUser($staff);
$setRights = function ($permissions) use ($staff) { $staff->role()->first()->update(['permissions' => $permissions]); };
$setRights([]); Livewire::actingAs($staff)->test(Page::class)->assertForbidden();
$setRights([Staff::VIEW, Rights::MANAGE]); same(null, panelRowText(Livewire::actingAs($staff)->test(Page::class)->html(), 'Resolver'), 'Manage alone cannot view the resolver');
$setRights([Staff::VIEW, Rights::VIEW]);
$configured=Livewire::actingAs($staff)->test(Page::class)->assertSee('cloudflare-dns.com')->assertSee(DohEndpoint::IP)->assertActionDoesNotExist(siteAction('resolver'))->assertActionDoesNotExist(siteAction('check'));
expect(!str_contains(panelRowText($configured->html(),'Resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'Saved resolver has no missing state in its row');
same(0, $calls, 'Rendering no query'); $setRights($rights);
$page = Livewire::actingAs($staff)->test(Page::class);
$cached = static fn (string $action) => $page->instance()->getSchema('content')->getAction($action, 'sheet')->getActionFunction();
$cachedCheck = $cached('check'); $cachedSave = $cached('resolver');
$setRights([Staff::VIEW, Rights::VIEW]);
foreach ([fn() => $cachedCheck(), fn() => $cachedSave(['resolver' => 'custom', 'host' => DohEndpoint::HOST, 'ip' => DohEndpoint::IP])] as $callback) {
    try { $callback(); expect(false, 'Revoked action denied'); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(403, $e->getStatusCode(), 'Fresh permission check'); }
}
same(0, $calls, 'Revocation starts no query'); $setRights($rights);
Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->setActionData(['resolver' => 'custom', 'host' => 'http://resolver.example.org', 'ip' => '127.0.0.1'])->callMountedAction()->assertHasActionErrors(['host', 'ip']);
foreach (['::ffff:10.0.0.1','::ffff:127.0.0.1','::127.0.0.1','64:ff9b::a00:1','64:ff9b:1::','0064:FF9B:0001:ABCD:0000:0000:0A00:0001'] as $ip) {
    Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->setActionData(['resolver'=>'custom','host'=>DohEndpoint::HOST,'ip'=>$ip])->callMountedAction()->assertHasActionErrors(['ip']);
}
Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->setActionData(['resolver' => 'default'])->callMountedAction()->assertHasNoActionErrors();
same([null, null, false], $settings->configuration(), 'Server default clears the saved resolver');
Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->setActionData(['resolver' => 'custom', 'host' => 'dns.example.net/proxy/dns-query', 'ip' => '9.9.9.9'])->callMountedAction()->assertHasNoActionErrors();
same('https://dns.example.net/proxy/dns-query', $settings->configuration()[0]->url, 'A resolver keeps its own path');
Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->assertActionDataSet(['host' => 'https://dns.example.net/proxy/dns-query'])->setActionData(['ip' => '8.8.8.8'])->callMountedAction()->assertHasNoActionErrors();
$edited = $settings->configuration()[0];
same(['https://dns.example.net/proxy/dns-query','8.8.8.8'], [$edited->url,$edited->ip], 'An IP edit keeps the full resolver path');
Livewire::actingAs($staff)->test(Page::class)->mountAction(siteAction('resolver'))->setActionData(['host' => DohEndpoint::HOST, 'ip' => DohEndpoint::IP])->callMountedAction()->assertHasNoActionErrors();
same(DohEndpoint::URL, $settings->configuration()[0]->url, 'A hostname gets the usual path');
$nativeBefore = $nativeCalls;
fixtureNotifications();
$page = Livewire::actingAs($staff)->test(Page::class);
$check = static function (string $status) use ($page): void {
    $page->callAction(siteAction('check'))->assertDontSee('PRIVATE-DETAIL');
    same([$status],array_column(fixtureNotifications(),'status'),'Resolver check reports the result');
};
$check('success');
same(1, $calls, 'Check is exactly one query');
$response = new RuntimeException('PRIVATE-DETAIL');
$check('warning');
$response = new \Paymenter\Extensions\Servers\Domains\Dns\DohFailure('timeout');
$check('warning');
same(3, $calls, 'Failed check once');
foreach ([2,5,3] as $code) {
    $response = ['status' => 200, 'body' => '{"Status":'.$code.',"Question":[{"name":"example.com","type":1}]}'];
    $check('warning');
}
same($nativeBefore, $nativeCalls, 'Bounded check never calls native');
$response = new \Paymenter\Extensions\Servers\Domains\Dns\DohFailure('timeout');
$beforeFallback = $nativeCalls;
$answer = $settings->reader()->read(new DnsQuery('example.com', 'A'), new DnsContext);
same(['native_fallback', $beforeFallback + 1], [$answer->source, $nativeCalls], 'A failed lookup uses the server resolver once');
Setting::where('key', DnsResolverSettings::KEY)->delete();
$before = $calls; $missing = Livewire::actingAs($staff)->test(Page::class)->assertActionDoesNotExist(siteAction('check'));
$row = settingsRowValue($missing->html(), 'Resolver'); same([\Paymenter\Extensions\Servers\Domains\Presentation\Plain::ServerDefault->label(), null], [$row['word'] ?? null, $row['tone'] ?? null], 'No saved resolver reads as the server default, with no tone');
expect(!str_contains(panelRowText($missing->html(), 'Resolver'), \Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()), 'No saved resolver is the server default, not a warning');
same(['ok' => false, 'message' => "No resolver set. Checks use the server's resolver."], $settings->check(), 'Missing settings check names the cause');
same($before, $calls, 'Missing settings check no network');
putenv('SSLKEYLOGFILE=/synthetic-disabled');
same([null, 'Turn off SSLKEYLOGFILE on the server to use a custom resolver.', true], $settings->configuration(), 'TLS logging has a visible native-only reason');
putenv('SSLKEYLOGFILE');
// Automatic actions show the scheduler's own timings, so the panel can't drift from the code.
$auto=Livewire::actingAs($staff)->test(Page::class);
foreach([\Paymenter\Extensions\Servers\Domains\Presentation\Fact::waits(\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries::WAITS)->text,
    \Paymenter\Extensions\Servers\Domains\Presentation\Fact::waits([\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::WAIT_DAYS*86400])->text] as $wait){$auto->assertSee($wait);}
echo "Encrypted resolver settings, native binding, staff permissions, validation and bounded check states passed.\n"; $nativeSuccessful = true;
