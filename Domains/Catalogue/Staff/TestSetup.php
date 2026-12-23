<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;

use App\Models\User;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Sleep;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, OfferScheduler, OfferState, SalesSetup, SalesSetupDraft, StaffCatalogue, TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Contracts\{AvailabilityList, Clock, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Disposition, RequestBudget, RequestContext, RequestOrigin, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SiteRules, StaffSettingsReview, StaffSettingsWrites};

/**
 * Enom or NameSilo TEST catalogue setup for one account, run by a named staff user. Prepare records the staff choices a demo
 * needs through the reviewed writers; refresh reads the account feed and each sold ending's facts once through the
 * catalogue worker. Our Enom TEST send budget bounds a run, not an endings count: a read the budget cannot cover is
 * deferred and stops the run, facts already read stay current, and the next run reads only the rest. Neither retries a
 * failed, deferred or busy read, and both end by resolving each current storefront offer to this seller.
 */
final class TestSetup
{
    /** Account feed reads plus two facts reads for each ending that is not ready. */
    private const FEED_UNITS = 5;
    private const TURNS = 202;

    private readonly AccountBinding $binding;
    private readonly int $server;

    public function __construct(private readonly Account $account, private readonly User $staff)
    {
        $this->binding = AccountBindings::binding($account);
        $this->server = (int) $account->server_id;
        Auth::setUser($staff);
    }

    /**
     * Endings this account sells now, by the catalogue's sold rule; no provider reads. An ending whose current registrar
     * facts rule out registration has no storefront offer to check, so it is left out until its facts change.
     */
    public function selected(): array
    {
        $b = $this->binding;
        $policies = DB::table('domains_sales_policies')->where(['server_id' => $this->server, 'account_fingerprint' => $b->fingerprint, 'registrar_key' => $b->registrarKey])
            ->where(static fn ($q) => $q->where('register_enabled', true)->orWhere('transfer_enabled', true))->orderBy('id')->get()->keyBy('tld');
        $defaults = OfferState::decode(Account::where('server_id', $this->server)->value('catalogue_defaults'));
        [$now, $dns] = [app(Clock::class)->now(), SiteDnsDefault::serves($b->registrarKey)];
        return Tld::where(['server_id' => $this->server, 'registrar_key' => $b->registrarKey, 'account_fingerprint' => $b->fingerprint])
            ->whereIn('tld', $policies->keys())->orderBy('id')->get()
            ->filter(static fn (Tld $tld) => OfferState::sold($tld, $defaults, $policies[$tld->tld])
                && OfferTerms::termsBlock(OfferState::facts($tld->catalogue_facts), $b->registrarKey, $tld->tld, true, TermSupport::MAX_YEARS, false, $now, $dns) === null)
            ->pluck('tld')->values()->all();
    }

    /** Estimated provider reads for the next refresh: facts that expire while it runs add reads not counted here. */
    public function refreshUnits(): int
    {
        $scheduler = self::scheduler();
        $units = self::FEED_UNITS;
        foreach ($this->selected() as $ending) {
            if ($scheduler->status($this->binding, $ending)['state'] !== 'ready') { $units += 2; }
        }
        return $units;
    }

    /**
     * Staff choices for a TEST demo: the account feed, then facts for each given ending, the TEST renewal
     * and management reviews, the site rules nobody has saved, processing, and this seller with
     * registration for each given ending that has no seller yet. $endings maps ending => longest registration term.
     */
    public function prepare(array $endings): void
    {
        if (!$endings) { throw new \DomainException('Name at least one ending to prepare'); }
        $this->requireRights([...self::PREPARE_ACTIONS, ...array_keys(self::RULES)]);
        (new StaffSettingsReview((int) $this->staff->id, $this->server, null, 'import', '', 'Prepare the '.$this->label().' catalogue'))->lockActor();
        $feed = self::scheduler()->status($this->binding);
        // Account verification queues the first feed read; a finished or publishing feed is reused.
        $previous = $feed['succeeded_at'] ?? null;
        $this->drain(null, $previous !== null && ($feed['state'] === 'ready' || !empty($feed['remaining'])), $previous);
        $this->readFacts(array_keys($endings));
        $settings = RegistrarRegistry::settings($this->binding);
        if (!$settings->purchaseAccepted('renewal')) { $this->write('test_renewal', ['accept' => true, 'verified' => true]); }
        if (!$settings->managementAccepted()) { $this->write('test_management', ['accept' => true, 'verified' => true]); }
        self::siteRules($this->staff, keepSaved: true);
        if (!$this->account->fresh()->processing_enabled) { $this->write('processing', ['confirmed' => true, 'enabled' => true]); }
        $catalogue = self::catalogue();
        foreach ($endings as $ending => $longest) {
            $tld = Tld::where('server_id', $this->server)->where('tld', $ending)->first()
                ?? throw new \DomainException('The account feed has no .'.$ending.' ending. Name an ending this '.$this->label().' account offers');
            if ($catalogue->page(collect([$tld]))[$tld->id]['seller'] !== null) { continue; }
            $this->write('seller', ['seller' => $this->server, 'register' => true, 'transfer' => false], (int) $tld->id);
            $this->write('acceptance', ['sell' => ['choices' => [$ending => 'sell'], 'terms' => [$ending => ['longest' => $longest, 'transfer' => false]]]], (int) $tld->id);
        }
        $this->requireSaleable(array_keys($endings));
    }

    /**
     * Sells every ending in this account's feed that no other account sells, for registration and transfer at every term,
     * after turning on TEST transfers. Endings this account already sells are widened, not skipped, so a rerun restores
     * the full catalogue. An ending whose terms refuse transfers sells registration alone. Set up sales refuses an
     * unpriced ending or one the registrar facts rule out; each stays listed with the reason staff see. The catalogue
     * worker reads the facts each new sale lacks; a NameSilo account also checks each ending's availability once.
     */
    public function sellAll(): array
    {
        $this->requireRights(self::SELL_ACTIONS);
        $setup = SalesSetup::routed() ?? throw new \DomainException('The catalogue is not active. Finish Domains installation first');
        return $this->applySale($setup, $this->salePlan());
    }

    /**
     * The whole sale, decided before any write: the endings to sell, the endings another account sells, and the refusals.
     * Set up sales republishes every offer of a TLD it changes, so a feed TLD a live account also offers is refused first,
     * whoever sells it.
     */
    private function salePlan(): array
    {
        $b = $this->binding;
        $feed = Tld::where(['server_id' => $this->server, 'registrar_key' => $b->registrarKey, 'account_fingerprint' => $b->fingerprint])->orderBy('tld')->pluck('tld')->all();
        $live = Tld::whereIn('server_id', Account::where('environment', '!=', 'test')->select('server_id'))->whereIn('tld', $feed)->distinct()->pluck('tld')->all();
        $sellers = SalesPolicy::whereIn('tld', $feed)->pluck('server_id', 'tld');
        $open = array_diff($feed, $live);
        $sell = array_values(array_filter($open, fn (string $tld): bool => (int) ($sellers[$tld] ?? $this->server) === $this->server));
        return ['sell' => $sell, 'other_seller' => array_values(array_diff($open, $sell)), 'refused' => array_fill_keys($live, self::LIVE_OFFER)];
    }

    /**
     * NameSilo's TEST server never answers an availability check for some endings, and such an ending fails every name
     * checked with it. Each ending gets one check: a list of PROBE_WIDTH clears most endings in one read, and each ending a
     * list leaves unanswered is checked alone. When other endings answer, an ending with no answer is not sold, and a sale
     * already running stops, so searches and suggestions skip it; when none answers, the server is down and nothing changes.
     * A later run checks it again, and Set up sales restarts it with the other endings once it answers.
     */
    private function withoutUnanswered(array $plan): array
    {
        if ($this->binding->registrarKey !== 'namesilo' || $plan['sell'] === []) { return $plan; }
        $driver = app(AccountBindings::class)->reader($this->server);
        $answered = [];
        foreach (array_chunk($plan['sell'], self::PROBE_WIDTH) as $chunk) {
            $list = $this->answered($driver, $chunk);
            foreach ($list as $ending => $answer) {
                $answered[$ending] = $answer || count($chunk) > 1 && $this->answered($driver, [$ending])[$ending];
            }
        }
        if (!in_array(true, $answered, true)) {
            throw new \DomainException('NameSilo\'s TEST server answered no availability check, so nothing was sold or stopped. Check that the'
                .' NameSilo TEST server is up, then run domains:test-catalogue again');
        }
        $catalogue = self::catalogue();
        foreach (array_keys($answered, false, true) as $ending) {
            $tld = Tld::where(['server_id' => $this->server, 'tld' => $ending])->sole();
            if ($catalogue->setting($tld, 'enabled')) { $this->write('acceptance', ['sell' => ['choices' => [$ending => 'skip']]], (int) $tld->id, self::UNANSWERED); }
            $plan['refused'][$ending] = self::UNANSWERED;
        }
        $plan['sell'] = array_keys($answered, true, true);
        return $plan;
    }

    /**
     * @return array<string,bool> Whether NameSilo answered a register check for a name on each ending, from one read. A read
     * the account's minute budget defers waits for the next minute, so a long catalogue paces itself.
     */
    private function answered(RegistrarDriver&AvailabilityList $driver, array $endings): array
    {
        $names = array_combine($endings, array_map(static fn (string $ending): string => self::PROBE_LABEL.'.'.$ending, $endings));
        $clock = app(Clock::class);
        for ($wait = 0; ; ++$wait) {
            $context = new RequestContext($driver->binding(), RequestOrigin::Background, $clock->now()->modify('+'.self::PROBE_SECONDS.' seconds'),
                new RequestBudget(1), $clock, Runtime::limiter());
            try { $results = $driver->availabilityList(array_values($names), $context); break; }
            catch (ReadDeferred) {
                if ($wait === self::BUDGET_WAITS) {
                    throw new \DomainException('The account\'s catalogue reads for this minute are used up, so nothing was sold. Run again in a minute');
                }
                Sleep::for(self::BUDGET_WAIT_SECONDS)->seconds();
            }
        }
        return array_map(static function (string $name) use ($results): bool {
            if ($results[$name]->sendState === SendState::DefinitelyUnsent) {
                throw new \DomainException('An availability check was not sent, so nothing was sold. Check the NameSilo TEST daily call cap'
                    .' (domains.namesilo_test.daily_call_cap in the site config), then run again');
            }
            return $results[$name]->disposition === Disposition::Accepted;
        }, $names);
    }

    /** Makes the plan's writes. With nothing to sell, TEST transfers and the staff history stay as they are. */
    private function applySale(SalesSetup $setup, array $plan): array
    {
        $plan = $this->withoutUnanswered($plan);
        $out = ['saved' => [], 'unchanged' => [], 'other_seller' => $plan['other_seller'], 'refused' => $plan['refused']];
        if ($plan['sell'] !== [] && !RegistrarRegistry::settings($this->binding)->purchaseAccepted('transfer')) {
            $this->write('test_transfer', ['accept' => true, 'verified' => true], reason: 'Sell the full '.$this->label().' catalogue');
        }
        $registerOnly = [];
        foreach (array_chunk($plan['sell'], self::SALES_BATCH) as $batch) { $registerOnly = [...$registerOnly, ...$this->sell($setup, $batch, true, $out)]; }
        foreach (array_chunk($registerOnly, self::SALES_BATCH) as $batch) { $this->sell($setup, $batch, false, $out); }
        ksort($out['refused']);
        return $out;
    }

    /** One Set up sales review; returns the endings to retry without transfers. */
    private function sell(SalesSetup $setup, array $batch, bool $transfer, array &$out): array
    {
        $options = ['register' => true, 'transfer' => $transfer, 'longest' => TermSupport::MAX_YEARS, 'pricing' => 'keep'];
        $preview = $setup->preview($this->server, $batch, $options);
        $retry = [];
        foreach ($preview['rows'] as $tld => $row) {
            if ($row['status'] === 'unchanged') { $out['unchanged'][] = $tld; }
            elseif ($row['status'] !== 'blocked') { continue; }
            elseif ($transfer && $row['reason'] === SalesSetupDraft::TERMS_UNSUPPORTED) { $retry[] = $tld; }
            else { $out['refused'][$tld] = $row['reason']; }
        }
        if ($preview['review_key'] !== null) {
            $result = $setup->save($this->server, $batch, $options, $preview['review_key'], 'Sell the full '.$this->label().' catalogue');
            array_push($out['saved'], ...$result['rows']);
            $out['refused'] += array_diff_key($result['failures'], array_flip($retry));
        }
        return $retry;
    }

    /** One new account feed read and each sold ending's facts, then saleability. */
    public function refresh(int $generation): void
    {
        $selected = $this->selected();
        if (!$selected) { throw new \DomainException('This account sells no endings yet. Run domains:test-prepare first'); }
        (new StaffSettingsReview((int) $this->staff->id, $this->server, null, 'import', '', 'Refresh the Enom TEST catalogue'))->lockActor();
        $previous = self::scheduler()->status($this->binding)['succeeded_at'] ?? null;
        self::scheduler()->sync($this->binding, expectedGeneration: $generation);
        $this->drain(null, false, $previous);
        $this->readFacts($selected);
        $this->requireSaleable($selected);
    }

    private function readFacts(array $endings): void
    {
        $work = CallerRouting::resolve(OfferWork::class) ?? throw new \DomainException('The catalogue worker is not active. Finish Domains installation first');
        foreach ($endings as $ending) {
            if (!Tld::where('server_id', $this->server)->where('tld', $ending)->exists()) {
                throw new \DomainException('The account feed has no .'.$ending.' ending. Name an ending this '.$this->label().' account offers');
            }
            // Facts for a cold ending are read before a seller is chosen; scheduler hints cover only sold endings.
            $work->requestFacts($this->binding, $ending);
            $this->drain($ending, false, null);
        }
    }

    /** Runs this account's catalogue turns until the read is ready, refusing on failure, deferral or a busy turn. */
    private function drain(?string $ending, bool $reuse, ?int $previous): void
    {
        $scheduler = self::scheduler();
        $work = CallerRouting::resolve(OfferWork::class) ?? throw new \DomainException('The catalogue worker is not active. Finish Domains installation first');
        $clock = app(Clock::class); $started = $clock->now()->getTimestamp();
        for ($turn = 0; $turn < self::TURNS; ++$turn) {
            $status = $scheduler->status($this->binding, $ending);
            // A deferred facts read records no failure: it stays queued with a later deadline, and more turns cannot read it.
            if ($ending !== null && $turn > 0 && $status['state'] === 'queued' && ($status['due_at'] ?? 0) > $clock->now()->getTimestamp()) {
                throw new \DomainException('The facts read for .'.$ending.' did not complete, so nothing new was read. On the registrar page, check that TEST sends'
                    .' are on and that two catalogue reads fit in the sends left: turn sends on or correct the send settings, or run again after'
                    .' the limit resets. Sends already made stay counted, and facts already read are kept, so the next run reads only the rest');
            }
            if ($status['state'] === 'ready' && empty($status['remaining'])) {
                $succeeded = $status['succeeded_at'] ?? 0;
                if ($ending !== null || $reuse || ($succeeded >= $started && $succeeded !== $previous)) { return; }
                // A ready feed can keep an earlier success after a deferral; the same second cannot prove a new read.
                // Only Enom's registrar page shows a TEST send count; NameSilo's cap lives in the site config.
                $count = $this->binding->registrarKey === 'namesilo' ? 'the NameSilo TEST daily call cap (domains.namesilo_test.daily_call_cap in the site config)'
                    : 'the Enom TEST send count on the registrar page';
                throw new \DomainException('The account feed read was deferred or refused, so no new read is recorded. Check '.$count
                    .': at the daily limit, sends already made stay counted and you run again after it resets; otherwise run again');
            }
            if (in_array($status['state'], ['retrying', 'unsupported', 'running'], true) || $work->accountTurn($this->server) === 'busy') {
                throw new \DomainException('The catalogue read for '.($ending === null ? 'the account feed' : '.'.$ending)
                    .' is '.($status['state'] === 'running' || $status['state'] === 'queued' ? 'busy' : $status['state'])
                    .'. Check the account on the registrar page, then run again');
            }
        }
        throw new \DomainException('The catalogue read did not finish in '.self::TURNS.' turns. Check the account on the registrar page, then run again');
    }

    /** Each current storefront offer for these endings resolves to this seller. */
    private function requireSaleable(array $endings): void
    {
        $catalogue = self::catalogue();
        foreach ($endings as $ending) {
            $tld = Tld::where('server_id', $this->server)->where('tld', $ending)->sole();
            $requests = $catalogue->setting($tld, 'register') ? ['register:1' => ['register', 1]] : [];
            foreach ($catalogue->page(collect([$tld]))[$tld->id]['offers'] as $key => $read) {
                [$action, $term] = [$read->decision->action, $read->decision->term];
                // The feed keeps historical exact-term rows; only current storefront offers belong here.
                if ($action === 'renew' || !$catalogue->setting($tld, $action) || $action === 'register' && $term > $catalogue->setting($tld, 'max_years')
                    || !$read->decision->available || !$read->observation()?->enabled) { continue; }
                $requests[$key] = [$action, $term];
            }
            if (!$requests) { throw new \DomainException('.'.$ending.' has no current offer. Review its prices on the catalogue page'); }
            foreach ($requests as [$action, $term]) {
                if (app(Storefront::class)->offer($ending, $action, $term)['selection']->serverId !== $this->server) {
                    throw new \DomainException('.'.$ending.' is sold by another seller. Review the seller on the catalogue page');
                }
            }
        }
    }

    /** Every review prepare may save. Checked before the feed and facts reads, so a missing right costs no TEST reads; each save rechecks under its lock. */
    private const PREPARE_ACTIONS = ['import', 'test_renewal', 'test_management', 'processing', 'seller', 'acceptance'];
    /** The demo's rules for every registrar account, by the staff action that saves each one. */
    private const RULES = ['price_freshness' => ['hours' => 48], 'unpaid_hold' => ['minutes' => 60], 'renewal_billing' => ['issue_days' => 30, 'due_days' => 7],
        'early_renewal' => ['on' => true], 'late_renewal' => ['on' => false], 'reminders' => ['on' => true, 'before' => '60, 30, 7, 1', 'after' => '3']];
    private const SELL_ACTIONS = ['test_transfer', 'sales_setup', 'acceptance'];
    public const LIVE_OFFER = 'A live registrar account also offers this TLD, so its prices were left as they are.';
    public const UNANSWERED = 'NameSilo\'s TEST server did not answer an availability check for this TLD, so it is not sold. Run domains:test-catalogue again to recheck it.';
    /** Set up sales reviews at most 25 TLDs at once. */
    private const SALES_BATCH = 25;
    /** Names in one availability list, as a storefront search sends them. */
    private const PROBE_WIDTH = 12;
    /** A check that answers takes about a second; one that never answers is cut off here. */
    private const PROBE_SECONDS = 15;
    private const PROBE_LABEL = 'availability-check';
    /** Waits for a deferred check: two minutes in all, past the account's one-minute read budget and its read leases. */
    private const BUDGET_WAIT_SECONDS = 5;
    private const BUDGET_WAITS = 24;

    private function requireRights(array $actions): void
    {
        $needed = array_unique(array_merge(['admin.domains.view', 'admin.domains.manage-policy'], ...array_map(StaffSettingsReview::rights(...), $actions)));
        $missing = array_values(array_filter($needed, fn (string $right): bool => !$this->staff->hasPermission($right)));
        if ($missing) { throw new \DomainException('the staff role lacks '.implode(', ', $missing).', so nothing was read or changed. Add those permissions to the role'); }
    }

    /** "Enom TEST" or "NameSilo TEST" for refusals and the saved review reason. */
    private function label(): string { return \Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts::registrar($this->binding->registrarKey).' TEST'; }

    private function write(string $action, array $data, ?int $tld = null, ?string $reason = null): void
    {
        $review = new StaffSettingsReview((int) $this->staff->id, $this->server, $tld, $action,
            StaffSettingsReview::ticket((int) $this->staff->id, $this->server, $tld, $action, StaffSettingsReview::stamp($this->server, $tld)),
            $reason ?? 'Prepare the '.$this->label().' catalogue');
        $result = app(StaffSettingsWrites::class)->run($review, $data);
        if (!empty($result['failed'])) { throw new \DomainException('The '.$action.' review did not save. Open the catalogue page to see why'); }
    }

    /** Saves the demo's rules through the reviewed writer. A rule that already holds its value is left alone. @return list<string> the rules that changed */
    public static function siteRules(User $staff, bool $keepSaved = false): array
    {
        Auth::setUser($staff); $changed = [];
        foreach (self::RULES as $rule => $data) {
            if ($keepSaved && BusinessSetting::row(SiteRules::CHOICES[$rule]) !== null) { continue; }
            [$actor, $site] = [(int) $staff->id, StaffSettingsReview::ALL_ACCOUNTS];
            $review = new StaffSettingsReview($actor, $site, null, $rule,
                StaffSettingsReview::ticket($actor, $site, null, $rule, StaffSettingsReview::ruleStamp($rule)), 'Set the demo rules');
            try { $result = app(StaffSettingsWrites::class)->run($review, $data); }
            catch (\DomainException $refused) { if ($refused->getMessage() === SiteRules::UNCHANGED) { continue; } throw $refused; }
            if (!empty($result['failed'])) { throw new \DomainException(SiteRules::LABELS[$rule].' was saved, but some prices did not publish. Sync prices on the registrar account page'); }
            $changed[] = $rule;
        }
        return $changed;
    }

    private static function scheduler(): OfferScheduler
    { return OfferScheduler::routed() ?? throw new \DomainException('The catalogue is not active. Finish Domains installation first'); }

    private static function catalogue(): StaffCatalogue
    { return StaffCatalogue::routed() ?? throw new \DomainException('The catalogue is not active. Finish Domains installation first'); }
}
