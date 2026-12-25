<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The DNS resolver only connects to the public address staff chose.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use App\Models\Setting;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsContext, DnsQuery, DnsResolverSettings, DohDnsReader, DohEndpoint, DohTransport, NativeDnsReader};
// An address that is not public, in any spelling, is refused when saved, and refused when read back from saved settings.
$settings = new DnsResolverSettings(new DohTransport(static fn () => throw new LogicException('No query here')), new NativeDnsReader(static fn () => []));
$settings->save(DohEndpoint::URL, DohEndpoint::IP);
foreach (['::ffff:10.0.0.1', '::ffff:127.0.0.1', '::127.0.0.1', '64:ff9b::a00:1', '64:ff9b:1::', '64:ff9b:1:ffff:ffff:ffff:ffff:ffff', '0064:FF9B:0001:ABCD:0000:0000:0A00:0001'] as $ip) {
    $endpointRefused = $settingsRefused = false;
    try { new DohEndpoint(DohEndpoint::URL, $ip); } catch (InvalidArgumentException) { $endpointRefused = true; }
    try { $settings->save(DohEndpoint::URL, $ip); } catch (InvalidArgumentException) { $settingsRefused = true; }
    same([true, true, DohEndpoint::IP], [$endpointRefused, $settingsRefused, $settings->configuration()[0]->ip], 'A nonpublic address is refused and the public one stays: '.$ip);
    $saved = Setting::where('key', DnsResolverSettings::KEY)->sole(); $saved->value = json_encode(['url' => DohEndpoint::URL, 'ip' => $ip]); $saved->save();
    same(null, $settings->configuration()[0], 'A saved nonpublic address is refused when read: '.$ip);
    $settings->save(DohEndpoint::URL, DohEndpoint::IP);
}
foreach (['64:ff9b:0:ffff::1', '64:ff9b:2::1', '2606:4700:4700::1111'] as $ip) {
    same($ip, (new DohEndpoint(DohEndpoint::URL, $ip))->ip, 'A public address next to those ranges is taken: '.$ip);
}
// The query goes to that address only: no redirect, no proxy, HTTPS only.
$options = [];
$transport = new DohTransport(static function ($request, $sent) use (&$options) {
    $options = $sent;
    $answer = ['Status' => 0, 'Question' => [['name' => 'example.com.', 'type' => 1]], 'Answer' => [['name' => 'example.com.', 'type' => 1, 'TTL' => 60, 'data' => '192.0.2.1']]];
    return (new MockHandler([new Response(200, [], json_encode($answer))]))($request, $sent);
});
same('rrset', (new DohDnsReader(new DohEndpoint(DohEndpoint::URL, DohEndpoint::IP), $transport))->read(new DnsQuery('example.com', 'A'), new DnsContext)->state, 'The resolver answers');
same([false, '', ['cloudflare-dns.com:443:1.1.1.1'], ['https']], [$options['allow_redirects'], $options['proxy'], $options['curl'][CURLOPT_RESOLVE], $options['protocols']],
    'The connection is pinned to the public address, with no redirect or proxy');
$nativeSuccessful = true; echo "DNS resolver destination passed.\n";
