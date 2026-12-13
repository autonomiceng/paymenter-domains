<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, OfferScheduler};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Offers, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, PriceCatalogue, Storefront};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;

/**
 * Saved TEST readiness, read without provider requests: the account identity and credential revision digest, the
 * catalogue generation, the feed and each sold ending's facts state, the earliest price expiry of each sold ending,
 * and one check per setup step with its fix. Exits 1 on any problem.
 */
final class TestReadiness extends TestCommand
{
    protected $signature = 'domains:test-readiness {server : Domains server id} {--staff= : Email of a staff user who can view the catalogue}
        {--json : Print the facts and checks as JSON}';
    protected $description = 'Check saved TEST setup on a demo or local site without registrar requests';

    protected function work(Server $server): int
    {
        $account = TestPrepare::nameSiloAccount($server) ?? $this->enomAccount($server);
        $binding = AccountBindings::binding($account);
        $facts = ['server_id' => (int) $server->id, 'registrar' => $binding->registrarKey, 'environment' => $binding->environment->value,
            'account_fingerprint' => $binding->fingerprint];
        $checks = [];
        $check = static function (string $name, bool $ok, string $fix) use (&$checks): void {
            $checks[] = ['check' => $name, 'status' => $ok ? 'ok' : 'problem', 'fix' => $ok ? '' : $fix];
        };
        $this->step = 'reading saved TEST setup';
        $setup = new TestSetup($account, $this->staff());
        $scheduler = OfferScheduler::routed() ?? throw new TestRefused('the catalogue is not active', 'finish Domains installation first');
        $generation = CatalogueActivation::generation();
        CatalogueActivation::active($generation);
        $feed = $scheduler->status($binding);
        $facts += ['catalogue_generation' => $generation, 'credential_revision' => app(AccountBindings::class)->offerCredentialRevision($binding),
            'feed' => ['state' => $feed['state'], 'succeeded_at' => $feed['succeeded_at'] ?? null], 'refresh_units' => $binding->registrarKey === 'namesilo' ? 1 : $setup->refreshUnits()];
        $billing = RenewalBillingSettings::read((int) $server->id);
        $blocker = StaffSettingsWrites::processingBlocker($account);
        $check('processing', (bool) $account->processing_enabled, 'run domains:test-prepare');
        $check('runtime', $blocker === null, (string) $blocker);
        $settings = RegistrarRegistry::settings($binding);
        $nameSilo = $binding->registrarKey === 'namesilo';
        $check('registration', Offers::salesFeature($binding, 'register', true),
            'turn on TEST registration and the '.($nameSilo ? 'NameSilo' : 'Enom').' catalogue in the site config');
        $check('renewal_review', $settings->purchaseAccepted('renewal'), 'run domains:test-prepare');
        $check('management_review', $settings->managementAccepted(), 'run domains:test-prepare');
        $check('dns_tools', Accounts::dnsToolsOn((int) $server->id), 'run domains:test-prepare');
        $check('owner_renewals', $billing['manual'] && !$billing['scheduled'], 'run domains:test-prepare');
        $refresh = $nameSilo ? 'sync NameSilo prices in the staff panel' : 'run domains:test-refresh';
        $check('feed', $feed['state'] === 'ready', $refresh);
        $now = app(Clock::class)->now();
        $endings = [];
        foreach ($setup->selected() as $ending) {
            $until = null;
            try {
                $seller = app(Storefront::class)->offer($ending, 'register', 1)['selection']->serverId === (int) $server->id;
                $until = min(array_map(static fn (string $action) => app(PriceCatalogue::class)
                    ->current((int) $server->id, $binding->fingerprint, $ending, $action, 1, 'USD', $now)->freshUntil, ['register', 'renew']));
            } catch (\DomainException) { $seller = false; }
            $endings[] = ['ending' => $ending, 'facts' => $scheduler->status($binding, $ending)['state'],
                'price_fresh_until' => $until?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
            $check('offer:'.$ending, $seller && $until !== null && $until > $now, $refresh);
        }
        $check('sold_endings', $endings !== [], 'run domains:test-prepare with the endings to sell');
        return $this->finish($facts + ['endings' => $endings, 'checks' => $checks]);
    }

    private function finish(array $out): int
    {
        $problems = array_filter($out['checks'], static fn ($c) => $c['status'] !== 'ok');
        if ($this->option('json')) { $this->line(json_encode($out, JSON_THROW_ON_ERROR)); }
        else {
            foreach ($problems as $c) { $this->line($c['check'].': problem. Fix: '.$c['fix'].'.'); }
            $this->line('TEST readiness: '.count($out['checks']).' checks, '.count($problems).' problems.');
        }
        return $problems ? self::FAILURE : self::SUCCESS;
    }
}
