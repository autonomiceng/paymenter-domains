<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};

use App\Models\Server;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, Disposition, Environment, RequestBudget, RequestContext, RequestOrigin, ResultReason};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDiagnostics, RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred};

// Binding policy adapted from Enom d2c55e2 Services/RuntimeGuard.php.
final class AccountBindings
{
    public const BINDING_MISMATCH = 'Registrar binding mismatch.';
    public const CONFIGURATION_UNVERIFIED = 'Registrar configuration could not be verified.';
    public const ENCRYPTION_REQUIRED = 'Encrypted registrar settings are required.';
    public const CATALOGUE_ACCOUNT_OFF = 'Unavailable catalogue account.';
    /** Refusal when the server already holds Domains state; staff text keys on this constant. */
    public const FRESH_SERVER = 'Account enrollment requires a fresh server.';
    private const CREDENTIALS = SettingsInventory::CREDENTIALS;
    private const VERIFIED = SettingsInventory::VERIFIED_CREDENTIALS;
    public const SANDBOX_MISMATCH='Sandbox review mismatch.';
    public const SERVER_OFF='Domains server is unavailable.';
    public const KEY_ENROLLED='Sandbox key already enrolled.';
    public const KEY_ELSEWHERE='This key belongs to another NameSilo account. Enter a key for this account.';
    public const KEY_UNANSWERED='NameSilo didn’t answer. Try again.';
    public const ENROLLMENT_UNREADABLE='Existing sandbox enrollment unavailable.';
    public const ENROLLMENT_FIXED='Sandbox enrollment is immutable.';
    public const ENROLLMENT_UNSAVED='Sandbox enrollment could not be saved.';

    /** The old registry name is the container key until runtime assembly binds the Dispatch name. */
    public function __construct(private readonly RegistrarRegistry $registry) {}

    /** Provider identity or explicitly composed local enrollment; authentication never holds locks. */
    public function configure(int $serverId, string $registrar, Environment $environment, #[\SensitiveParameter] array $credentials, ?StaffSettingsReview $review = null): AccountBinding
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Account verification must run outside database locks.'); }
        if ($this->registry->localEnrollment($registrar)) { return $this->configureLocal($serverId, $registrar, $environment, $credentials, $review); }
        if ($review) {
            if ($review->action !== 'configure' || $review->serverId !== $serverId) { throw new \DomainException('Configuration review mismatch.'); }
            $review->local(fn () => null, 'verification_requested'); // Consume before injected I/O.
        }
        $phase = 'verification_refused';
        try {
            $existing=Account::where('server_id',$serverId)->first();
            if($existing&&LocalAccountEnrollment::enrolled($existing)){throw new \DomainException('Local enrollment requires its original composition.');}
            if($existing&&NameSiloSandbox::enrolled($existing)){throw new \DomainException(self::ENROLLMENT_FIXED);}
            $credentials = $this->registry->credentials($registrar, $credentials);
            [$binding, $identity] = $this->registry->verify($registrar, $serverId, $environment, $credentials);
            $enroll=false;
            try {
                $saved = DB::transaction(function () use ($serverId, $binding, $identity, $credentials, $review,&$enroll): AccountBinding {
                    $review?->lockActor();
                    $review?->lockAccounts();
                    $review?->check(true);
                    $this->server($serverId, true);
                    $account = Account::where('server_id', $serverId)->lockForUpdate()->first();
                    if ($account) { if (!$binding->matches($this->binding($account))) { throw new IdentityRefused(IdentityRefused::ACCOUNT_CHANGED); } }
                    else {
                        $enroll=true;
                        $account = Account::withVerifiedBindingWrite(static fn () => Account::create(['server_id' => $serverId, 'registrar_key' => $binding->registrarKey,
                            'environment' => $binding->environment->value, 'stable_identity' => $identity,
                            'account_fingerprint' => $binding->fingerprint]));
                    }
                    // A new key for the same account leaves Orders as staff left it. A new account starts with Orders off.
                    $this->saveVerifiedCredentials($binding, $credentials);
                    $review?->record('verified_and_saved');
                    return $binding;
                });
            } catch (IdentityRefused $error) { throw new IdentityRefused($error->reason); } catch (\Throwable) {
                // The native transaction callback captures plaintext: never retain its exception trace.
                throw new \DomainException('Registrar account configuration could not be saved.');
            }
            $this->scheduleReads($saved);
            $phase = 'verification_finished';
            return $saved;
        } finally { $review?->finish($phase); }
    }

    /** The reviewed snapshot spans authentication: a concurrent edit cannot overwrite newer credentials. */
    private function configureLocal(int $serverId, string $registrar, Environment $environment,
        #[\SensitiveParameter] array $credentials, ?StaffSettingsReview $review): AccountBinding
    {
        if (!$review || $review->action !== 'configure' || $review->serverId !== $serverId) {
            throw new \DomainException('Local enrollment requires a configuration review.');
        }
        $review->local(fn () => null, 'authentication_requested');
        $phase = 'authentication_refused';
        try {
            $credentials = $this->registry->credentials($registrar, $credentials);
            $account = Account::where('server_id', $serverId)->first();
            if ($account) {
                $sandbox = $registrar === 'namesilo' && $environment === Environment::Test && NameSiloSandbox::enrolled($account);
                if ((!LocalAccountEnrollment::enrolled($account) && !$sandbox) || $account->registrar_key !== $registrar || $account->environment !== $environment->value) {
                    throw new \DomainException('Local account binding is immutable.');
                }
                $saved = $this->configuration($account, true, sandboxUpgrade: $sandbox);
                // Validate the saved key before authenticating its replacement. Retained OTE
                // facts keep the original lineage; current local facts seal the rotated key.
                $identity = $account->stable_identity;
            } else {
                $this->freshEnrollment($serverId);
                $identity = LocalAccountEnrollment::PREFIX.bin2hex(random_bytes(16));
            }
            $binding = new AccountBinding($registrar, $serverId, $environment, $identity);
            $facts = LocalAccountEnrollment::facts($binding, $identity, $credentials);
            $this->uniqueLocalKey($credentials, $serverId, $registrar, $environment);
            $this->registry->authenticate($registrar, $environment, $credentials);
            // A new Live key that holds this account's newest domain keeps the switch: the approval follows the key it replaces.
            $follows = $account && $registrar === 'namesilo' && $environment === Environment::Live && $this->newKeyHolds($binding, $credentials)
                ? $this->localEnrollmentRevision($account, $saved) : null;
            $enroll = false;
            try {
                DB::transaction(function () use ($review, $serverId, $binding, $identity, $credentials, $facts, $follows, &$enroll): void {
                    $review->lockActor();
                    $review->lockAccounts();
                    $review->check(true);
                    $this->uniqueLocalKey($credentials, $serverId, $binding->registrarKey, $binding->environment, true);
                    $account = Account::where('server_id', $serverId)->lockForUpdate()->first();
                    if ($account) { $binding->requireMatch($this->binding($account)); }
                    else {
                        $this->freshEnrollment($serverId, true);
                        $enroll = true;
                        $account = Account::withVerifiedBindingWrite(static fn () => Account::create(['server_id' => $serverId,
                            'registrar_key' => $binding->registrarKey, 'environment' => $binding->environment->value, 'stable_identity' => $identity]));
                    }
                    $this->saveSecret($serverId, LocalAccountEnrollment::KEY, json_encode($facts, JSON_THROW_ON_ERROR));
                    $this->saveVerifiedCredentials($binding, $credentials);
                    if ($follows !== null) { LiveActivation::followKey($binding, $follows, $facts['credential_revision']); }
                    $review->record('authenticated_and_saved');
                });
            } catch (\Throwable) { throw new \DomainException('Local account configuration could not be saved.'); }
            $this->scheduleReads($binding);
            $phase = 'authentication_finished';
            return $binding;
        } finally { $review->finish($phase); }
    }

    /** One read, with the key about to be saved, of the newest verified active domain this account holds. True: held.
     * False: nothing held, so the key is saved and requests read off until staff turn them on again. A domain that may
     * have left the account proves nothing about a key: it can sit in the account the key belongs to. */
    private function newKeyHolds(AccountBinding $binding, #[\SensitiveParameter] array $credentials): bool
    {
        $name = Domain::where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)->where('status', 'active')
            ->whereNotNull('last_synced_at')->orderByDesc('id')->cursor()->first(static fn (Domain $d): bool => !DepartureChecks::suspected($d))?->domain;
        if ($name === null) { return false; }
        try {
            $clock = app(Clock::class);
            $reader = \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ReadRuntime::factory($binding, $clock,
                static fn (): array => $credentials, static fn (): string => 'new-key', static fn (): bool => true)($binding);
            $result = $reader->readDomain($name, new RequestContext($binding, RequestOrigin::Interactive, $clock->now()->modify('+10 seconds'), new RequestBudget(1), $clock));
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { throw new \DomainException(self::KEY_UNANSWERED); }
        if ($result->disposition === Disposition::Accepted && $result->evidence()->domain?->owned) { return true; }
        throw new \DomainException($result->reason === ResultReason::Unverified ? self::KEY_ELSEWHERE : self::KEY_UNANSWERED);
    }

    private function scheduleReads(AccountBinding $binding): void
    {
        if (app()->bound(Runtime::class)) {
            // The verified save has committed. The regular schedule recovers a missed queue hint.
            (new RuntimeDiagnostics(app(Clock::class)))->attempt('price_sync',
                fn () => Runtime::observations()->sync($binding, RequestOrigin::Background), $binding->serverId);
        }
    }

    private function uniqueLocalKey(#[\SensitiveParameter] array $credentials, int $serverId, string $registrar, Environment $environment, bool $lock = false): void
    {
        $query = Account::where('registrar_key', $registrar)->where('environment', $environment->value)->where('server_id', '!=', $serverId)->orderBy('server_id');
        if ($lock) { $query->lockForUpdate(); }
        foreach ($query->get() as $account) {
            $servers = Server::whereKey($account->server_id);
            if ($lock) { $servers->lockForUpdate(); }
            $server = $servers->firstOrFail();
            $marked = $server->settings()->where('key', LocalAccountEnrollment::KEY)->exists();
            $sandbox = $registrar === 'namesilo' && (NameSiloSandbox::enrolled($account) || $server->settings()->where('key', NameSiloSandbox::KEY)->exists());
            $duplicate = false;
            if ($sandbox) {
                // Retained OTE facts still reserve their key when the old deployment opt-in is off.
                $retained = json_decode($this->secret((int) $account->server_id, NameSiloSandbox::KEY, $server), true, 8, JSON_THROW_ON_ERROR);
                try { NameSiloSandbox::validateLineage($account, $retained); }
                catch (\Throwable) { throw new \DomainException(self::ENROLLMENT_UNREADABLE); }
                $duplicate = hash_equals($retained['key_fingerprint'], hash('sha256', $credentials['api_key']));
            }
            if ((!$sandbox && LocalAccountEnrollment::enrolled($account)) || $marked) {
                $existing = $this->configuration($account, false, $server);
                $duplicate = $duplicate || LocalAccountEnrollment::keyFingerprint($credentials) === LocalAccountEnrollment::keyFingerprint($existing);
            }
            if ($duplicate) {
                throw new \DomainException('This key is already enrolled. Rotate it on its existing local account.');
            }
        }
    }

    /** Capture at work admission and recheck immediately before a credential-bound save/send. */
    public function credentialRevision(AccountBinding $expected, bool $fresh = false): string
    {
        try {
            $account = Account::where('server_id', $expected->serverId)->sole(Account::AUTHORITY_COLUMNS);
            $expected->requireMatch($this->binding($account));
            $credentials = $this->configuration($account, true, fresh: $fresh);
            return $this->localEnrollmentRevision($account, $credentials);
        } catch (\PDOException $error) { throw $error; } catch (\Throwable) { throw new \DomainException('Registrar credential revision unavailable.'); }
    }

    public function requireCredentialRevision(AccountBinding $expected, string $revision): void
    {
        if (!hash_equals($this->credentialRevision($expected), $revision)) { throw new \DomainException('Registrar credentials changed.'); }
    }

    /** Single-use staff review, authenticated OTE key, and a fresh local binding; no identity fallback. */
    public function enrollSandbox(int $serverId, Environment $environment, #[\SensitiveParameter] string $label,
        #[\SensitiveParameter] array $credentials, StaffSettingsReview $review): AccountBinding
    {
        if(DB::transactionLevel()!==0||$review->action!=='enroll_sandbox'||$review->serverId!==$serverId){throw new \DomainException(self::SANDBOX_MISMATCH);}
        $review->local(fn()=>null,'sandbox_enrollment_requested');
        $phase='sandbox_enrollment_refused';
        try {
            NameSiloSandbox::requireTest($environment);
            $facts=NameSiloSandbox::facts($serverId,$label,$credentials);
            $this->freshEnrollment($serverId);
            $this->uniqueSandboxKey($facts);
            NameSiloSandbox::checkKey($credentials);
            try {
                $saved=DB::transaction(function()use($serverId,$environment,$credentials,$facts,$review):AccountBinding {
                    $review->lockActor();
                    $review->lockAccounts();
                    $review->check(true);
                    NameSiloSandbox::requireTest($environment);
                    $this->freshEnrollment($serverId,true);
                    $this->uniqueSandboxKey($facts,true);
                    $identity=NameSiloSandbox::identity($facts);
                    $binding=new AccountBinding('namesilo',$serverId,$environment,$identity);
                    Account::withVerifiedBindingWrite(static fn()=>Account::create(['server_id'=>$serverId,'registrar_key'=>'namesilo',
                        'environment'=>$environment->value,'stable_identity'=>$identity,'processing_enabled'=>false]));
                    $this->saveSecret($serverId,NameSiloSandbox::KEY,json_encode($facts,JSON_THROW_ON_ERROR));
                    $this->saveVerifiedCredentials($binding, $credentials);
                    $review->record('sandbox_enrollment_saved');
                    return $binding;
                });
            }catch(\Throwable){throw new \DomainException(self::ENROLLMENT_UNSAVED);}
            $this->scheduleReads($saved);
            $phase='sandbox_enrollment_finished';
            return $saved;
        }finally{$review->finish($phase);}
    }

    private function freshEnrollment(int $serverId,bool $lock=false): void
    {
        $server=$this->server($serverId,$lock);
        // Inspect extension-owned retained state, not native application tables or framework internals.
        $prefix=DB::connection()->getTablePrefix();
        foreach(Schema::getTableListing(null,false) as $listed){
            if($prefix!==''&&!str_starts_with($listed,$prefix)){continue;}
            $table=$prefix===''?$listed:substr($listed,strlen($prefix));
            if(!str_starts_with($table,'domains_')
                ||!Schema::hasColumn($table,'server_id')){continue;}
            $q=DB::table($table)->where('server_id',$serverId);
            if($lock){$q->lockForUpdate();}
            if($q->exists()){throw new \DomainException(self::FRESH_SERVER);}
        }
        $q=$server->settings()->whereRaw("`key` LIKE ? ESCAPE '!'",['domains!_%'])->whereNotIn('key',SettingsInventory::freshServerKeys());
        if($lock){$q->lockForUpdate();}
        if($q->exists()){throw new \DomainException(self::FRESH_SERVER);}
    }

    private function uniqueSandboxKey(#[\SensitiveParameter] array $candidate,bool $lock=false): void
    {
        $q=Account::where('registrar_key','namesilo')->orderBy('server_id');
        if($lock){$q->lockForUpdate();}
        foreach($q->get() as $account){
            $enrolled=NameSiloSandbox::enrolled($account);
            try {
                $sq=Server::whereKey($account->server_id);
                if($lock){$sq->lockForUpdate();}
                $server=$sq->first();
                $marked=$server?->settings()->where('key',NameSiloSandbox::KEY)->exists()??false;
            }catch(\Throwable){throw new \DomainException(self::ENROLLMENT_UNREADABLE);}
            // The encrypted facts row is a durable enrollment marker even when the account identity
            // itself can no longer be decrypted. Never treat an unreadable enrollment as absent.
            if(!$enrolled&&!$marked){continue;}
            try {
                if(!$server){throw new \DomainException;}
                $facts=json_decode($this->secret((int)$account->server_id,NameSiloSandbox::KEY,$server,!$lock),true,8,JSON_THROW_ON_ERROR);
                $credentials=json_decode($this->secret((int)$account->server_id,self::CREDENTIALS,$server,!$lock),true,8,JSON_THROW_ON_ERROR);
                NameSiloSandbox::validate($account,$facts,$credentials);
            }catch(\Throwable){throw new \DomainException(self::ENROLLMENT_UNREADABLE);}
            if(hash_equals($facts['key_fingerprint'],$candidate['key_fingerprint'])){throw new \DomainException(self::KEY_ENROLLED);}
        }
    }

    public function setProcessing(int $serverId, bool $enabled, ?\Closure $acceptance=null): void
    {
        if($enabled&&!$acceptance){throw new \DomainException('Installed activation requires staff review.');}
        DB::transaction(function () use ($serverId, $enabled,$acceptance): void {
            $server=$this->server($serverId, true);
            $account = Account::where('server_id', $serverId)->lockForUpdate()->firstOrFail();
            if ($enabled) {
                // Turning on binds a Live account to this site. A copy from another site keeps its binding and is refused.
                if ($account->environment === Environment::Live->value) { $account->live_site ??= self::site(); }
                $acceptance?->__invoke($server,$account);
                $this->configuration($account, true,$server);
            }
            // Orders on or off changes only whether orders are taken. Published prices stay current, so what the
            // account sold before a pause is on sale again as soon as Orders resume (requireOfferAccount refuses meanwhile).
            $account->processing_enabled = $enabled;
            Account::withVerifiedBindingWrite(static fn () => $account->save());
        });
    }

    /** New sales on or off. Prices, terms and which TLDs point here stay, so turning it on brings back what still does. */
    public function setSales(int $serverId, bool $enabled): void
    {
        DB::transaction(function () use ($serverId, $enabled): void {
            $this->server($serverId, true);
            $account = Account::where('server_id', $serverId)->lockForUpdate()->firstOrFail();
            $account->sales_enabled = $enabled;
            Account::withVerifiedBindingWrite(static fn () => $account->save());
        });
    }

    public function reader(int $serverId, bool $balanceOnly = false): RegistrarDriver
    {
        $this->server($serverId);
        $account = Account::where('server_id', $serverId)->firstOrFail();
        return $this->registry->reader($this->binding($account), $this->configuration($account, true), $balanceOnly);
    }

    /** Bound reads for a paid preflight. PayCheck can pass the reader it used to discover the binding. */
    public function acquisitionPreflightReader(AccountBinding $expected, ?Action $action = null, ?RegistrarDriver $reader = null): RegistrarDriver
    {
        if (!RegistrarRegistry::settings($expected)->targetedAcquisitionReads($action)) { return $this->boundReader($expected, $reader); }
        if (DB::transactionLevel() !== 0) { throw new \DomainException('TEST registration preflight is unavailable.'); }
        $this->server($expected->serverId);
        $account = Account::where('server_id', $expected->serverId)->sole();
        $expected->requireMatch($this->binding($account));
        return $this->registry->registrationPreflightReader($expected, $this->configuration($account, true));
    }

    public function boundReader(AccountBinding $expected, ?RegistrarDriver $reader = null): RegistrarDriver
    {
        $reader ??= $this->reader($expected->serverId);
        $expected->requireMatch($reader->binding());
        return $reader;
    }

    /** Explicit read-only composition. Acceptance belongs to deployment evidence, never to a config flag. */
    public function nameSiloRuntimeReaderFactory(AccountBinding $expected, \Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock,
        #[\SensitiveParameter] ?\Closure $accepted = null): \Closure
    {
        return \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ReadRuntime::factory($expected,$clock,
            function(string $revision)use($expected):array {
                OperationClaims::outside();
                $this->server($expected->serverId);
                $account=Account::where('server_id',$expected->serverId)->sole();
                $expected->requireMatch($this->binding($account));
                $credentials=$this->configuration($account,true);
                $this->requireCredentialRevision($expected,$revision);
                return $credentials;
            },fn():string=>$this->credentialRevision($expected),$accepted);
    }

    /** Pure opt-in factory. Plaintext is loaded only inside the private protocol exchange. */
    public function enomRuntimeFactory(AccountBinding $expected, \Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock,
        WriteFeatures $features, WriteAcceptance $accepted, RenewalAcceptance $renewalAccepted,
        TransferPrecheck $precheck, bool $managementAccepted=false, bool $testManagement=false): \Closure
    {
        return \Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::make($expected,$this,$clock,$features,$accepted,
            $renewalAccepted,$precheck,function(bool $write)use($expected):array {
                OperationClaims::outside();
                $this->server($expected->serverId);
                $account=Account::where('server_id',$expected->serverId)->sole();
                $expected->requireMatch($this->binding($account));
                if ($write&&!$account->processing_enabled) { throw new RuntimeIneligible(RuntimeReason::ProcessingOff); }
                return $this->configuration($account,true);
            },$managementAccepted,$testManagement);
    }

    /** Existing holding readers accept explicit verifier enrollment as well as local enrollment.
     * Validate the saved credentials/site and fence rotations without imposing an offer-only marker. */
    public function holdingCredentialRevision(AccountBinding $expected): string
    { return $this->boundCredentialRevision($expected, holding: true); }

    /** Local offer fence, including same-identity credential rotation. Never resolves a reader. */
    public function offerCredentialRevision(AccountBinding $expected): string
    { return $this->boundCredentialRevision($expected); }

    private function boundCredentialRevision(AccountBinding $expected, bool $holding = false, bool $fresh = false): string
    {
        $locked = DB::transactionLevel() > 0;
        $server = $this->server($expected->serverId, $locked);
        $query = Account::where('server_id', $expected->serverId);
        $account = ($locked ? $query->lockForUpdate() : $query)->sole(Account::AUTHORITY_COLUMNS);
        $expected->requireMatch($this->binding($account));
        $localRevision = $expected->registrarKey === 'namesilo' && (!$holding || LocalAccountEnrollment::enrolled($account)
            || $server->settings()->where('key', LocalAccountEnrollment::KEY)->exists());
        // Outside a transaction, the server and account can change after the enrollment check.
        if ($localRevision && $holding && !$locked) { return $this->boundCredentialRevision($expected, fresh: $fresh); }
        $credentials = $this->configuration($account, true, $server, fresh: $fresh);
        if ($localRevision) {
            if (!$this->registry->localEnrollment($expected->registrarKey) && !LocalAccountEnrollment::enrolled($account)) {
                throw new ReadDeferred('Local offer enrollment unavailable.');
            }
            // #387 owns local enrollment and its opaque, persisted revision. No inferred fallback.
            if (!method_exists($this, 'credentialRevision')) { throw new \DomainException('Offer credential revision dependency unavailable.'); }
            $revision = $this->credentialRevision($expected, $fresh);
            // #387's public read may use an existing InnoDB snapshot. Under writer locks also
            // compare the current encrypted enrollment row, never the earlier snapshot alone.
            if (!hash_equals($revision, $this->localEnrollmentRevision($account, $credentials, $server))) {
                throw new \DomainException('Offer credentials changed.');
            }
            return $revision;
        }
        return $this->digest($expected, $credentials);
    }

    /** Only the private offer transport receives plaintext, freshly checked before each physical read. */
    public function offerCredentials(AccountBinding $expected, #[\SensitiveParameter] string $revision): array
    {
        if (!hash_equals($revision, $this->boundCredentialRevision($expected, fresh: true))) { throw new \DomainException('Offer credentials changed.'); }
        $account = Account::where('server_id', $expected->serverId)->sole(Account::AUTHORITY_COLUMNS);
        $expected->requireMatch($this->binding($account));
        $credentials = $this->configuration($account, true, fresh: true);
        // A rotation between the two local reads must not bind new credentials to an old feed.
        if (!hash_equals($revision, $this->boundCredentialRevision($expected, fresh: true))) { throw new \DomainException('Offer credentials changed.'); }
        return $credentials;
    }

    /** Local credential/site validation only; never resolves a provider reader or sends a request. */
    public function configurationAvailable(int $serverId): bool
    { return $this->configurationStatus($serverId) === 'matched'; }

    public function credentialInput(string $registrar, #[\SensitiveParameter] array $data): array
    {
        $keys = $this->registry->credentialKeys($registrar);
        return array_combine($keys, array_map(static fn ($key) => $data[$key] ?? '', $keys));
    }

    public function hasRegistrar(string $registrar): bool
    {return in_array($registrar,$this->registry->keys(),true);}

    /** Safe local reason codes for staff recovery; no credential or provider detail leaves this check. */
    public function configurationStatus(int $serverId): string
    {
        return AccountPageReads::get(__METHOD__, $serverId, fn () => $this->readConfigurationStatus($serverId));
    }

    private function readConfigurationStatus(int $serverId): string
    {
        try {
            $server = Server::find($serverId);
            if (!$server || $server->extension !== 'Domains') { return 'server_unavailable'; }
            if (!$server->enabled) { return 'server_disabled'; }
            $account = Account::where('server_id', $serverId)->first();
            if (!$account) { return 'not_configured'; }
            $binding = $this->binding($account);
            if ($binding->environment === Environment::Live) {
                try { $site = self::site(); } catch (\Throwable) { return 'site_invalid'; }
                if (($account->live_site ?? $site) !== $site) { return 'site_mismatch'; }
            }
            $this->configuration($account, true);
            return 'matched';
        } catch (\PDOException $e) { throw $e; } // A database error is not a configuration answer.
        // An identity that can't be read, or a registrar this site doesn't load, comes before a missing login.
        catch (\Throwable) { return isset($binding) && $this->hasRegistrar($binding->registrarKey) && !$this->credentialsSaved($serverId) ? 'credentials_missing' : 'configuration_unavailable'; }
    }

    /** Whether staff saved a login for this server, working or not. */
    public function credentialsSaved(int $serverId): bool
    { return AccountPageReads::get(__METHOD__, $serverId, fn () => Server::findOrFail($serverId)->settings()->where('key', self::CREDENTIALS)->exists()); }

    /** Local import capability; safe during locked admission and independent of credentials/I/O. */
    public function requireAdoptionSource(string $registrar): void
    { $this->registry->requireAdoptionSource($registrar); }

    /** Named import factory: current credentials and exact site guard, independent of spending. */
    public function adoptionReader(AccountBinding $expected,
        \Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock): \Paymenter\Extensions\Servers\Domains\Contracts\AdoptionSource
    {
        if (DB::transactionLevel() !== 0) { throw new \DomainException('Adoption read unavailable.'); }
        $this->server($expected->serverId);
        $account = Account::where('server_id', $expected->serverId)->sole();
        $expected->requireMatch($this->binding($account));
        $credentials = $this->configuration($account, true);
        return $this->registry->adoptionReader($expected, $credentials, $clock);
    }

    /** Guard for later engine claim/dispatch; never grants admission by itself. A page passes the server and account it just read. */
    public function requireProcessing(AccountBinding $expected, ?Server $server = null, ?Account $account = null): void
    {
        $server = $this->server($expected->serverId, loaded: $server);
        $account ??= Account::where('server_id', $expected->serverId)->firstOrFail();
        $expected->requireMatch($this->binding($account));
        $this->configuration($account, true, $server, advisory: true);
        if (!$account->processing_enabled) { throw new RuntimeIneligible(RuntimeReason::ProcessingOff); }
    }

    /** Caller holds these server/account rows in its checkout/claim transaction; never re-query a snapshot. */
    public function requireProcessingLocked(Server $server, Account $account, bool $advisory = false): void
    {
        if (DB::transactionLevel() === 0) { throw new \LogicException('Locked processing requires an outer transaction.'); }
        if (!$server->enabled || $server->extension !== 'Domains' || (int) $account->server_id !== (int) $server->id) {
            throw new \DomainException('Locked registrar server is unavailable.');
        }
        $this->binding($account);
        $this->configuration($account, true, $server, $advisory);
        if (!$account->processing_enabled) { throw new RuntimeIneligible(RuntimeReason::ProcessingOff); }
    }

    /** Base account readiness for catalogue caller ports, independent of price review.
     * Rows come from the whole batch prefix; never acquire a different account after offer locks.
     * Feature/runtime acceptance is composed separately, using local existing gates only.
     * @return list<string> the actions it may offer: with New sales off, renewals alone */
    public function requireOfferAccount(AccountBinding $expected, Server $server, Account $account): array
    {
        $this->requireOfferReadiness($expected, $server, $account);
        return match (Accounts::salesStop($account)) {
            null => Tld::ACTIONS, RuntimeReason::SalesOff => ['renew'], default => throw new RuntimeIneligible(RuntimeReason::ProcessingOff),
        };
    }

    /** Activation validates the same local prefix before it can turn processing on. */
    public function requireOfferReadiness(AccountBinding $expected, Server $server, Account $account): void
    {
        $expected->requireMatch($this->binding($account));
        if ((int) $server->id !== $expected->serverId || (int) $account->server_id !== $expected->serverId
            || !$server->enabled || $server->extension !== 'Domains') { throw new \DomainException('Offer account is unavailable.'); }
        $this->configuration($account, true, $server);
    }

    /** Local sync commit recheck against current locked credentials, independent of spending pause. */
    public function requireReadableLocked(Server $server, Account $account): void
    {
        if (DB::transactionLevel() === 0 || !$server->enabled || $server->extension !== 'Domains'
            || (int) $account->server_id !== (int) $server->id) { throw new \DomainException(self::CATALOGUE_ACCOUNT_OFF); }
        $this->binding($account);
        $this->configuration($account, true, $server);
    }

    private function server(int $id, bool $lock = false, ?Server $loaded = null): Server
    {
        $server = $loaded ?? Server::whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        if ($server->extension !== 'Domains' || !$server->enabled) { throw new \DomainException(self::SERVER_OFF); }
        return $server;
    }

    /** Local immutable identity validation; independent of catalogue policy and provider I/O. */
    public static function binding(Account $account): AccountBinding
    {
        $binding = new AccountBinding($account->registrar_key, (int) $account->server_id,
            Environment::from($account->environment), $account->stable_identity);
        // An account without a stored fingerprint is a mismatch, not a type error.
        if (!hash_equals($binding->fingerprint, (string) $account->account_fingerprint)) { throw new \DomainException(self::BINDING_MISMATCH); }
        return $binding;
    }

    /** The saved login of an account, checked against its verified digest and enrollment. A page checks each account
     * once (AccountPageReads), so a transaction, a sandbox upgrade and the offer transport ($fresh) read it current. */
    private function configuration(Account $account, bool $requireSite = false, ?Server $lockedServer = null, bool $advisory = false, bool $sandboxUpgrade = false, bool $fresh = false): array
    {
        $read = fn (): array => $this->readConfiguration($account, $requireSite, $lockedServer, $advisory, $sandboxUpgrade);
        if ($fresh || $sandboxUpgrade) { return $read(); }
        $key = hash('sha256', json_encode([$account->server_id, $account->registrar_key, $account->environment, $account->stable_identity,
            $account->account_fingerprint, $account->live_site, $requireSite], JSON_THROW_ON_ERROR));
        return AccountPageReads::get(__METHOD__, $key, $read);
    }

    private function readConfiguration(Account $account, bool $requireSite, ?Server $lockedServer, bool $advisory, bool $sandboxUpgrade): array
    {
        try {
            $binding = $this->binding($account);
            // An account no site has bound yet may read; only turning on binds it.
            if ($requireSite && $binding->environment === Environment::Live && ($account->live_site ?? self::site()) !== self::site()) {
                throw new \DomainException('Live mode is not bound to this site.');
            }
            $serverId = (int) $account->server_id;
            $server = $lockedServer ?? $this->server($serverId);
            // Loading a server here does not authorize locking its settings.
            $advisory = $advisory || $lockedServer === null;
            $credentials = json_decode($this->secret($serverId, self::CREDENTIALS, $server, $advisory), true, 8, JSON_THROW_ON_ERROR);
            $credentials = $this->registry->credentials($binding->registrarKey, $credentials);
            if (!hash_equals($this->secret($serverId, self::VERIFIED, $server, $advisory), $this->digest($binding, $credentials))) {
                throw new \DomainException('Registrar credentials changed without verified rotation.');
            }
            $localMarker = $server->settings()->where('key', LocalAccountEnrollment::KEY)->exists();
            if (LocalAccountEnrollment::enrolled($account) || $localMarker) {
                if (!$this->registry->localEnrollment($binding->registrarKey)) {
                    throw new \DomainException('Local enrollment requires its original composition.');
                }
                $this->localEnrollmentRevision($account, $credentials, $server, $advisory);
            }
            if(NameSiloSandbox::enrolled($account)){
                $facts=json_decode($this->secret($serverId,NameSiloSandbox::KEY,$server,$advisory),true,8,JSON_THROW_ON_ERROR);
                if ($localMarker) { NameSiloSandbox::validateLineage($account,$facts); }
                elseif ($sandboxUpgrade) { NameSiloSandbox::validateRetained($account,$facts,$credentials); }
                else { NameSiloSandbox::validate($account,$facts,$credentials); }
            }elseif($account->registrar_key==='namesilo'&&$server->settings()->where('key',NameSiloSandbox::KEY)->exists()){
                throw new \DomainException('Sandbox enrollment cannot be rebound.');
            }
            return $credentials;
        } catch (\PDOException $e) {
            throw $e; // Database errors reach the caller so its transaction rolls back; only business failures are refusals.
        } catch (\Throwable) {
            throw new \DomainException(self::CONFIGURATION_UNVERIFIED);
        }
    }

    private function localEnrollmentRevision(Account $account, #[\SensitiveParameter] array $credentials, ?Server $lockedServer = null, bool $advisory = false): string
    {
        $facts = json_decode($this->secret((int) $account->server_id, LocalAccountEnrollment::KEY, $lockedServer, $advisory), true, 8, JSON_THROW_ON_ERROR);
        LocalAccountEnrollment::validate($account, $facts, $credentials);
        return $facts['credential_revision'];
    }

    private function saveVerifiedCredentials(AccountBinding $binding, #[\SensitiveParameter] array $credentials): void
    {
        $this->saveSecret($binding->serverId, self::CREDENTIALS, json_encode($credentials, JSON_THROW_ON_ERROR));
        $this->saveSecret($binding->serverId, self::VERIFIED, $this->digest($binding, $credentials));
        AccountReadBudget::saveLoginRefused($binding, null);
    }

    /**
     * Pauses the account when a reply refused the login ($refusal, from the registrar's parser). Only the saved key counts:
     * a late reply to a replaced one just waits its turn. A read stops here. A write goes on with its own reply, which its request
     * needs even when the pause can't be saved: the next read sets it.
     */
    public function loginRefused(AccountBinding $binding, #[\SensitiveParameter] array $credentials, ?string $refusal, bool $read = true): void
    {
        if ($refusal === null) { return; }
        try {
            DB::transaction(function () use ($binding, $credentials, $refusal): void {
                $binding->requireMatch(self::binding(Account::where('server_id', $binding->serverId)->lockForUpdate()->firstOrFail()));
                if (hash_equals($this->secret($binding->serverId, self::VERIFIED), $this->digest($binding, $credentials))) { AccountReadBudget::saveLoginRefused($binding, $refusal); }
            });
        } catch (\Throwable $error) { if ($read) { throw $error; } }
        if ($read) { throw new LoginRefused; }
    }

    private function saveSecret(int $serverId, string $key, #[\SensitiveParameter] string $value): void
    {
        $server = $this->server($serverId);
        $setting = $server->settings()->firstOrNew(['key' => $key]);
        // Native Setting encrypts during save and needs the flag before value assignment.
        $setting->encrypted = true;
        $setting->type = 'string';
        $setting->value = $value;
        $setting->save();
    }

    private function secret(int $serverId, string $key, ?Server $lockedServer = null, bool $advisory = false): string
    {
        $query = ($lockedServer ?? $this->server($serverId))->settings()->where('key', $key);
        // Shared validation also serves GETs; settings locks join only a caller transaction.
        if ($lockedServer && !$advisory && DB::transactionLevel() > 0) { $query->lockForUpdate(); }
        $setting = $query->first();
        $value = $setting?->encrypted ? $setting->value : null;
        if (!is_string($value) || $value === '') {
            throw new \DomainException(self::ENCRYPTION_REQUIRED);
        }
        return $value;
    }

    private function digest(AccountBinding $binding, #[\SensitiveParameter] array $credentials): string
    {
        return hash_hmac('sha256', $binding->fingerprint.json_encode($credentials, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** This site's address, the one a Live account is tied to. Live needs it canonical and HTTPS. */
    public static function site(): string
    {
        $site = rtrim((string) config('app.url'), '/'); $parts = parse_url($site);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || strlen($site) > 255) {
            throw new \DomainException('A canonical HTTPS application URL is required for live mode.');
        }
        return $site;
    }
}
