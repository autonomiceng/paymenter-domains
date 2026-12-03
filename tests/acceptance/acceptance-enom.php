<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

require_once dirname(__DIR__).'/Support/enom-history.php';

use Paymenter\Extensions\Servers\Domains\Data\SendFailure;
use Paymenter\Extensions\Servers\Domains\Registrars\Transport;

/** Synthetic registrar replies feed the installed driver's real readers and writers. */
final class AcceptanceRegistrar implements Transport
{
    public const TRANSFER_CODE = 'SyntheticTransfer123!';
    public const DEFAULT_NAMESERVERS = [
        'dns1.name-services.com', 'dns2.name-services.com', 'dns3.name-services.com',
        'dns4.name-services.com', 'dns5.name-services.com',
    ];

    public array $calls = [];
    public string $balance = '100.00';
    public array $taken = [];
    public array $outcomes = [];
    public array $registered = [];
    public array $nameservers = [];
    public array $contacts = [];
    public array $transfers = [];
    public array $sentHosts = [];
    public array $sentContacts = [];
    public array $authCodeEmails = [];
    public readonly string $transferExpiry;
    private array $orders = [];
    private array $unreported = [];
    private array $transferIds = [];
    private array $domainIds = [];

    public function __construct()
    {
        $this->transferExpiry = now()->addMonths(10)->toDateString();
    }

    public function count(string $command, ?string $name = null, ?string $fact = null): int
    {
        return count(array_filter($this->calls, static fn (array $call) =>
            $call[0] === $command && ($name === null || $call[1] === $name)
            && ($fact === null || $call[2] === $fact)));
    }

    public function exchange(string $url, #[\SensitiveParameter] ?string $body, array $headers, int $timeoutMs, int $bodyLimit): array
    {
        if ($url === 'https://data.iana.org/rdap/dns.json') {
            return ['status' => 200, 'body' => '{"services":[[["com"],["https://rdap.example.com/"]]]}'];
        }
        if (str_starts_with($url, 'https://rdap.example.com/domain/')) {
            $name = basename($url);
            $this->calls[] = ['RDAP', $name, null];
            return ['status' => 200, 'body' => json_encode([
                'objectClassName' => 'domain', 'ldhName' => $name, 'status' => ['active'],
                'events' => [
                    ['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z'],
                    ['eventAction' => 'expiration', 'eventDate' => $this->transferExpiry.'T00:00:00Z'],
                ],
            ], JSON_THROW_ON_ERROR)];
        }
        same('https://resellertest.enom.com/interface.asp', $url, 'Only the synthetic Enom test endpoint');
        parse_str($body ?? '', $form);
        $name = $this->name($form);
        $command = $form['Command'];
        $fact = match ($command) {
            'GetContacts' => $this->contacts[$name]['EmailAddress'] ?? null,
            'TP_GetOrder' => $this->transfers[$name] ?? null,
            default => null,
        };
        $this->calls[] = [$command, $name, $fact];
        if ($command === 'TP_CreateOrder') {
            expect(($form['AuthInfo1'] ?? null) === self::TRANSFER_CODE, 'The registrar receives the exact customer auth code');
        }
        $outcome = $this->outcomes[$name] ?? null;
        if ($command === 'Purchase' && in_array($outcome, ['lost', 'missing'], true)) {
            if ($outcome === 'lost') {
                $this->register($name);
            } else {
                $this->unreported[$name] = now()->tz('America/Denver')->format('n/j/Y g:i:s A');
            }
            throw new SendFailure('timeout', $timeoutMs);
        }
        return ['status' => 200, 'body' => $this->reply($command, $name, $form)];
    }

    public function readAfterWrite(string $name, string $write, string $read): bool
    {
        $commands = array_column(array_filter($this->calls, static fn (array $call) => $call[1] === $name), 0);
        $sent = array_search($write, $commands, true);
        return $sent !== false && in_array($read, array_slice($commands, $sent + 1), true);
    }

    private function name(array $form): string
    {
        if (isset($form['SLD1'], $form['TLD1'])) {
            return $form['SLD1'].'.'.$form['TLD1'];
        }
        if (isset($form['SLD'], $form['TLD'])) {
            return $form['SLD'].'.'.$form['TLD'];
        }
        if ($form['Command'] === 'GetOrderDetail') {
            return $this->orders[(int) ($form['OrderID'] ?? 0)]['name'] ?? '';
        }
        return $this->transferIds[(int) ($form['TransferOrderID'] ?? 0)] ?? $form['DomainName'] ?? '';
    }

    private function order(string $name, string $type, string $expiry): int
    {
        $id = 1000 + count($this->orders);
        $this->orders[$id] = [
            'name' => $name,
            'type' => $type,
            'expiry' => $expiry,
            'date' => now()->tz('America/Denver')->format('n/j/Y g:i:s A'),
        ];
        $this->domainIds[$name] ??= $id;
        $this->registered[$name] = $expiry;
        return $id;
    }

    private function register(string $name): int
    {
        return $this->order($name, 'Register', now()->addYear()->toDateString());
    }

    public function revealRegistration(string $name): void
    {
        $id = $this->register($name);
        $this->orders[$id]['date'] = $this->unreported[$name];
    }

    private function renew(string $name): int
    {
        return $this->order($name, 'Renew', Carbon\CarbonImmutable::parse($this->registered[$name])->addYearNoOverflow()->toDateString());
    }

    private function startTransfer(string $name): string
    {
        $id = 7001 + count($this->transferIds);
        $this->transferIds[$id] = $name;
        return '<transferorder><transferorderid>'.$id.'</transferorderid></transferorder>';
    }

    public function transferReference(string $name): string
    {
        return (string) array_search($name, $this->transferIds, true);
    }

    public function completeTransfer(string $name): void
    {
        $this->transfers[$name] = 'completed';
        $this->order($name, 'Transfer', Carbon\CarbonImmutable::parse($this->transferExpiry)->addYearNoOverflow()->toDateString());
    }

    private function transferReply(string $name, int $id): string
    {
        [$header, $item] = match ($this->transfers[$name] ?? null) {
            'completed' => ['3', '5'],
            'rejected' => ['2', '4'],
            default => ['5', '100'],
        };
        [$label, $ending] = explode('.', $name, 2);
        return '<TransferOrder><TransferOrderID>'.$id.'</TransferOrderID><StatusID>'.$header.
            '</StatusID><TransferOrderDetail><SLD>'.$label.'</SLD><TLD>'.$ending.
            '</TLD><StatusID>'.$item.'</StatusID></TransferOrderDetail></TransferOrder>';
    }

    private function contactReply(string $name): string
    {
        $registrant = ($this->contacts[$name] ?? []) + ['FirstName' => 'Test', 'LastName' => 'Owner', 'Address1' => '1 Synthetic Street',
            'City' => 'Seattle', 'StateProvince' => 'WA', 'PostalCode' => '98101', 'Country' => 'US',
            'Phone' => '+1.2065550100', 'EmailAddress' => 'registrant@example.com'];
        $body = '';
        foreach (['Registrant', 'Admin', 'Tech', 'AuxBilling'] as $role) {
            $body .= '<'.$role.'>';
            foreach ($registrant as $key => $value) {
                $tag = $role.$key;
                $body .= '<'.$tag.'>'.htmlspecialchars($value, ENT_XML1).'</'.$tag.'>';
            }
            $body .= '</'.$role.'>';
        }
        return '<GetContacts>'.$body.'</GetContacts>';
    }

    private function reply(string $command, string $name, array $form): string
    {
        if ($command === 'PE_GetRetailPricing') {
            return implode("\n", [
                'tld1: com', 'regprice1: 99.00', 'resellerpricereg1: 10.00', 'registerenabled1: true',
                'renewprice1: 99.00', 'resellerpricerenew1: 10.00', 'renewenabled1: true',
                'transferprice1: 99.00', 'resellerpricetran1: 10.00', 'transferenabled1: true',
                'Command: PE_GETRETAILPRICING', 'ErrCount: 0', 'MaxPeriod: 1', 'Done: true',
            ]);
        }
        if ($command === 'Purchase' && ($this->outcomes[$name] ?? null) === 'rejected') {
            require dirname(__DIR__).'/Support/registration-refusal-reply.php';
            return $purchaseRefusal;
        }
        if ($command === 'ModifyNS') {
            $this->sentHosts[$name][] = array_values(array_filter($form,
                static fn (string $key) => preg_match('/^NS[0-9]+$/D', $key), ARRAY_FILTER_USE_KEY));
        }
        if ($command === 'Contacts') {
            $this->sentContacts[$name][] = $form['RegistrantEmailAddress'] ?? null;
        }
        if ($command === 'SynchAuthInfo' && ($form['EmailEPP'] ?? null) === 'True') {
            $this->authCodeEmails[] = $name;
        }
        $body = match ($command) {
            'GetBalance' => '<AvailableBalance>'.$this->balance.'</AvailableBalance>',
            'GetTLDList' => '<TLDList><TLD>com</TLD></TLDList>',
            'GetTLDDetails' => '<TLDs><TLD><TLD>com</TLD><Registration><Minimum>1</Minimum><Maximum>1</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>false</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs>',
            'GetExtAttributes' => '<ResponseCount>0</ResponseCount>',
            'PE_GetProductPrice' => '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>10.0000</Price></ProductPrice>',
            'Check' => '<Domains><Domain><Name>'.$name.'</Name><RRPCode>'.(isset($this->taken[$name]) || isset($this->registered[$name]) || isset($this->transfers[$name]) ? '211' : '210').'</RRPCode><IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP><Prices><Currency/><Renewal>10.00</Renewal></Prices>'.(isset($this->transfers[$name]) ? '<Properties><Transferable>true</Transferable></Properties>' : '').'</Domain></Domains>',
            'GetExtendInfo' => '<Expiration>'.(isset($this->registered[$name]) ? $this->registered[$name].'T12:00:00Z' : '').'</Expiration><Price>10.00</Price><RegistrarHold>False</RegistrarHold><MaxExtension>8</MaxExtension>',
            'Extend' => '<RRPCode>200</RRPCode><OrderID>'.$this->renew($name).'</OrderID>',
            'Purchase' => '<RRPCode>200</RRPCode><OrderID>'.$this->register($name).'</OrderID><ExpirationDate>'.$this->registered[$name].'</ExpirationDate>',
            'TP_CreateOrder' => $this->startTransfer($name),
            'TP_GetOrder' => $this->transferReply($name, (int) $form['TransferOrderID']),
            'GetDomainInfo' => isset($this->registered[$name])
                ? '<GetDomainInfo><DomainName DomainNameID="'.$this->domainIds[$name].'">'.$name.'</DomainName><Status><Belongs-To>test-uid</Belongs-To><Expiration>'.$this->registered[$name].'T12:00:00Z</Expiration></Status></GetDomainInfo>'
                : (isset($this->transfers[$name]) ? '<GetDomainInfo><DomainName DomainNameID="900">'.$name.'</DomainName><Status><Belongs-To>other-account</Belongs-To><Expiration>'.$this->transferExpiry.'</Expiration></Status></GetDomainInfo>' : ''),
            'GetDomainExp' => '<ExpirationDate>'.($this->registered[$name] ?? '').'</ExpirationDate>',
            'GetRenew' => '<RenewName>0</RenewName>',
            'GetRegLock' => '<Reg-Lock>1</Reg-Lock>',
            'GetWPPSInfo' => '<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>0</WPPSExists><WPPSEnabled>0</WPPSEnabled></GetWPPSInfo>',
            'GetDNS' => implode('', array_map(static fn (string $server) => '<dns>'.$server.'</dns>',
                $this->nameservers[$name] ?? self::DEFAULT_NAMESERVERS)),
            'GetContacts' => $this->contactReply($name),
            'GetHosts' => '<DomainServices><HostRecords>true</HostRecords></DomainServices>',
            'GetDomainSRVHosts' => '<srv-records/>',
            'GetDnsSec' => '<success>true</success><DnsSecDataCount>0</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result></DnsSecData>',
            'ModifyNS', 'Contacts' => '',
            'SynchAuthInfo' => '<InfoSynched>'.(($form['EmailEPP'] ?? null) === 'True' ? 'true' : 'false').'</InfoSynched>',
            'GetOrderList' => enomHistoryPage(array_map(static fn (int $id, array $order) => ['id' => $id, 'date' => $order['date']],
                array_keys($this->orders), array_values($this->orders))),
            'GetOrderDetail' => $this->orderDetail((int) ($form['OrderID'] ?? 0)),
            default => throw new LogicException('Unexpected synthetic registrar command '.$command),
        };
        return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
    }

    private function orderDetail(int $id): string
    {
        $order = $this->orders[$id] ?? null;
        if ($order === null) {
            return '';
        }
        return '<Order><OrderID>'.$id.'</OrderID><Result>true</Result><OrderBillAmount>$10.00</OrderBillAmount><BillDate>'.
            $order['date'].'</BillDate><OrderDetail><Description>'.$order['name'].'</Description><ProductType>'.$order['type'].
            '</ProductType><Quantity>1</Quantity><Status>Successful</Status><OrderStatus>Closed</OrderStatus><AmountPaid>10.00</AmountPaid><ExpiryDateTime>'.
            $order['expiry'].'</ExpiryDateTime></OrderDetail></Order>';
    }
}
