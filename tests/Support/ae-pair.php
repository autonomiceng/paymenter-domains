<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, ReceiptPresence as Presence};
use Paymenter\Extensions\Gateways\AeStripe\Sdk\Lib\ApiRequestor;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway as Owner;

// Register the charge for the gateway's read and keep the expanded copy in the payment fixture.
function pairedCharge(array $intent): array
{
    return (array) StripeHttp::withCharge((object) $intent)->latest_charge;
}

function fakePairedStripe(Closure $respond): void
{
    ApiRequestor::setHttpClient(new StripeHttp(static function ($method, $url, $headers, $data) use ($respond): array {
        if ($method === 'get') {
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $data);
        }
        $reply = $respond($method, parse_url($url, PHP_URL_PATH), $data);

        return [json_encode($reply, JSON_THROW_ON_ERROR), 200, []];
    }));
}

// Reconstruct the Git tree identity from the regular exported bytes and modes.
function pairTree(string $dir): string
{
    $entries = [];
    foreach (new FilesystemIterator($dir) as $entry) {
        expect(!$entry->isLink() && ($entry->isDir() || $entry->isFile()), 'Regular AE pair entry required');
        $name = $entry->getFilename(); $path = $entry->getPathname(); $mode = $entry->isDir() ? '40000' : (($entry->getPerms() & 0100) ? '100755' : '100644');
        $bytes = $entry->isDir() ? hex2bin(pairTree($path)) : sha1('blob '.$entry->getSize()."\0".file_get_contents($path), true);
        $entries[$name.($entry->isDir() ? '/' : '')] = $mode.' '.$name."\0".$bytes;
    }
    ksort($entries, SORT_STRING); $body = implode($entries); return sha1('tree '.strlen($body)."\0".$body);
}
$pair = dirname(__DIR__, 2).'/.cache/ae-pair';
expect(realpath($pair) === $pair && !is_link($pair.'/manifest.json'), 'Verified AE pair export required');
$manifest = json_decode(file_get_contents($pair.'/manifest.json'), true, 8, JSON_THROW_ON_ERROR);
expect(preg_match('/^[a-f0-9]{40}$/D', $manifest['ae_sha'] ?? '') === 1, 'Paired AE commit required');
same($marker['commit'], $manifest['paymenter_pin'] ?? null, 'Paired native pin');
$ae = $pair.'/extension/AeStripe'; expect(realpath($ae) === $ae, 'Regular AE source required');
same($manifest['ae_tree'] ?? null, pairTree($ae), 'Paired AE tree identity');
foreach (glob($ae.'/database/migrations/*.php') as $migration) { (require $migration)->up(); }
require_once $ae.'/AeStripe.php';
$http = $pair.'/tests/Support/StripeHttp.php';
expect(realpath($http) === $http && is_file($http), 'Regular AE HTTP fake required');
same($manifest['ae_http_sha256'] ?? null, hash_file('sha256', $http), 'Paired AE HTTP fake identity');
require_once $http;
fakePairedStripe(static fn () => throw new RuntimeException('Unexpected Stripe fixture request'));
$gatewayRow = App\Models\Gateway::create(['name'=>'AE Stripe','extension'=>'AeStripe','type'=>'gateway','enabled'=>true]);
$stripeKey = 'synthetic-pair-key';
$gatewayRow->settings()->create(['key'=>'stripe_secret_key','value'=>$stripeKey]);
$gateway = new AeStripe(['stripe_webhook_secret'=>'synthetic-pair-signature','stripe_secret_key'=>$stripeKey]);
// Domains reads AE only through its published contract; a rename or signature change fails here.
same([Presence::GATEWAY_EXTENSION, Presence::INSTALL_MIGRATION], [Owner::EXTENSION, Owner::INSTALL_MIGRATION], 'Domains reads AE install history by AE identities');
expect(is_file($ae.'/database/migrations/'.Owner::INSTALL_MIGRATION.'.php') && !Owner::paidGateBooted(), 'AE settlement guard is inactive before boot');
$gateway->boot(); expect(Owner::paidGateBooted(), 'Real AE settlement guard is booted');
expect(!app()->bound(App\Services\Invoice\ProcessPaidInvoiceService::class), 'Native Paid processor remains unbound');
echo 'boot mode: paired AE '.$manifest['ae_sha'].' tree '.$manifest['ae_tree']."\n";
