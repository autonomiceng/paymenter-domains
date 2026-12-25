<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferReader;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Accounts};

/** Explicit composition. CallerRouting builds it; it is never resolved from the container by class name.
 * authorize owns staff permission/holding ownership/command scope. featureReady must use existing
 * LOCAL runtime/feature acceptance only, never price summaries, provider factories or I/O.
 * No default grant: both trusted deployment callbacks are required, rechecked on each invocation. */
final class CallerPorts
{
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }
    private readonly Writer $writer;
    private readonly OfferReader $reader;

    public function __construct(private readonly Projection $projection, private readonly Clock $clock, private readonly AccountBindings $bindings,
        private readonly \Closure $authorize, private readonly \Closure $featureReady, ?int $actorId = null, private readonly ?\Closure $current = null, public readonly bool $issuedInvoice = false)
    {
        $ready = static function (AccountBinding $binding, Server $server, Account $account, ?Query $query = null) use ($bindings, $featureReady): bool {
            try {
                // Publishing prices names no action. It goes on while New sales are off, as renewals do.
                return in_array($query?->action ?? 'renew', $bindings->requireOfferAccount($binding, $server, $account), true)
                    && $featureReady($binding, $query?->action) === true;
            } catch (\DomainException) { return false; }
        };
        $this->writer = new Writer($projection, $clock, $authorize, $ready, $actorId, $current);
        $paymentReady = static function (AccountBinding $binding, Server $server, Account $account, ?Query $query = null) use ($bindings, $featureReady): bool {
            try { $bindings->requireOfferReadiness($binding, $server, $account); return $featureReady($binding, $query?->action) === true; }
            catch (\DomainException) { return false; }
        };
        $this->reader = new OfferReader($clock, $authorize, $issuedInvoice ? $paymentReady : $ready, $current, $issuedInvoice);
    }

    /** Issued invoices may collect payment while sending is paused, at the account they were ordered at. All other account and sale checks still apply. */
    public function forIssuedInvoice(): self
    { return new self($this->projection,$this->clock,$this->bindings,$this->authorize,$this->featureReady,current:$this->current,issuedInvoice:true); }

    public function writer(): Writer { return $this->writer; }

    public function apply(Command $command, Revision $expectedRevision): Revision
    { return $this->writer->apply($command, $expectedRevision); }

    /** Decision projection for catalogue fixtures. Runtime readers use the bound rows below. */
    public function readOffers(Query $query, Context $context): array
    {
        return array_map(static fn ($row) => $row->decision, $this->loadBatch([$query], $context)[0]);
    }

    /** Server-only adapter evidence, not an input DTO or receipt constructor. */
    public function loadBatch(array $queries, Context $context, bool $lock = false): array
    { return $this->reader->loadBatch($queries, $context, $lock); }

    public function displayBatch(array $queries, Context $context = Context::Public, ?\Closure $project = null): array
    {
        // Base credential/processing proof is shared only inside this one unlocked display load.
        // Feature acceptance remains action-specific; strict receipt/locked readers never use this cache.
        $checked = [];
        $ready = function (AccountBinding $b, Server $server, Account $account, Query $q) use (&$checked): bool {
            if (!array_key_exists($b->serverId, $checked)) {
                try {
                    if ($this->issuedInvoice) { $this->bindings->requireOfferReadiness($b, $server, $account); $offers = Tld::ACTIONS; }
                    else { $offers = $this->bindings->requireOfferAccount($b, $server, $account); }
                    // Refuse it once here, or each action's feature check reads the account again to refuse it.
                    if (Accounts::unenrolled($b, $account)) { $this->bindings->credentialRevision($b); }
                    $checked[$b->serverId] = $offers;
                } catch (\DomainException) { $checked[$b->serverId] = []; }
            }
            return in_array($q->action, $checked[$b->serverId], true) && ($this->featureReady)($b, $q->action) === true;
        };
        return (new OfferReader($this->clock, $this->authorize, $ready, $this->current))->displayBatch($queries, $context, $project);
    }
}
