<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferState;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ManagementProtocol};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Capabilities, Capability, RequestContext, RequestOrigin, Support,
};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementPayload, ManagementRequest, ManagementResult, ManagementStopped};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{AuthCodeRecipient, ContactDetails};
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, ReadFailed};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Environment, Outcome, RegistrarRequest, RegistrarResult, ResponseParser};
/** The runtime's NameSilo management: nameservers, contacts, flags, glue, DNS records and DS records. DNS records and DS
 * records change through planned sequences of one-record writes. */
class Management extends ManagementProtocol
{
    /** NameSilo's "already set, no update made" reply per command (recorded 2026-12-22). */
    private const ALREADY=['removeAutoRenewal'=>'reply_code:251','domainLock'=>'reply_code:252'];
    /** Codes that say a record command was not done: the documented refusals, and the two NameSilo gives a refused record (measured 2026-12-23). */
    private const NOT_DONE=[...ResponseParser::REFUSALS,200,210,280];
    private readonly \SensitiveParameterValue $wire;
    public function __construct(AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange)
    {
        if ($binding->registrarKey !== 'namesilo') { throw new \InvalidArgumentException('Wrong management registrar.'); }
        parent::__construct($binding, $exchange); $this->wire = new \SensitiveParameterValue($exchange);
    }
    /** Refresh and readback use the record reader, so they report and return the same complete DNS, DS and settings. */
    private function records(): ObservationReader { return new ObservationReader($this->binding, $this->wire->getValue(), records: true); }
    public function observationCapabilities(): array { return $this->records()->observationCapabilities(); }
    public function discover(ManagementRequest $r, RequestContext $c, array $knownGlue = []): array { return $this->records()->discover($r, $c, $knownGlue); }
    public function capabilities(): Capabilities
    {
        return new Capabilities($this->binding, array_fill_keys(['nameservers','contacts','lock','privacy','auto_renew_off','auth_code_email','glue','dns','ds'], new Capability(Support::Supported))
            + ['forwarding'=>new Capability(Profile::facts()->forwarding?Support::Supported:Support::Unsupported), 'auth_code_display' => new Capability(Support::Unsupported)], Profile::PRIVACY);
    }
    private static function dsAction(string $action): bool { return in_array($action, ['ds_add','ds_delete'], true); }
    public function sequences(string $action): bool { return $action === 'dns' || self::dsAction($action); }
    public function validate(string $action, #[\SensitiveParameter] array $payload, string $name): array
    {
        if ($action === 'dns') { return self::validateDns($payload); }
        if (self::dsAction($action)) { return $this->validateDs($action, $payload); }
        $this->writeCommand($action); // Unsupported actions refuse before any reads or invoices.
        if (in_array($action, ['contacts','contact_profile'], true)) {
            if (!is_array($payload['contact'] ?? null) || array_diff(array_keys($payload), ['role','contact']) || array_intersect(array_keys($payload['contact']), ['job_title','phone_ext','fax'])) {
                throw new \DomainException('Unsupported contact fields.');
            }
        }
        return ManagementPayload::normalize($action === 'contact_profile' ? 'contacts' : $action, $payload, $name, 'namesilo');
    }
    public function freeze(string $key, string $name, string $action, #[\SensitiveParameter] array $payload, int $domainId): array
    {
        if (in_array($action, ['contacts','contact_profile'], true)) { $this->contactsAllowed($name, $domainId); }
        if ($action !== 'contacts') { return $payload; }
        $profile = ManagementProfiles::select($this->binding, $name, $payload, $key, $domainId);
        return ManagementProfiles::withProfileKey($payload, $profile);
    }
    public function contactCorrectionActions(): array { return ['contact_profile', 'contacts']; }
    public function prerequisite(string $action, #[\SensitiveParameter] array $payload): ?array
    {
        return $action === 'contacts' ? ['key'=>ManagementProfiles::profileKey($payload), 'action'=>'contact_profile',
            'input'=>ManagementProfiles::withoutProfileKey($payload)] : null;
    }
    private function contactsAllowed(string $name, ?int $domainId): void
    {
        $d = Domain::whereKey($domainId)->where('account_fingerprint', $this->binding->fingerprint)->where('domain', $name)->sole();
        $tld = Tld::where('server_id', $this->binding->serverId)->where('tld', $d->tld)->sole();
        $facts = OfferState::facts($tld->catalogue_facts);
        if ($tld->registrar_key !== $this->binding->registrarKey
            || $tld->account_fingerprint !== $this->binding->fingerprint || !$facts
            || !$facts->fresh(app(Clock::class)->now())
            || !RegistryInputs::supported('namesilo', $d->tld, $facts->registryFields, 'contacts')) {
            throw new \DomainException('Registry contact schema unsupported.');
        }
    }
    protected function checkSeal(ManagementRequest $request): void
    {
        if (in_array($request->action, ['contacts','contact_profile'], true)) { $this->contactsAllowed($request->name, $request->domainId); }
    }
    protected function origin(RequestContext $context, string $command): string
    { return ($this->binding->environment === \Paymenter\Extensions\Servers\Domains\Data\Environment::Live ? Environment::Live : Environment::Sandbox)
        ->url($command, $context->origin !== RequestOrigin::Interactive); }
    protected function readCommands(): array { return ['getDomainInfo','contactList','listRegisteredNameServers','dnsListRecords','dnsSecListRecords']; }
    protected function validateRead(string $command, #[\SensitiveParameter] array $p): void
    {
        if (in_array($command,['getDomainInfo','listRegisteredNameServers','dnsListRecords','dnsSecListRecords'],true) &&array_keys($p) === ['domain'] && is_string($p['domain']) && CanonicalName::normalize($p['domain']) === $p['domain']) { return; }
        if ($command === 'contactList' && ($p === [] || array_keys($p) === ['contact_id'] && self::id($p['contact_id']))) { return; }
        throw new \DomainException('Invalid named management read.');
    }
    protected function writeCommand(string $action): string
    {
        return match ($action) {
            'forwarding'=>'domainForward', 'nameservers' => 'changeNameServers', 'contacts' => 'contactDomainAssociate', 'contact_profile' => 'contactAdd',
            'lock' => 'domainLock', 'privacy_enable' => 'addPrivacy', 'privacy_disable' => 'removePrivacy',
            'glue_add'=>'addRegisteredNameServer', 'glue_update'=>'modifyRegisteredNameServer', 'glue_delete'=>'deleteRegisteredNameServer',
            'auto_renew_off' => 'removeAutoRenewal', 'auth_code_email' => 'retrieveAuthCode',
            default => throw new \DomainException('Unsupported NameSilo management action.'),
        };
    }
    protected function requestCommand(ManagementRequest $r): string
    {
        return match (true) {
            $r->action==='forwarding' && !$r->payload()['target']=>'changeNameServers',
            $r->action === 'dns' => DnsSequence::mapping($r->name, $r->payload()['delta'])->command,
            self::dsAction($r->action) => self::dsMapping($r)->command,
            default => $r->action === 'lock' && ($r->payload()['locked'] ?? null) === false ? 'domainUnlock' : $this->writeCommand($r->action),
        };
    }
    private static function id(#[\SensitiveParameter] mixed $id): bool
    { return is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1; }
    protected static function reply(#[\SensitiveParameter] string $body, string $command): array
    {
        // The envelope is classified once, before any rows: NameSilo's error code, else a reply we could not read (ReadFailed).
        try { $v = json_decode($body, true, 24, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
        catch (\Throwable) { throw new ReadFailed('response_unavailable'); }
        $p = $v['reply'] ?? null; $code = is_array($p) ? ($p['code'] ?? null) : null;
        if ((is_int($code) || is_string($code)) && !in_array($code, [300,'300'], true)) { throw new ReadFailed('reply_code:'.$code, in_array((int) $code, ResponseParser::ACCOUNT_REFUSALS, true)); }
        if (($v['request']['operation'] ?? null) !== $command || !in_array($code, [300,'300'], true) || !is_string($p['detail'] ?? null)) { throw new ReadFailed('response_unavailable'); }
        // A baseline management response cannot carry purchase/charge evidence.
        foreach (['order_amount','order_number','order_id'] as $key) { if (array_key_exists($key, $p)) { throw new \DomainException('Contradictory management reply.'); } }
        return $p;
    }
    protected function owned(ManagementRequest $r, RequestContext $c, ?RegistrarResult $info=null): array
    {
        if ($r->providerId !== null || CanonicalName::normalize($r->name) !== $r->name) { throw new \DomainException('Domain identity unavailable.'); }
        $request = RegistrarRequest::domainInfo($r->name);
        $info ??= (new ResponseParser)->parse($this->read($r, $c, 'getDomainInfo', $request->parameters()), $request, '');
        // A reply nobody could read says nothing about the domain, and the next one may be fine.
        if ($info->outcome === Outcome::Unknown) { throw new \RuntimeException(self::RESPONSE_UNAVAILABLE); }
        $status=$info->value('status');
        $verification=Profile::verification($info);
        if ($info->outcome !== Outcome::Success || ($status!=='Active' && (!$verification['suspension'] || !in_array($r->action,Profile::WHILE_SUSPENDED,true)))) {
            throw new \DomainException('Owned active domain required.');
        }
        $address=$info->value('forward_url');
        $forwarding=match($info->value('traffic_type')) {
            'Forwarded'=>is_string($address) && preg_match('~^https?://~i',$address) && filter_var($address,FILTER_VALIDATE_URL)?$address:true,
            'Custom DNS','Parked'=>false, default=>null,
        };
        if ($r->approvedNameservers !== null) {
            $hosts = $info->value('nameservers');
            if (!is_array($hosts)) { throw new \DomainException(self::DNS_CHANGED); }
            $r->requireDelegation(ManagementPayload::nameservers(array_map(fn($row) => $row['nameserver'] ?? null, $hosts)));
            if ($r->action === 'dns' && $forwarding) { throw new ManagementStopped('records_changed'); }
        }
        if ($r->action==='dns' && $forwarding) { throw new \DomainException(self::DNS_CHANGED); }
        return ['verification'=>$verification, 'locked' => self::flag($info->value('locked')), 'privacy' => self::flag($info->value('private')),
            'forwarding'=>$forwarding, 'method'=>$info->value('forward_type'),
            'auto_renew' => self::flag($info->value('auto_renew')), 'nameservers' => $info->value('nameservers'), 'contact_ids' => $info->value('contact_ids')];
    }
    private static function flag(mixed $v): ?bool { return match ($v) { 'Yes' => true, 'No' => false, default => null }; }
    protected static function contactRow(array $reply, string $id): array
    {
        $rows=$reply['contact']??null;
        if (is_array($rows)&&!array_is_list($rows)) { $rows=[$rows]; }
        if (!is_array($rows)||count($rows)!==1||!is_array($rows[0])||(string)($rows[0]['contact_id']??'')!==$id) { throw new \DomainException('Contact identity unavailable.'); }
        return $rows[0];
    }
    private function profile(ManagementRequest $r, RequestContext $c, #[\SensitiveParameter] string $id): void
    {
        $reply = self::reply($this->read($r, $c, 'contactList', ['contact_id' => $id]), 'contactList');
        RegistrationProfiles::requireReadback($reply, RegistrationProfiles::parameters($r->payload()['contact']), $id);
    }
    private function glue(ManagementRequest $r, RequestContext $c): array
    {
        $body=$this->read($r,$c,'listRegisteredNameServers',['domain'=>$r->name]);
        return Glue::records(self::reply(Glue::preserveAddresses($body),'listRegisteredNameServers'),$r->name);
    }
    protected function preparationKeys(string $action, array $frozen, array $prepared): array
    { return $action==='forwarding'?['nameservers','inventory']:[]; }
    private function forwardState(ManagementRequest $r,RequestContext $c,array $facts): array
    {
        $nameservers=ManagementPayload::nameservers(array_column($facts['nameservers'],'nameserver')); sort($nameservers);
        $inventory=DnsSequence::records($this->dnsInventory($r,$c));
        return compact('nameservers','inventory');
    }
    public function prepare(ManagementRequest $r, RequestContext $c): array
    {
        if ($r->action === 'dns') { return $this->prepareDns($r, $c); }
        if (self::dsAction($r->action)) { return $this->prepareDs($r, $c); }
        $this->writeCommand($r->action);
        if (in_array($r->action, ['contacts','contact_profile'], true)) { $this->contactsAllowed($r->name, $r->domainId); }
        $facts=$this->owned($r, $c);
        if ($r->action === 'auth_code_email') {
            $id = $facts['contact_ids']['administrative'] ?? null;
            if (is_int($id)) { $id = (string) $id; }
            if (!self::id($id)) { throw new ReadFailed; }
            $reply = self::reply($this->read($r, $c, 'contactList', ['contact_id' => $id]), 'contactList');
            $row = self::contactRow($reply, $id);
            AuthCodeRecipient::requireMatch($row['email'] ?? null, $r->payload()['recipient_digest'] ?? null);
        }
        if ($switch = $r->approvedSwitch) {
            if ($facts['forwarding'] !== $switch['forwarding']) { throw new ManagementStopped('records_changed'); }
            $body = $this->dsBody($r, $c);
            $ds = Ds::inventory($body);
            if (Ds::keyRecords($body) || $ds['records']) { throw new ManagementStopped('nameservers_ds'); }
            if ($ds['state'] !== 'complete') { throw new ManagementStopped('records_unavailable'); }
            if ($switch['glue'] && array_diff_assoc($switch['glue'], $this->glue($r, $c))) {
                throw new ManagementStopped('nameservers_glue');
            }
            if ($zone = $switch['zone']) {
                $inventory = $this->dnsInventory($r, $c);
                if ($inventory['state'] !== 'complete') { throw new ManagementStopped('records_unavailable'); }
                if (DnsSequence::digest($inventory, byId:true) !== $zone['dns']) { throw new ManagementStopped('records_changed'); }
            }
        }
        if ($r->action==='forwarding') {
            $p=$r->payload()+$this->forwardState($r,$c,$facts);
            if ($facts['forwarding']!==$p['before'] || !Profile::facts()->hostsDns($p['nameservers'])
                || !$p['before'] && !Profile::facts()->spare($p['inventory'])) { throw new \DomainException(self::DNS_CHANGED); }
            return $p;
        }
        if ($r->action === 'contacts') {
            $this->profile($r, $c, ManagementProfiles::resolve($r, $c->now()));
        }
        $p=$r->payload();
        if (str_starts_with($r->action,'glue_')) {
            $records=$this->glue($r,$c); $old=$records[$p['host']]??null;
            $this->preparedRecords=['glue'=>['host'=>$p['host'],'ip'=>$old]];
            if ($old!==($p['ip']??null) && ($conflict=GlueRecords::conflict($r->action,$old))!==null) { throw new ManagementStopped($conflict); }
        }
        return $p;
    }
    protected function apply(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        if ($r->action === 'dns') { return $this->applyDns($r, $c); }
        if (self::dsAction($r->action)) {
            // The inherited one-use engine grant remains the only path to a physical mutation.
            $mapping = self::dsMapping($r);
            $refused = Ds::refused($this->write($r, $c, $mapping->command, $mapping->parameters()), $mapping->command, self::NOT_DONE);
            return $this->observeDs($refused ? $this->kept($r, $c, ['refused'=>true]) : $r, $c);
        }
        $p = $r->payload(); $args = ['domain' => $r->name];
        if ($r->action==='forwarding' && $p['target']) {
            [$protocol,$address]=explode('://',$p['target'],2);
            $args+=['protocol'=>strtolower($protocol),'address'=>$address,'method'=>'301'];
        } elseif (in_array($r->action,['nameservers','forwarding'],true)) { foreach ($p['nameservers'] as $i => $ns) { $args['ns'.($i + 1)] = $ns; } }
        elseif ($r->action === 'contact_profile') { $args = RegistrationProfiles::parameters($p['contact']); }
        elseif ($r->action === 'contacts') {
            $id = ManagementProfiles::resolve($r, $c->now());
            $roles = ['registrant'=>'registrant','admin'=>'administrative','tech'=>'technical','auxbilling'=>'billing'];
            foreach ($p['role'] === 'all' ? ContactDetails::ROLES : [$p['role']] as $role) { $args[$roles[$role]] = $id; }
        }
        if (str_starts_with($r->action,'glue_')) {
            $host=substr($p['host'],0,-strlen('.'.$r->name));
            if ($r->action!=='glue_add') { $args['current_host']=$host; }
            if ($r->action!=='glue_delete') { $args['new_host']=$host; foreach (Glue::addresses($p['ip']) as $i=>$ip) { $args['ip'.($i+1)]=$ip; } }
        }
        $cmd = $this->requestCommand($r);
        $body = $this->write($r, $c, $cmd, $args);
        if ($r->action==='forwarding') {
            if (Dns::refused($body,$cmd,[...ResponseParser::REFUSALS,200,210,254])) { $this->acknowledge($r,$c,['refused'=>true]); }
            return $this->observe($r,$c);
        }
        try { $ack = self::reply($body, $cmd); } catch (\Throwable $e) {
            if (in_array($cmd,['addPrivacy','removePrivacy'],true)
                && Dns::refused($body,$cmd,[...ResponseParser::REFUSALS,200,210,$cmd==='addPrivacy'?255:256])) {
                $this->acknowledge($r,$c,['refused'=>true]);
                return $this->observe($r,$c);
            }
            // The setting was already as asked and nothing was changed, so the read after it settles this like any other reply.
            if ($e instanceof ReadFailed && $e->cause === (self::ALREADY[$cmd] ?? false)) { return $this->observe($r, $c); }
            if (!Glue::settled($body)) { return new ManagementResult; }
            $read=$this->observe($r,$c);
            return $read->confirmed ? $read : new ManagementResult(false,false,$read->facts(),true,GlueRecords::conflict($r->action,$read->facts()['ip']));
        }
        // Unestablished/non-300 outcomes stay unknown; independent readback may later confirm state.
        if ($r->action === 'auth_code_email') { $this->acknowledge($r, $c, ['email_accepted' => true]); }
        if ($r->action === 'contact_profile') {
            $id = $ack['contact_id'] ?? null; if (is_int($id)) { $id = (string) $id; }
            if (!self::id($id)) { return new ManagementResult; }
            $this->acknowledge($r, $c, ['profile_id' => $id]);
            $r = new ManagementRequest($r->binding, $r->key, $r->name, $r->action, $p, $r->providerId, profileId: $id, domainId: $r->domainId);
        }
        return $this->observe($r, $c);
    }
    public function observe(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        if ($r->action === 'dns') { return $this->observeDns($r, $c); }
        if (self::dsAction($r->action)) { return $this->observeDs($r, $c); }
        $facts = $this->owned($r, $c); $p = $r->payload(); $ok = false;
        if (str_starts_with($r->action,'glue_')) {
            $records=$this->glue($r,$c); $ip=$records[$p['host']]??null;
            return new ManagementResult($r->action==='glue_delete'?$ip===null:$ip===$p['ip'],false,['host'=>$p['host'],'ip'=>$ip]);
        }
        switch ($r->action) {
            case 'forwarding':
                $after=$this->forwardState($r,$c,$facts);
                $same=$after['nameservers']===$p['nameservers'] && $after['inventory']===$p['inventory'];
                $ok=$same && $facts['forwarding']===$p['target'] && (!$p['target'] || $facts['method']==='Permanent Forward (301)');
                $facts=['forwarding'=>$facts['forwarding'],'unchanged'=>$same && $facts['forwarding']===$p['before']]; break;
            case 'nameservers':
                $rows = $facts['nameservers']; if (!is_array($rows) || !array_is_list($rows)) { break; }
                $actual = ManagementPayload::nameservers(array_map(fn ($row) => $row['nameserver'] ?? null, $rows)); $desired = $p['nameservers'];
                sort($actual); sort($desired);
                $ok = $actual === $desired && ($r->approvedSwitch === null || $facts['forwarding'] === false);
                $facts = ['nameservers' => $actual,'forwarding'=>$facts['forwarding']]; break;
            case 'lock': $ok = $facts['locked'] === $p['locked']; $facts = ['locked' => $facts['locked']]; break;
            case 'privacy_enable': case 'privacy_disable':
                $ok = $facts['privacy'] === ($r->action === 'privacy_enable'); $facts = ['enabled' => $facts['privacy']]; break;
            case 'auto_renew_off': $ok = $facts['auto_renew'] === false; $facts = ['auto_renew' => $facts['auto_renew']]; break;
            case 'auth_code_email': return new ManagementResult(true); // Engine requires original live email acknowledgement.
            case 'contact_profile':
                if ($r->profileId === null) { // The contactAdd reply was lost, so the account's contact list decides.
                    $id = ManagementProfiles::created($r, self::reply($this->read($r, $c, 'contactList', []), 'contactList'));
                    return new ManagementResult($id !== null, false, ['profile_id' => $id], $id === null);
                }
                $this->profile($r, $c, $r->profileId);
                $facts = ['profile_id' => $r->profileId]; $ok = true; break;
            case 'contacts':
                $id = ManagementProfiles::resolve($r, $c->now()); $this->profile($r, $c, $id);
                $roles = ['registrant'=>'registrant','admin'=>'administrative','tech'=>'technical','auxbilling'=>'billing']; $ok = true;
                foreach ($p['role'] === 'all' ? ContactDetails::ROLES : [$p['role']] as $role) { if (($facts['contact_ids'][$roles[$role]] ?? null) !== $id) { $ok = false; } }
                $facts = ['contact_ids' => $facts['contact_ids'], 'association_confirmed' => $ok]
                    + ($ok ? ['contacts' => array_fill_keys($p['role'] === 'all' ? ContactDetails::ROLES : [$p['role']], $p['contact'])] : []); break;
            default: throw new \DomainException('Unsupported management observation.');
        }
        return new ManagementResult($ok, false, $facts);
    }
    public function plan(ManagementRequest $r, RequestContext $c): array
    {
        if (self::dsAction($r->action)) { return $this->planDs($r, $c); }
        if ($r->action !== 'dns') { return parent::plan($r, $c); }
        $this->owned($r, $c); $inventory = $this->dnsInventory($r, $c); $seen = $r->payload()['preimage'] ?? null;
        if ($seen !== null && DnsSequence::records(['state'=>'complete','records'=>$seen]) !== DnsSequence::records($inventory)) { throw new \DomainException(self::DNS_CHANGED); }
        [$desired, $kept] = $seen === null ? DnsSequence::reuse($r->name, $inventory, $r->payload()['records'], $r->sequence()['confirmed'] ?? []) : [$r->payload()['records'], []];
        return ['preimage'=>$inventory, 'steps'=>array_map(fn($delta) => ['action'=>'dns', 'input'=>['delta'=>$delta]], DnsSequence::plan($r->name, $inventory, $desired)),
            ...($kept ? ['confirmed'=>$kept] : [])];
    }

    // DNS records: one planned delta per write, confirmed against a fresh complete inventory.
    private static function validateDns(array $payload): array
    {
        $keys = array_keys($payload); $list = fn($v) => is_array($v) && array_is_list($v) && count($v) <= 50;
        if (($keys !== ['records'] && $keys !== ['records','preimage']) || !$list($payload['records']) || (isset($payload['preimage']) && !$list($payload['preimage']))) { throw new \DomainException('Invalid DNS records.'); }
        return $payload; // The complete, freshly read inventory validates observed IDs and opaque rows in plan(); a form's preimage must still match it.
    }
    private function dnsInventory(ManagementRequest $r, RequestContext $c): array
    { return Dns::inventory($this->read($r, $c, 'dnsListRecords', ['domain'=>$r->name]), $r->name); }
    private function prepareDns(ManagementRequest $r, RequestContext $c): array
    {
        $this->owned($r, $c);
        if (DnsSequence::records($r->sequence()['preimage']) !== DnsSequence::records($this->dnsInventory($r, $c))) {
            if ($r->approvedNameservers !== null) { throw new ManagementStopped('records_changed'); }
            throw new \DomainException(self::DNS_CHANGED);
        }
        DnsSequence::mapping($r->name, $r->payload()['delta']); return $r->payload();
    }
    private function applyDns(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        $mapping = DnsSequence::mapping($r->name, $r->payload()['delta']);
        $body = $this->write($r, $c, $mapping->command, $mapping->parameters()); $ack = Dns::acknowledgement($body, $mapping);
        $facts = match (true) {
            $ack->outcome === Outcome::Success && is_string($ack->value('record_id')) => ['record_id'=>$ack->value('record_id')],
            Dns::refused($body, $mapping->command, self::NOT_DONE) => ['refused'=>true],
            default => [],
        };
        return $this->observeDns($facts ? $this->kept($r, $c, $facts) : $r, $c);
    }
    /** What NameSilo answered to a DNS or DS step, saved with its attempt before anything is read back, so a failed read loses nothing. */
    private function kept(ManagementRequest $r, RequestContext $c, array $facts): ManagementRequest
    {
        $this->acknowledge($r, $c, $facts);
        return new ManagementRequest($r->binding, $r->key, $r->name, $r->action, $r->payload(), $r->providerId, domainId: $r->domainId, sequence: [...$r->sequence(), 'ack'=>$facts]);
    }
    /** What a list read says about a sent step, right after it or on any later check. A kept refusal ends it once the complete list is still the one it started from. */
    private static function stepResult(ManagementRequest $r, bool $confirmed, array $after, \Closure $records, array $facts = []): ManagementResult
    {
        $refused = !$confirmed && ($r->sequence()['ack']['refused'] ?? false) && $after['state'] === 'complete' && $records($after) === $records($r->sequence()['preimage']);
        return new ManagementResult($confirmed, false, [...$facts, 'sequence_preimage'=>$after], $refused);
    }
    private function observeDns(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        $this->owned($r, $c); $observed = $this->dnsInventory($r, $c);
        $proven = DnsSequence::confirm($r->sequence()['preimage'], $observed, $r->payload()['delta'], $r->sequence()['ack']['record_id'] ?? null);
        return self::stepResult($r, $proven !== null, $observed, DnsSequence::records(...));
    }

    // DS records: NameSilo accepts or refuses each one, and the list read back afterwards says what happened.
    private function validateDs(string $action, #[\SensitiveParameter] array $payload): array
    {
        if (array_diff(array_keys($payload), ['ds','confirm_last_delete']) || !is_array($payload['ds'] ?? null)
            || (array_key_exists('confirm_last_delete', $payload) && !is_bool($payload['confirm_last_delete']))) {
            throw new \DomainException('Invalid DS request.');
        }
        if ($action === 'ds_add') { ManagementPayload::ds($payload['ds'], 'namesilo'); }
        return [...$payload, 'ds'=>Ds::tuple($payload['ds'])];
    }
    private function planDs(ManagementRequest $r, RequestContext $c): array
    {
        $input = $this->validate($r->action, $r->payload(), $r->name);
        $this->owned($r, $c);
        $body = $this->dsBody($r, $c);
        if (Ds::keyRecords($body)) { throw new \DomainException(DsState::KEY_RECORDS); }
        $inventory = Ds::inventory($body); $records = Ds::records($inventory);
        $present = in_array($input['ds'], $records, true);
        if (($r->action === 'ds_delete') !== $present || ($r->action === 'ds_add' && count($records) >= 50)) {
            throw new \DomainException('DS tuple precondition changed.');
        }
        if ($r->action === 'ds_delete' && count($records) === 1 && ($input['confirm_last_delete'] ?? false) !== true) {
            throw new \DomainException('Confirm deletion of the last DS record.');
        }
        return ['preimage'=>$inventory, 'steps'=>[['action'=>$r->action, 'input'=>$input]]];
    }
    private function dsBody(ManagementRequest $r, RequestContext $c): string
    { return $this->read($r, $c, 'dnsSecListRecords', DsMapping::listRecords($r->name)->parameters()); }
    private static function dsMapping(ManagementRequest $r): DsMapping
    { return $r->action === 'ds_add' ? DsMapping::add($r->name, $r->payload()['ds']) : DsMapping::delete($r->name, $r->payload()['ds']); }
    private function prepareDs(ManagementRequest $r, RequestContext $c): array
    {
        $current = $this->owned($r, $c);
        // The domain may have moved since the last sync. Its current host must be able to sign the zone.
        if ($r->action === 'ds_add') {
            $hosts = ManagementPayload::nameservers(array_map(fn ($row) => $row['nameserver'] ?? null, $current['nameservers'] ?? []), $r->binding->registrarKey);
            if (Profiles::of($r->binding->registrarKey)->unsigned($hosts)) { throw new ManagementStopped('ds_unsigned'); }
        }
        if (Ds::records($r->sequence()['preimage']) !== Ds::records(Ds::inventory($this->dsBody($r, $c)))) {
            throw new \DomainException('DS inventory changed.');
        }
        return $r->payload();
    }
    private function observeDs(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        $this->owned($r, $c);
        $observed = Ds::inventory($this->dsBody($r, $c));
        // Our pages and the nameserver switch read a DS change's list by the same name at every registrar.
        return self::stepResult($r, Ds::confirm(self::dsMapping($r), $r->sequence()['preimage'], $observed), $observed, Ds::records(...), ['records'=>$observed['records']]);
    }
}
