<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Gateways\AeStripe\{AeStripe, ReceiptPresence as Presence};
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway as Owner;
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
require_once $ae.'/AeStripe.php'; App\Models\Gateway::create(['name'=>'AE Stripe','extension'=>'AeStripe','type'=>'gateway','enabled'=>true]);
$gateway = new AeStripe(['stripe_webhook_secret'=>'synthetic-pair-signature','stripe_secret_key'=>'synthetic-pair-key']);
// Domains reads AE only through its published contract; a rename or signature change fails here.
same([Presence::GATEWAY_EXTENSION, Presence::INSTALL_MIGRATION], [Owner::EXTENSION, Owner::INSTALL_MIGRATION], 'Domains reads AE install history by AE identities');
expect(is_file($ae.'/database/migrations/'.Owner::INSTALL_MIGRATION.'.php') && !Owner::paidGateBooted(), 'AE settlement guard is inactive before boot');
$gateway->boot(); expect(Owner::paidGateBooted(), 'Real AE settlement guard is booted');
expect(!app()->bound(App\Services\Invoice\ProcessPaidInvoiceService::class), 'Native Paid processor remains unbound');
echo 'boot mode: paired AE '.$manifest['ae_sha'].' tree '.$manifest['ae_tree']."\n";
