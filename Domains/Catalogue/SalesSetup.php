<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Illuminate\Support\Facades\{Auth, DB, Log};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Accounts\AccountReadBudget, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;

/** Local staff preview and one confirmation for a specific set of target offers. */
final readonly class SalesSetup
{
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }

    public function __construct(private Writer $writer, private Clock $clock, private AccountBindings $bindings,
        private \Closure $feature, private \Closure $requestFacts) {}

    /** Accounts of the same type that take new sales now and whose login works. @return list<int> */
    private static function targets(int $from): array
    {
        $type = Account::where('server_id', $from)->value('environment');
        return Account::where('environment', $type)->where('server_id', '!=', $from)->orderBy('server_id')->get()
            ->filter(static fn (Account $a) => Accounts::salesStop($a) === null && AccountReadBudget::loginRefused((int) $a->server_id) === null)
            ->map(static fn (Account $a) => (int) $a->server_id)->values()->all();
    }
    private function move(int $from, ?int $to): SalesMove { return new SalesMove($from, $to, $this->clock, $this->bindings, $this->feature); }

    /** What turning New sales off here does: its TLDs move to the account that can take the most, for staff who may change registrars. */
    public function salesOff(int $from): array
    {
        $best = $this->move($from, null)->plan();
        foreach (Staff::can(Review::permission('seller')) ? self::targets($from) : [] as $to) {
            $plan = $this->move($from, $to)->plan();
            if (count($plan['moved']) > count($best['moved'])) { $best = $plan; }
        }
        return $best;
    }
    public function sales(Review $review, bool $on, ?int $to): void
    {
        if ($to !== null && ($on || !in_array($to, self::targets($review->serverId), true))) { throw new \DomainException(Review::CHANGED); }
        $this->writer->sales($review, $this->move($review->serverId, $to), $on, fn () => $this->bindings->setSales($review->serverId, $on));
    }

    private function draft(int $serverId, array $suffixes, array $options): SalesSetupDraft
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Sales setup requires the outer writer.'); }
        return new SalesSetupDraft($serverId, $suffixes, $options, $this->clock, $this->bindings, $this->feature);
    }

    public function preview(int $serverId, array $suffixes, array $options): array
    {
        $plan = $this->draft($serverId, $suffixes, $options)->plan();
        return ['rows' => $plan['rows'], 'review_key' => $plan['entries'] === [] ? null :
            Review::ticket((int) Auth::id(), $serverId, null, 'sales_setup', $plan['stamp'])];
    }

    public function save(int $serverId, array $suffixes, array $options, string $reviewKey, string $reason): array
    {
        $draft = $this->draft($serverId, $suffixes, $options);
        $review = new Review((int) Auth::id(), $serverId, null, 'sales_setup', $reviewKey, $reason);
        $result = $this->writer->reviewed($review, $draft);
        $binding = $result['binding'];
        unset($result['binding']);
        $result['facts_hint_failed'] = [];
        foreach ($result['rows'] as $name) {
            try { ($this->requestFacts)($binding, $name); }
            catch (\Throwable $error) {
                $result['facts_hint_failed'][] = $name;
                try {
                    Log::warning('Domains sales setup facts request deferred.', ['server_id' => $serverId, 'tld' => $name, 'exception_class' => $error::class]);
                } catch (\Throwable) {
                    // The save and its audit have committed. Keep the receipt if diagnostics fail.
                }
            }
        }
        return $result;
    }
}
