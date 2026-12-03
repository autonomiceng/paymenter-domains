<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

require_once dirname(__DIR__).'/Support/enom-wire.php';
require_once dirname(__DIR__).'/Support/enom-history.php';

use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;

/** Synthetic registrar replies feed the installed driver's real readers and writers. */
final class AcceptanceRegistrar
{
    public const TRANSFER_CODE = 'SyntheticTransfer123!';

    public array $calls = [];
    public string $balance = '100.00';
    public array $taken = [];
    public array $outcomes = [];
    public array $registered = [];
    public array $nameservers = [];
    public array $contacts = [];
    public array $transfers = [];
    public array $authCodeEmails = [];
    public readonly string $transferExpiry;
    private array $orders = [];
    private array $transferIds = [];
    private array $domainIds = [];

    public function __construct()
    {
        $this->transferExpiry = now()->addMonths(10)->toDateString();
        resetWire(['reply' => $this->reply(...), 'during' => $this->send(...)]);
    }

    public function count(string $command, ?string $name = null): int
    {
        return count(array_filter($this->calls, static fn (array $call) =>
            $call[0] === $command && ($name === null || $call[1] === $name)));
    }

    private function send(array $form): void
    {
        same('https://resellertest.enom.com/interface.asp', $GLOBALS['enomWire']['options'][CURLOPT_URL], 'Only the test registrar');
        $name = $this->name($form);
        $command = $form['Command'];
        $this->calls[] = [$command, $name];
        if ($command === 'Purchase') {
            $this->updateContacts($name, $form);
        }
        if ($command === 'TP_CreateOrder') {
            expect(($form['AuthInfo1'] ?? null) === self::TRANSFER_CODE, 'The registrar receives the exact customer auth code');
        }
        $outcome = $this->outcomes[$name] ?? null;
        $lost = $command === 'Purchase' && in_array($outcome, ['lost', 'missing'], true);
        if ($lost && $outcome === 'lost') {
            $this->register($name);
        }
        $GLOBALS['enomWire']['execFail'] = $lost;
        $GLOBALS['enomWire']['reply'] = $lost ? static fn () => '' : $this->reply(...);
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

    private function updateNameservers(string $name, array $form): string
    {
        $this->nameservers[$name] = array_values(array_filter($form, static fn (string $key) => preg_match('/^NS[0-9]+$/D', $key), ARRAY_FILTER_USE_KEY));
        return '';
    }

    private function updateContacts(string $name, array $form): string
    {
        foreach ($form as $key => $value) {
            if (preg_match('/^(Registrant|Admin|Tech|AuxBilling).+$/D', $key, $matches)) {
                $this->contacts[$name][$matches[1]][$key] = $value;
            }
        }
        return '';
    }

    private function contactReply(string $name): string
    {
        $roles = '';
        foreach ($this->contacts[$name] ?? [] as $role => $fields) {
            $roles .= '<'.$role.'>';
            foreach ($fields as $key => $value) {
                $roles .= '<'.$key.'>'.htmlspecialchars($value, ENT_XML1).'</'.$key.'>';
            }
            $roles .= '</'.$role.'>';
        }
        return '<GetContacts>'.$roles.'</GetContacts>';
    }

    private function reply(array $form): string
    {
        $command = $form['Command'];
        $name = $this->name($form);
        if ($command === 'PE_GetRetailPricing') {
            return implode("\n", [
                'tld1: com', 'regprice1: 99.00', 'resellerpricereg1: 10.00', 'registerenabled1: true',
                'renewprice1: 99.00', 'resellerpricerenew1: 10.00', 'renewenabled1: true',
                'transferprice1: 99.00', 'resellerpricetran1: 10.00', 'transferenabled1: true',
                'Command: PE_GETRETAILPRICING', 'ErrCount: 0', 'MaxPeriod: 1', 'Done: true',
            ]);
        }
        if ($command === 'Purchase' && ($this->outcomes[$name] ?? null) === 'rejected') {
            return '<interface-response><Command>Purchase</Command><ErrCount>1</ErrCount><errors><Err1>Validation error. Failed to create order.</Err1></errors><RRPCode>541</RRPCode><ResponseCount>0</ResponseCount><Done>true</Done></interface-response>';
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
                $this->nameservers[$name] ?? ['ns1.provider.example', 'ns2.provider.example'])),
            'GetContacts' => $this->contactReply($name),
            'GetHosts' => '<DomainServices><HostRecords>true</HostRecords></DomainServices>',
            'GetDomainSRVHosts' => '<srv-records/>',
            'GetDnsSec' => '<success>true</success><DnsSecDataCount>0</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result></DnsSecData>',
            'ModifyNS' => $this->updateNameservers($name, $form),
            'Contacts' => $this->updateContacts($name, $form),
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
