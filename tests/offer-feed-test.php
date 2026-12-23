<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueFreshness, PricedFeed};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\FeedRun;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Action, Environment, Query, RequestBudget, RequestContext, RequestOrigin,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver as EnomDriver, OfferFeed as EnomFeed};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter as EnomClient;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, Transport, Environment as EnomEnvironment};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client as NameSiloClient, Driver as NameSiloDriver, OfferFeed as NameSiloFeed};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, Environment as WireEnvironment, RegistrarRequest, RequestContext as WireContext, TransportResponse};

$clock = new class implements Clock {
    public DateTimeImmutable $at;
    public function __construct() { $this->at = new DateTimeImmutable('2026-11-02T20:00:00Z'); }
    public function now(): DateTimeImmutable { return $this->at; }
};
$context = static fn (AccountBinding $binding, int $calls = 5) => new RequestContext($binding, RequestOrigin::Background,
    $clock->now()->modify('+130 seconds'), new RequestBudget($calls), $clock);
$refuses = static function (callable $work): void {
    try { $work(); } catch (DomainException|InvalidArgumentException|RuntimeException $e) { return; }
    throw new LogicException('Expected feed refusal.');
};
$indexed = static function (iterable $commands): array {
    $out = []; foreach ($commands as $command) { $out[$command->tld()] = $command; } return $out;
};
$enomWire = new class implements Transport {
    public array $calls = [];
    public string $currency = 'USD';
    public string $register = '10.0010';
    public string $renew = '11.0000';
    public string $enabled = 'true';
    public string $transfer = 'false';
    public bool $omit = false;
    /** Fields of the first row, .com, sent with another value or left out (null). */
    public array $com = [];
    public ?int $fail = null;
    public ?Closure $during = null;
    public function send(EnomEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
    {
        $this->calls[] = [$environment, $command, $parameters, $timeoutMs];
        if ($this->during !== null) { ($this->during)(); }
        $header = '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done>';
        if ($command === ReadCommand::Tlds) { return $header.'<TLDList><TLD>com</TLD><TLD>co.uk</TLD><TLD>pro</TLD><TLD>org</TLD></TLDList></interface-response>'; }
        $us = ($parameters['TLD'] ?? null) === 'us';
        if ($command === ReadCommand::TldInfo) {
            if ($parameters['TLD'] === 'pe') {
                return $header.'<tlds><tld><TLD>PE</TLD><ExtAttributes>False</ExtAttributes>'
                    .'<Registration><Unit>Year</Unit><Minimum>1</Minimum><Maximum>5</Maximum><DNSRequired>True</DNSRequired></Registration>'
                    .'<Renewal><AutoRenewOnly>False</AutoRenewOnly></Renewal></tld></tlds></interface-response>';
            }
            return $header.'<TLDs><TLD><TLD>'.$parameters['TLD'].'</TLD><Registration><Minimum>1</Minimum><Maximum>3</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>'.($us || $parameters['TLD'] === 'app' ? 'true' : 'false').'</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs></interface-response>';
        }
        if ($command === ReadCommand::Attributes && $parameters['TLD'] === 'app') {
            return $header.'<Attributes><Attribute><Name>app_agree</Name><Required>1</Required><IsChild>0</IsChild>'
                .'<UserDefined>False</UserDefined><Options><Option><Value>Yes</Value></Option></Options></Attribute></Attributes></interface-response>';
        }
        if ($us && $command === ReadCommand::Attributes) {
            // GetExtAttributes lists the country as a child without inline choices.
            $fields = '';
            foreach (['us_nexus'=>['C11','C31','C32'], 'global_cc_us'=>[], 'us_purpose'=>['P1','P2']] as $name=>$values) {
                $options = '';
                foreach ($values as $value) { $options .= "<Option><Value>$value</Value></Option>"; }
                $fields .= "<Attribute><Name>$name</Name><UserDefined>False</UserDefined>"
                    .($values ? "<Required>1</Required><IsChild>0</IsChild><Options>$options</Options>"
                        : '<Required>0</Required><IsChild>1</IsChild><Options />').'</Attribute>';
            }
            return $header.'<Attributes>'.$fields.'</Attributes></interface-response>';
        }
        if ($command === ReadCommand::Attributes) { return $header.'<ResponseCount>0</ResponseCount></interface-response>'; }
        $years = $parameters['Years'];$rate=match($years){1=>$this->register,2=>'9.0000',5=>'8.0000',10=>'7.0000'};
        if ($this->fail === $years) { throw new RuntimeException('Synthetic read failure.'); }
        // Recorded synthetic Text shape, including per-row currency (not just envelope currency).
        $body = "Command={$command->value}\nErrCount=0\nDone=true\nCount=3\n";
        foreach (['com', 'co.uk', 'pro'] as $i => $tld) {
            $n = $i + 1;
            $body .= "TLD$n=$tld\nCurrency$n={$this->currency}\nRegisterPrice$n=999.00\nResellerPriceRenew$n={$this->renew}\nRenewEnabled$n=true\nResellerPriceTran$n=12.0000\nTransferEnabled$n={$this->transfer}\n"
                .'ResellerPriceRGP'.$n.'='.['com' => '160.00', 'co.uk' => '40.00', 'pro' => '0.00'][$tld]."\nRGPEnabled$n=".($tld === 'com' ? 'true' : 'false')."\n";
            if (!$this->omit) { $body .= "ResellerPriceReg$n={$rate}\nRegisterEnabled$n={$this->enabled}\n"; }
        }
        foreach ($this->com as $field => $value) { $body = preg_replace("/^{$field}1=.*\n/m", $value === null ? '' : "{$field}1=$value\n", $body); }
        return $body;
    }
};
foreach ([Environment::Test, Environment::Live] as $environment) {
    $wireEnvironment = EnomEnvironment::from($environment->value);
    $binding = new AccountBinding('enom', 1, $environment, 'synthetic-account');
    $driver = new EnomDriver(new EnomClient($binding, 'synthetic-account', 'placeholder-key', $enomWire), ['com', 'co.uk', 'pro']);
    $feed = new EnomFeed($driver, new CatalogueFreshness(48));
    $enomWire->calls = [];
    $c = $context($binding); $rows = $indexed($feed->prices($c));
    same('10.0010', $rows['com']->costs['register:1']->total ?? null, 'Enom feed returns exact reseller cost observations');
    same(5, count($enomWire->calls), 'Four buckets and one suffix list, independent of catalogue size');
    same(0, $c->budget->remaining(), 'Every feed wire consumes the bound request budget');
    same([1, 2, 5, 10], array_column(array_column(array_slice($enomWire->calls, 0, 4), 2), 'Years'), 'All four bucket requests use explicit years');
    foreach ($enomWire->calls as [$env, $command, $parameters, $timeout]) {
        same($wireEnvironment, $env, 'Both environments remain explicitly bound');
        expect($timeout > 0 && $timeout <= 25000, 'Feed preserves transport deadline');
        if ($command === ReadCommand::RetailPricing) { same(1, $parameters['TLDOnly'], 'Account reseller feed has no hypothetical domain quantity'); }
    }
    same('110.0000', $rows['com']->costs['renew:10']->total, 'Ten-year renewal uses the renewal rate');
    same(false, isset($rows['com']->costs['transfer:2']), 'Transfers only add one year');
    same(['160.0000', null, null], [$rows['com']->costs['restore:1']->total, $rows['co.uk']->costs['restore:1']->total, $rows['pro']->costs['restore:1']->total],
        'The one-year bucket gives the restore cost, and none when Enom turns it off');
    $pe = $feed->facts('pe', $context($binding, 2));
    same(['pe', range(1, 5), true, []], [$pe->tld(), $pe->facts->terms['register'], $pe->facts->requiresNameservers, $pe->facts->registryFields],
        'An uppercase Enom reply supplies terms and DNS requirements for the requested ending');
    $app = $feed->facts('app', $context($binding, 2))->facts;
    foreach (['register','renew','transfer'] as $action) {
        expect($app->saleInputs('enom','app',$action,true), 'A single matching HTTPS acknowledgement permits '.$action);
    }
    same(TldFacts::UNSUPPORTED[0], OfferTerms::unsupportedCause($app, 'enom', 'dev'), 'An attribute for another TLD stays blocked');
    $fields = $app->registryFields;
    expect(!RegistryInputs::supported('enom','app',null), 'Missing metadata cannot mean no fields');
    expect(!RegistryInputs::supported('enom','app',[...$fields, ['name'=>'other']]), 'Unknown fields stay blocked');
    $fields[0]['options'][0]['value'] = 'No';
    expect(!RegistryInputs::supported('enom','app',$fields), 'A negative choice is not an acknowledgement');
    $us = $feed->facts('us', $context($binding, 2))->facts;
    expect($us->saleInputs('enom', 'us', 'register', true), 'Enom can sell .us with an empty country child');
    same('18.0000', $rows['co.uk']->costs['register:2']->total, 'Compound suffix and annual-to-term exact total');
    same('70.0000', $rows['com']->costs['register:10']->total, 'No float rounding on ten-year totals');
    same('27.0000', $rows['com']->costs['register:3']->total ?? null, 'Documented bracket covers year three exactly');
    same('72.0000', $rows['com']->costs['register:9']->total ?? null, 'Documented bracket covers year nine exactly');
    same(false, $rows['com']->costs['transfer:1']->enabled, 'Explicit disabled differs from absent');
    same(null, $rows['com']->costs['transfer:1']->total, 'Disabled is not zero-priced');
    same([], $rows['org']->costs, 'Listed but unpriced ending is discovery only');
    $oldAt = $rows['com']->costs['register:1']->observedAt;
    $clock->at = $clock->at->modify('+1 hour');
    $before = count($enomWire->calls); $facts = $feed->facts('co.uk', $context($binding, 2));
    same(2, count($enomWire->calls) - $before, 'Cold facts use exactly two reads, never price-per-term reads');
    same([1, 2, 3], $facts->facts->terms['register'], 'Registry term facts preserved');
    same(range(1, 10), $facts->facts->terms['renew'], 'Enabled renewal rates supply the full range');
    same([], $facts->facts->terms['transfer'] ?? [], 'Disabled bulk transfer proves no term');
    same(172800, $rows['com']->costs['renew:1']->freshUntil->getTimestamp() - $oldAt->getTimestamp(), 'Daily costs survive one missed run');
    same([[], true, false, false], [$facts->facts->registryFields, $facts->facts->renewalSafe, $facts->facts->requiresNameservers, $facts->facts->autoRenewOnly], 'Independent registry and renewal facts');
    same($oldAt, $rows['com']->costs['register:1']->observedAt, 'Facts do not freshen previous costs');
    same($clock->now(), $facts->facts->observedAt, 'Facts have their own observation age');
    $enomWire->transfer = 'true';
    $priced = $indexed($feed->prices($context($binding)));
    $pro = $priced['pro']->costs;
    same(['10.0010', '11.0000'], [$pro['register:1']->total, $pro['renew:1']->total], 'Enom still registers and renews .pro');
    same('12.0000', $priced['com']->costs['transfer:1']->total, 'An ordinary transfer still adds a year');
    same(false, $pro['transfer:1']->enabled, 'A priced .pro transfer cannot guarantee the paid year');
    same([], $feed->facts('pro', $context($binding, 2))->facts->terms['transfer'], 'No .pro transfer term is offered');
    $enomWire->transfer = 'false';
    $enomWire->renew = '0.0000';
    $missingRenew = $indexed($feed->prices($context($binding)));
    same(false, isset($missingRenew['com']->costs['renew:1']), 'Zero renewal price remains unknown');
    same([], $feed->facts('com', $context($binding, 2))->facts->terms['renew'], 'Unknown annual renewal cannot enable sales');
    $enomWire->renew = '11.0000';
    $explicit = new EnomFeed($driver, new CatalogueFreshness, terms: [1 => [1], 2 => [2, 3, 4], 5 => [5], 10 => [10]]);
    same('27.0000', $indexed($explicit->prices($context($binding)))['com']->costs['register:3']->total, 'Only supplied bucket evidence enables another exact term');
    $refuses(fn () => new EnomFeed($driver, new CatalogueFreshness, terms: [5 => [4]]));
    $enomWire->enabled = 'false'; $enomWire->register = '0.00';
    same(false, $indexed($feed->prices($context($binding)))['com']->costs['register:1']->enabled, 'Provider disabled sentinel is positive evidence');
    $enomWire->enabled = 'true'; $enomWire->register = '10.0010'; $good = $indexed($feed->prices($context($binding)));
    // One row that cannot be used says nothing about its own TLD, and the others go on.
    foreach ([['RegisterEnabled'=>'maybe'], ['RenewEnabled'=>''], ['RegisterEnabled'=>null], ['ResellerPriceReg'=>'0.00'], ['ResellerPriceReg'=>'broken'], ['ResellerPriceRenew'=>null], ['RGPEnabled'=>'']] as $enomWire->com) {
        $read = $indexed($feed->prices($context($binding))); $case = json_encode($enomWire->com);
        same([true, []], [$read['com']->unread, $read['com']->costs], 'The TLD of an unusable row is unread, never disabled: '.$case);
        same([false, false, array_keys($good['co.uk']->costs), array_keys($good['pro']->costs)],
            [$read['co.uk']->unread, $read['pro']->unread, array_keys($read['co.uk']->costs), array_keys($read['pro']->costs)], 'The other TLDs keep their prices: '.$case);
    }
    $enomWire->com = ['RegisterEnabled'=>'false', 'ResellerPriceReg'=>'broken']; $read = $indexed($feed->prices($context($binding)));
    same([false, false], [$read['com']->unread, $read['com']->costs['register:1']->enabled], 'A flag that says off turns the term off, whatever its price');
    $enomWire->com = []; $enomWire->omit = true;
    same(false, isset($indexed($feed->prices($context($binding)))['com']->costs['register:1']), 'Omitted row fields supply no price');
    $enomWire->omit = false; $enomWire->enabled = 'true'; $enomWire->register = '0.00';
    same(false, isset($indexed($feed->prices($context($binding)))['com']->costs['register:1']), 'Enabled zero is malformed, never disabled or free');
    $enomWire->register = '10.0010'; $enomWire->currency = 'EUR';
    $refuses(fn () => $feed->prices($context($binding))); $enomWire->currency = 'USD';
    $enomWire->fail = 5; $refuses(fn () => $feed->prices($context($binding))); $enomWire->fail = null;
    $before = count($enomWire->calls); $refuses(fn () => $feed->prices($context($binding, 4)));
    same($before, count($enomWire->calls), 'Insufficient whole-feed request capacity sends nothing');
    $wrong = new AccountBinding('enom', 2, $environment, 'other-account');
    $refuses(fn () => $feed->prices($context($wrong)));
    same($before, count($enomWire->calls), 'Wrong account cannot send or borrow feed data');
    // The queue/writer owns durable generations. A later start during reads invalidates this buffered run.
    $generation = 1; $expected = 1; $currentBinding = $binding;
    $guard = static function () use (&$generation, $expected, &$currentBinding, $binding): void {
        $binding->requireMatch($currentBinding);
        if ($generation !== $expected) { throw new DomainException('Superseded run.'); }
    };
    $enomWire->during = static function () use (&$generation): void { $generation = 2; };
    $refuses(fn () => FeedRun::prices($feed, $context($binding), $guard));
    $generation = 1;
    $enomWire->during = static function () use (&$currentBinding, $wrong): void { $currentBinding = $wrong; };
    $refuses(fn () => FeedRun::prices($feed, $context($binding), $guard));
    $enomWire->during = null; $currentBinding = $binding;
    same(4, count(FeedRun::prices($feed, $context($binding), $guard)), 'Current bound run exposes observations only after the final guard');
}
$nameSiloWire = new class implements DeadlineTransport {
    public array $calls = [];
    public array $rows = ['com' => ['registration' => '10.01', 'renew' => '11.00', 'transfer' => '12.00'],
        'co.uk' => ['registration' => '20.00', 'renew' => '21.00', 'transfer' => '22.00'],
        'org' => ['registration' => '0.00', 'renew' => '11.00', 'transfer' => '12.00']];
    public function send(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey): TransportResponse { throw new LogicException('Deadline required.'); }
    public function sendWithin(WireEnvironment $environment, WireContext $context, RegistrarRequest $request, string $apiKey, int $timeoutMs): TransportResponse
    {
        $this->calls[] = [$environment, $context, $request->command, $request->parameters()];
        return new TransportResponse(200, json_encode(['request' => ['operation' => 'getPrices', 'ip' => '192.0.2.1'], 'reply' => ['code' => 300, 'detail' => 'synthetic', ...$this->rows]], JSON_THROW_ON_ERROR));
    }
};
foreach ([Environment::Test, Environment::Live] as $environment) {
    $binding = new AccountBinding('namesilo', 3, $environment, 'synthetic-account');
    $driver = new NameSiloDriver(new NameSiloClient($binding, 'placeholder-key', $nameSiloWire), ['register', 'renew', 'transfer'], $clock);
    $feed = new NameSiloFeed($driver, new CatalogueFreshness);
    $before = count($nameSiloWire->calls); $rows = $indexed($feed->prices($context($binding, 1)));
    same(1, count($nameSiloWire->calls) - $before, 'NameSilo feed uses exactly one getPrices');
    same('10.0100', $rows['com']->costs['register:1']->total, 'NameSilo exact annual account price');
    same('21.0000', $rows['co.uk']->costs['renew:1']->total, 'Dotted keys do not use dot-path lookup');
    same('109.0100', $rows['com']->costs['register:10']->total, 'Only the first year receives the registration rate');
    same('110.0000', $rows['com']->costs['renew:10']->total, 'All renewal years use the account renewal price');
    same(21, count($rows['org']->costs), 'Quarantined row retracts every term');
    foreach ($rows['org']->costs as $cost) {
        same(false, $cost->enabled, 'Quarantined cost is unavailable');
        same(null, $cost->total, 'Quarantined cost is unknown, never zero');
    }
    same([$environment === Environment::Test ? WireEnvironment::Sandbox : WireEnvironment::Live, WireContext::Background, 'getPrices', []], end($nameSiloWire->calls), 'Bound environment, batch origin, and no retail flag');
    $facts = $feed->facts('com', $context($binding))->facts;
    same(['register' => range(1, 10), 'renew' => range(1, 10), 'transfer' => [1]], $facts->terms, 'Same offered terms on both accounts');
    same(true, $facts->requiresNameservers, 'NameSilo registrations send nameservers');
    foreach (['us', 'ca', 'eu'] as $ending) {
        $nameSiloWire->rows[$ending] = $nameSiloWire->rows['com'];
        $restricted = $feed->facts($ending, $context($binding))->facts;
        expect($restricted->registryFields !== [], 'The account price cannot supply registry details');
        if ($ending === 'us') {
            expect($restricted->saleInputs('namesilo','us','register',true), 'The .us form supplies the two required fields');
            expect($restricted->saleInputs('namesilo','us','transfer',true), 'Transfers collect the same .us fields');
            continue;
        }
        same(TldFacts::UNSUPPORTED[0], OfferTerms::unsupportedCause($restricted, 'namesilo', $ending), 'Staff see the registry details refusal');
    }
    $nameSiloWire->rows['dev'] = $nameSiloWire->rows['com'];
    $dev = $feed->facts('dev', $context($binding))->facts;
    same([], $dev->registryFields, 'Standard NameSilo profile for .dev');
    same($facts->terms, $dev->terms, 'All priced terms available with the HTTPS notice');
    $nameSiloWire->rows['ai'] = $nameSiloWire->rows['com'];
    $ai = $feed->facts('ai', $context($binding))->facts;
    same([[], []], [$ai->terms['register'], $ai->terms['renew']], 'Annual billing cannot serve the .ai minimum');
    foreach ([Action::Register, Action::Renew] as $action) {
        $query = new Query('example.com', $action, 3);
        $quote = $driver->quote($query, $context($binding))->evidence()->quote;
        $cost = \Paymenter\Extensions\Servers\Domains\Catalogue\Cost::advisory($driver->quote($query, $context($binding)), $binding, $query, 'com', $clock->now());
        same($rows['com']->costs[$action->value.':3']->total, $cost->total, 'Checkout refresh matches the list');
        same($cost->total, $quote->cost->amount, 'Spend check sees the whole term');
    }
    $before = count($nameSiloWire->calls);
    $bad = new AccountBinding('namesilo', 4, $environment, 'other-account');
    $refuses(fn () => $feed->prices($context($bad, 1)));
    same($before, count($nameSiloWire->calls), 'Cross-account NameSilo read sends nothing');
}
same(172800, (new CatalogueFreshness)->maxAge(), 'Default price freshness covers two daily intervals');
putenv('DOMAINS_PRICE_FRESHNESS_SECONDS=86400');
same(172800, (new CatalogueFreshness)->maxAge(), 'Environment cannot override staff price freshness');
putenv('DOMAINS_PRICE_FRESHNESS_SECONDS');
foreach ([23, 169] as $invalid) { $refuses(fn () => new CatalogueFreshness($invalid)); }
echo "Neutral feed adapter checks passed.\n";
