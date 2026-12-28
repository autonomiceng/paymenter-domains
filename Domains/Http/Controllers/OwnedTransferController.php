<?php
// Enom 444f31c DomainController::transfer; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Presentation\TransferWay;
/** Public entry only. Checks and native cart admission retain the storefront's independent proof. */
final readonly class OwnedTransferController
{
    public function __construct(private Storefront $storefront) {}
    public function show(Request $request)
    {
        $rows = array_column($this->storefront->catalogueEndings(), null, 'tld');
        $endings = array_filter($rows, static fn ($row) => isset($row['transfer']) || ($row['transfersOn'] ?? false));
        $online = array_filter($endings, static fn ($row) => $row['transfer'] !== null);
        $names = array_keys($endings);
        $raw = $request->query('name');
        $raw = is_string($raw) ? substr($raw, 0, 300) : '';
        $parsed = $request->query->has('name') ? StorefrontController::parseName($raw) : ['sld' => null, 'ending' => null, 'error' => null];
        $chosen = $request->query('tld');
        $chosen = is_string($chosen) ? strtolower(trim($chosen)) : '';
        $requested = $parsed['ending'] ?? $chosen;
        $error = $parsed['error'];
        // The field holds the whole name, a link's own ending included.
        $name = $error === null && $parsed['sld'] !== null && $requested !== '' ? $parsed['sld'].'.'.$requested : $raw;
        if ($endings && $error === null && $parsed['sld'] !== null && $requested === '') {
            $error = StorefrontController::endingMissing($parsed['sld']);
        } elseif ($rows && $error === null && $requested !== '' && !isset($endings[$requested])) {
            $ending = strlen($requested) <= 190 && preg_match('/^[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63})*$/D', $requested)
                ? $requested : null;
            $error = StorefrontController::subdomain($requested, $names) ?? TransferWay::refusal($ending).' Contact support for help transferring this domain.';
        }

        $preferred = isset($endings[$requested]) ? $requested : StorefrontController::defaultEnding(array_keys($online) ?: $names);
        $sld = $parsed['sld']; $selected = $endings[$preferred] ?? [];
        $quote = $error === null && $selected && $selected['transfer'] === null;
        $results = $sld !== null && $error === null && isset($selected['transfer'])
            ? [['domain' => $sld.'.'.$preferred, 'sld' => $sld, 'tld' => $preferred, 'status' => 'idle', 'testEnvironment' => $selected['testEnvironment']]] : [];
        return view('domains::transfer', compact('endings', 'online', 'rows', 'name', 'preferred', 'sld', 'error', 'quote', 'results') + [
            // A search's link names the TLD apart. The Check button doesn't, and always asks live.
            'kept' => $request->query->has('tld'),
            'testEnvironment' => $this->storefront->testMode(), 'checkKey' => FormKeys::issue($request, 'search'),
        ]);
    }
}
