<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

/** What becomes of the TLDs one account sells when its New sales go off: each moves to $to when that account can register it
 * now, and stops selling otherwise. That is the only question. What it sells here travels with it, and transfers $to can't take yet
 * wait there, whatever the cause. The dialog and the write make the same plan. */
final readonly class SalesMove
{
    /** TLDs one draft plans. Each draft reads every account once and holds its rows until it is done: staff review 25, a move takes more. */
    public const DRAFT = 100;

    public function __construct(public int $from, public ?int $to, private Clock $clock, private AccountBindings $bindings, private \Closure $feature) {}

    /** @return array<string,list<string>> the TLDs whose new orders this account takes, each with what it sells of it */
    public static function selling(int $server): array
    {
        $defaults = OfferState::decode(Account::where('server_id', $server)->sole()->catalogue_defaults);
        $policies = DB::table('domains_sales_policies')->where('server_id', $server)->get()->keyBy('tld');
        $selling = [];
        foreach (Tld::where('server_id', $server)->whereIn('tld', $policies->keys())->orderBy('tld')->get() as $t) {
            try { $selling[$t->tld] = OfferState::soldActions($t, $defaults, $policies[$t->tld]); }
            catch (\JsonException|\TypeError) { /* Settings that can't be read sell nothing. */ }
        }
        return array_filter($selling);
    }

    /** @return array{to:?int,entries:array<string,array{0:Edit,1:Revision}>,moved:list<string>,stopped:list<string>,repriced:int,paused:int} */
    public function plan(): array
    {
        $selling = self::selling($this->from);
        $entries = $groups = []; $repriced = $paused = 0;
        foreach ($this->to === null ? [] : $selling as $name => $actions) { $groups[implode(' ', $actions)][] = $name; }
        foreach ($groups as $actions => $names) {
            foreach (array_chunk($names, self::DRAFT) as $chunk) {
                $draft = (new SalesSetupDraft($this->to, $chunk, ['register' => str_contains($actions, 'register'),
                    'transfer' => str_contains($actions, 'transfer'), 'pricing' => 'keep'], $this->clock, $this->bindings, $this->feature, move: true))->plan();
                foreach ($draft['entries'] as $name => $entry) {
                    ['prices' => $prices, 'previous_retail' => $retail, 'previous_sales' => $sales] = $draft['rows'][$name];
                    $sold = array_map(static fn ($price) => $price['after'], array_filter($prices, static fn ($price) => $price['available']));
                    $takes = static fn (string $action): bool => preg_grep('/^'.$action.':/', array_keys($sold)) !== [];
                    if (!$takes('register')) { continue; }
                    $entries[$name] = $entry;
                    $paused += (int) (str_contains($actions, 'transfer') && !$takes('transfer'));
                    // Only what customers could buy here has an old price: the terms on sale, and the renewal that comes with them.
                    $bought = $sales === [] ? [] : array_intersect_key($retail, $sales + ['renew:1' => true]);
                    $repriced += (int) !OfferState::equivalent(array_intersect_key($bought, $sold), array_intersect_key($sold, $bought));
                }
            }
        }
        return ['to' => $this->to, 'entries' => $entries, 'moved' => array_keys($entries),
            'stopped' => array_keys(array_diff_key($selling, $entries)), 'repriced' => $repriced, 'paused' => $paused];
    }
}
