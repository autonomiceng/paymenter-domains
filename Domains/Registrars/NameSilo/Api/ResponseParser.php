<?php
// Adapted from Enom Api/RegistrarClient.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

/** Pure protocol classification; accepts purchase mappings as offline evidence, never dispatches. */
final class ResponseParser
{
    /** Codes that refuse the key or the account, whatever was asked. */
    public const ACCOUNT_REFUSALS = [109,110,111,112,113,116,117,118,120];
    /** Codes that refuse any command before it is done. */
    public const REFUSALS = [101,102,103,104,105,106,107,108,109,110,111,112,113,114,116,117,118,119,120];
    public function parse(#[\SensitiveParameter] string $body, RegistrarRequest|PurchaseMapping $request,
        #[\SensitiveParameter] string $key): RegistrarResult
    {
        try {
            if (strlen($body) > CurlTransport::BODY_LIMIT) { return new RegistrarResult(Outcome::Unknown); }
            return $this->decode($body, $request, $key);
        } catch (\Throwable) {
            return new RegistrarResult(Outcome::Unknown);
        }
    }

    private function decode(#[\SensitiveParameter] string $body, RegistrarRequest|PurchaseMapping $request,
        #[\SensitiveParameter] string $key): RegistrarResult
    {
        $data = $this->json($body);
        if (!is_array($data) || ($data['request']['operation'] ?? null) !== $request->command
            || !is_array($data['reply'] ?? null) || !is_string($data['reply']['detail'] ?? null)) {
            return new RegistrarResult(Outcome::Unknown);
        }
        $reply = $data['reply'];
        $code = $reply['code'] ?? null;
        if (is_string($code) && preg_match('/^[1-9][0-9]{2}$/D', $code)) { $code = (int) $code; }
        if (!is_int($code) || $code < 100 || $code > 999) { return new RegistrarResult(Outcome::Unknown); }
        if ($code === 301 || $code === 302) {
            if (!$request instanceof PurchaseMapping || !$this->validSuccess($request, $reply)) {
                return new RegistrarResult(Outcome::Unknown, $code);
            }
            return new RegistrarResult(Outcome::Fallback, $code, $this->sanitize($this->project($request->command, $reply), $key),
                replyState: ReplyState::Decoded);
        }
        if ($code !== 300) {
            // Even a documented refusal cannot erase contradictory purchase/order evidence.
            $financialRead = in_array($request->command, ['listOrders', 'orderDetails', 'getDomainInfo'], true);
            $evidence = array_intersect(['order_amount', 'order_number', 'order_details'], array_keys($reply))
                || ($financialRead && array_key_exists('order', $reply));
            // Only the documented error envelope can prove that a paid order was not placed.
            if (in_array($request->command, ['registerDomain', 'transferDomain', 'renewDomain'], true) && array_diff(array_keys($reply), ['code', 'detail'])) {
                return new RegistrarResult(Outcome::Unknown, $code);
            }
            if ($request->command === 'renewDomain' && $code === 210
                && $reply['detail'] === 'Domain is in restoration period and account has been configured not to process restorations via the API.') {
                return new RegistrarResult(Outcome::Rejected, $code, scope: RejectionScope::Domain, replyState: ReplyState::Decoded);
            }
            $rejected = self::refusal($request->command, $code) && !$evidence;
            // An unclassified list reply provides no usable history, even without order fields.
            $interrupted = ($financialRead && $evidence) || ($request->command === 'listOrders' && !$rejected);
            return new RegistrarResult($rejected ? Outcome::Rejected : Outcome::Unknown, $code, [],
                $rejected ? $this->scope($code) : null, $interrupted ? ReplyState::Interrupted : ReplyState::Decoded, loginRefused: self::loginRefused($request->command, $data));
        }
        if (in_array($request->command, ['checkRegisterAvailability', 'checkTransferAvailability'], true)) {
            $reply = $this->availability($request, $reply);
        }
        if (!$this->validSuccess($request, $reply)) { return new RegistrarResult(Outcome::Unknown, 300); }
        // Associative decoding collapses an empty object and an explicit empty order list.
        if ($request->command === 'listOrders' && $reply['order'] === []
            && !is_array(json_decode($body, false, 24)->reply->order)) { return new RegistrarResult(Outcome::Unknown, 300); }
        if ($request->command === 'listDomains' && $reply['domains'] === []
            && !is_array(json_decode($body, false, 24)->reply->domains)) { return new RegistrarResult(Outcome::Unknown, 300); }
        if ($request instanceof RegistrarRequest && $request->allowMissingExpiry && !is_string($reply['expires'] ?? null)) {
            unset($reply['expires']);
        }
        unset($reply['code'], $reply['detail'], $reply['message']);
        return new RegistrarResult(Outcome::Success, 300, $this->sanitize($this->project($request->command, $reply), $key),
            replyState: ReplyState::Decoded);
    }

    /** What this reply refused about the login, whatever was asked: no key, wrong key, wrong user, sub-account or wrong sandbox account ('key'); or this server's address ('address' and the one it names). */
    public static function loginRefused(string $command, #[\SensitiveParameter] mixed $data): ?string
    {
        if (!is_array($data) || ($data['request']['operation'] ?? null) !== $command) { return null; }
        return match ((string) (is_array($code = $data['reply']['code'] ?? null) ? null : $code)) {
            '109', '110', '111', '112', '116' => 'key',
            '113' => rtrim('address '.filter_var($data['request']['ip'] ?? '', FILTER_VALIDATE_IP)),
            default => null,
        };
    }

    /** Preserve numeric lexemes before JSON's float conversion; amounts remain exact decimal strings. */
    private function json(#[\SensitiveParameter] string $body): array
    {
        if (!json_validate($body, 24)) { throw new \UnexpectedValueException('Invalid registrar JSON.'); }
        $output = '';
        $quoted = false;
        $escaped = false;
        $length = strlen($body);
        for ($index = 0; $index < $length; ++$index) {
            $char = $body[$index];
            if ($quoted) {
                $output .= $char;
                if ($escaped) { $escaped = false; }
                elseif ($char === '\\') { $escaped = true; }
                elseif ($char === '"') { $quoted = false; }
            } elseif ($char === '"') {
                $quoted = true;
                $output .= $char;
            } elseif (str_contains('-0123456789', $char)) {
                $start = $index;
                while ($index < $length && str_contains('-+0123456789.eE', $body[$index])) { ++$index; }
                $output .= '"'.substr($body, $start, $index - $start).'"';
                --$index;
            } else { $output .= $char; }
        }
        return json_decode($output, true, 24, JSON_THROW_ON_ERROR);
    }

    private static function refusal(string $command, int $code): bool
    {
        $specific = match ($command) {
            'getDomainInfo' => [200],
            'checkRegisterAvailability', 'checkTransferAvailability' => [267],
            'registerDomain' => [263,267],
            'transferDomain' => [263,265,266,267],
            'renewDomain' => [263,264],
            default => [],
        };
        return in_array($code, [...self::REFUSALS, ...$specific], true);
    }

    private function scope(int $code): RejectionScope
    {
        if ($code === 119) { return RejectionScope::Funds; }
        if (in_array($code, self::ACCOUNT_REFUSALS, true)) { return RejectionScope::Account; }
        return in_array($code, [200,264,265,266], true) ? RejectionScope::Domain : RejectionScope::Request;
    }

    private function availability(RegistrarRequest $request, array $reply): array
    {
        $requested = explode(',', $request->parameters()['domains']);
        // In a list, a missing or garbled row leaves only its own name unchecked; a one-name reply is the whole answer.
        $list = count($requested) > 1;
        $seen = [];
        foreach (['available', 'unavailable', 'invalid'] as $field) {
            if (!array_key_exists($field, $reply)) { continue; }
            $records = $reply[$field];
            if (!is_array($records)) { throw new \UnexpectedValueException('Invalid availability shape.'); }
            // A single row, however many names were asked, can come wrapped in domain.
            if (array_keys($records) === ['domain'] && is_array($records['domain']) && !array_is_list($records['domain'])) {
                $records = [$records['domain']];
            }
            $kept = [];
            foreach (array_is_list($records) ? $records : [$records] as $record) {
                // Several taken or invalid names are listed as strings. Keep the same identity and duplicate checks.
                if ($list && $request->command === 'checkRegisterAvailability' && $field !== 'available' && is_string($record)) {
                    $record = ['domain' => $record];
                }
                $domain = $record['domain'] ?? null;
                if (is_string($domain)) { $domain = strtolower($domain); }
                if (!is_string($domain) || !in_array($domain, $requested, true) || isset($seen[$domain])) {
                    throw new \UnexpectedValueException('Uncorrelated availability result.');
                }
                $seen[$domain] = true;
                $record['domain'] = $domain;
                // OTE renewal metadata is not an account quote; ignore it by name.
                unset($record['renew']);
                if ($field === 'available') {
                    $premium = $record['premium'] ?? null;
                    $error = !$this->availabilityAmount($record['price'] ?? null) ? 'Invalid availability price.'
                        : ($premium !== null && !in_array($premium, [0,1,'0','1'], true) ? 'Invalid premium evidence.' : null);
                    if ($error !== null && $list) { continue; }
                    if ($error !== null) { throw new \UnexpectedValueException($error); }
                    $record['premium'] = $premium === null ? null : (bool) $premium;
                }
                $kept[] = $record;
            }
            $reply[$field] = $kept;
        }
        if (!$list && count($seen) !== count($requested)) { throw new \UnexpectedValueException('Incomplete availability result.'); }
        return $reply;
    }

    private function validSuccess(RegistrarRequest|PurchaseMapping $request, array $reply): bool
    {
        return match ($request->command) {
            'checkRegisterAvailability', 'checkTransferAvailability' =>
                count(array_intersect(['available', 'unavailable', 'invalid'], array_keys($reply))) > 0
                && $this->collections($reply, ['available', 'unavailable', 'invalid']),
            'getPrices' => $this->prices($reply),
            'getDomainInfo' => is_string($reply['created'] ?? null) && is_string($reply['status'] ?? null)
                && (is_string($reply['expires'] ?? null) || ($request instanceof RegistrarRequest && $request->allowMissingExpiry))
                && $this->flags($reply, $request->allowMissingPrivacy),
            'checkTransferStatus' => is_string($reply['date'] ?? null) && is_string($reply['status'] ?? null) && is_string($reply['message'] ?? null),
            'getAccountBalance' => $this->amount($reply['balance'] ?? null),
            'listDomains' => array_key_exists('domains', $reply) && is_array($reply['pager'] ?? null),
            'listOrders' => isset($reply['order']) && is_array($reply['order']),
            'orderDetails' => $this->identifier($reply['order_number'] ?? null) === $request->parameters()['order_number']
                && isset($reply['order_details']) && is_array($reply['order_details']) && $this->amount($reply['total'] ?? null),
            'registerDomain', 'transferDomain', 'renewDomain' => ($reply['domain'] ?? null) === $request->parameters()['domain']
                && $this->amount($reply['order_amount'] ?? null),
            default => false,
        };
    }

    private function collections(array $reply, array $fields): bool
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $reply) && !is_array($reply[$field])) { return false; }
        }
        return true;
    }

    private function prices(array $reply): bool
    {
        $count = 0;
        foreach ($reply as $tld => $prices) {
            if (in_array($tld, ['code', 'detail', 'message'], true)) { continue; }
            if (!preg_match('/^[a-z]{2,63}(?:\.[a-z]{2,63})*$/D', (string) $tld)) { return false; }
            if ($this->priceRow($prices)) { ++$count; }
        }
        return $count > 0;
    }

    private function priceAmount(mixed $value): bool
    { return $this->amount($value) && preg_match('/[1-9]/', $value) === 1; }

    private function priceRow(mixed $row): bool
    {
        if (!is_array($row)) { return false; }
        foreach (['registration', 'transfer', 'renew'] as $field) {
            if (!$this->priceAmount($row[$field] ?? null)) { return false; }
        }
        return true;
    }

    private function flags(array $reply, bool $allowMissingPrivacy): bool
    {
        foreach (['locked', 'private', 'auto_renew'] as $flag) {
            if ($flag === 'private' && $allowMissingPrivacy && !array_key_exists($flag, $reply)) { continue; }
            if (!in_array($reply[$flag] ?? null, ['Yes', 'No'], true)) { return false; }
        }
        return true;
    }

    private function amount(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(?:[0-9]+(?:\.[0-9]{1,2})?|[1-9][0-9]{0,2}(?:,[0-9]{3})+\.[0-9]{2})$/D', $value) === 1;
    }

    /** Informational availability prices may have long fractions; preserve every digit. */
    private function availabilityAmount(mixed $value): bool
    { return is_string($value) && preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $value) === 1; }

    private function project(string $command, array $reply): array
    {
        $fields = match ($command) {
            'checkRegisterAvailability', 'checkTransferAvailability' => ['available', 'unavailable', 'invalid'],
            'getDomainInfo' => ['created', 'expires', 'status', 'locked', 'private', 'auto_renew', 'traffic_type', 'forward_url', 'forward_type',
                'email_verification_required', 'portfolio', 'nameservers', 'contact_ids'],
            'checkTransferStatus' => ['date', 'status', 'expiration'],
            'getAccountBalance' => ['balance'],
            'listDomains' => ['domains', 'pager'],
            'listOrders' => ['order'],
            'orderDetails' => ['order_number', 'order_date', 'method', 'total', 'order_details'],
            'registerDomain', 'transferDomain', 'renewDomain' => ['domain', 'order_amount'],
            default => [],
        };
        if ($command === 'getPrices') {
            $result = [];
            foreach ($reply as $tld => $prices) {
                // Null is an explicit whole-row quarantine, never a zero or confirmed no-price quote.
                $result[$tld] = $this->priceRow($prices)
                    ? $this->normalize(array_intersect_key($prices, array_flip(['registration', 'transfer', 'renew']))) : null;
            }
            return $result;
        }
        $result = array_intersect_key($reply, array_flip($fields));
        if ($command === 'listDomains') {
            $domains = $result['domains'];
            if ($domains === null) { $domains = []; }
            elseif (is_array($domains) && array_keys($domains) === ['domain']) {
                $domains = $domains['domain'];
                if (isset($domains['domain'])) { $domains = [$domains]; }
            }
            if (!is_array($domains) || !array_is_list($domains)) { throw new \UnexpectedValueException; }
            $result['domains'] = $domains;
        }
        $complete = in_array($command, ['listOrders', 'orderDetails'], true)
            ? !array_diff(array_keys($reply), ['code', 'detail', 'message', ...$fields]) : null;
        $records = [
            'available' => ['domain', 'price', 'premium', 'duration'], 'unavailable' => ['domain'], 'invalid' => ['domain'],
            'nameservers' => ['nameserver', 'position'],
            'contact_ids' => ['registrant', 'administrative', 'technical', 'billing'],
            'domains' => ['domain', 'expires'], 'pager' => ['page', 'pageSize', 'total'],
            'order' => ['order_number', 'order_date', 'method', 'total'],
            'order_details' => ['description', 'years_qty', 'price', 'subtotal', 'status', 'credited_date', 'credited_amount'],
        ];
        // NameSilo wraps the domain's nameservers as {"nameserver": [...]}, bare names in list order on OTE.
        if (is_array($result['nameservers'] ?? null) && array_keys($result['nameservers']) === ['nameserver']) {
            $rows = $result['nameservers']['nameserver']; $rows = is_array($rows) && array_is_list($rows) ? $rows : [$rows];
            $result['nameservers'] = array_map(static fn ($row, int $i) => is_string($row) ? ['nameserver' => $row, 'position' => $i + 1] : $row, $rows, array_keys($rows));
        }
        foreach ($records as $field => $allowed) {
            if (!array_key_exists($field, $result)) { continue; }
            if (!is_array($result[$field])) { throw new \UnexpectedValueException('Invalid registrar collection shape.'); }
            $project = function (mixed $record) use ($allowed, &$complete): ?array {
                if (!is_array($record)) { return $this->unreadable($complete, 'Invalid registrar record shape.'); }
                if ($complete !== null && array_diff(array_keys($record), $allowed)) { $complete = false; }
                return $this->scalarFields(array_intersect_key($record, array_flip($allowed)), $complete, 'Invalid registrar record shape.');
            };
            $result[$field] = array_is_list($result[$field]) ? array_map($project, $result[$field]) : $project($result[$field]);
        }
        foreach (array_diff_key($result, $records) as $value) {
            if (!is_scalar($value) && $value !== null) { throw new \UnexpectedValueException('Invalid registrar field shape.'); }
        }
        if ($command === 'listDomains') { return $result; }
        $result = $this->normalize($result, in_array($command, ['checkRegisterAvailability', 'checkTransferAvailability'], true), $complete);
        return $complete === null ? $result : [...$result, 'history_complete' => $complete];
    }

    private function identifier(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $value)
            ? (string) $value : null;
    }

    private function normalize(array $values, bool $availability = false, ?bool &$complete = null): array
    {
        $amounts = ['registration', 'transfer', 'renew', 'balance', 'price', 'order_amount', 'total', 'subtotal', 'credited_amount'];
        foreach ($values as $field => &$value) {
            if (is_array($value)) { $value = $this->normalize($value, $availability, $complete); continue; }
            if (in_array($field, $amounts, true)) {
                if (!($availability && $field === 'price' ? $this->availabilityAmount($value) : $this->amount($value))) {
                    $value = $this->unreadable($complete, 'Invalid registrar amount.'); continue;
                }
                [$whole, $fraction] = array_pad(explode('.', str_replace(',', '', $value), 2), 2, '');
                $value = (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
            } elseif ($field === 'order_number') {
                $value = $this->identifier($value) ?? $this->unreadable($complete, 'Invalid order identifier.');
            }
        }
        unset($value);
        return $values;
    }

    private function scalarFields(array $record, ?bool &$complete, string $message): array
    {
        foreach ($record as $field => $value) {
            if (!is_scalar($value) && $value !== null) { $record[$field] = $this->unreadable($complete, $message); }
        }
        return $record;
    }

    /** Retain usable history fields and row positions while marking the reply incomplete. */
    private function unreadable(?bool &$complete, string $message): null
    {
        if ($complete === null) { throw new \UnexpectedValueException($message); }
        $complete = false;
        return null;
    }

    /** Drop diagnostics and recursively remove credential variants and URL queries from retained fields. */
    private function sanitize(array $reply, #[\SensitiveParameter] string $key): array
    {
        $tokens = array_unique([$key, rawurlencode($key), urlencode($key), base64_encode($key), htmlspecialchars($key, ENT_QUOTES)]);
        $clean = static fn (string $value): string => preg_replace('~https?://[^\s"<>]+~i', '[redacted-url]',
            str_replace($tokens, '[redacted]', $value));
        $walk = function (array $values) use (&$walk, $clean): array {
            $result = [];
            foreach ($values as $name => $value) {
                if (is_string($name) && preg_match('/^(?:key|api_key|token|secret|auth|detail|message|request|url)$/i', $name)) { continue; }
                $name = is_string($name) ? $clean($name) : $name;
                $sanitized = is_scalar($value) ? $clean((string) $value) : null;
                $result[$name] = is_array($value) ? $walk($value)
                    : ($sanitized !== null && $sanitized !== (string) $value ? $sanitized : $value);
            }
            return $result;
        };
        // Only the domain forwarding destination is data. Keep credentials and every other URL out.
        $target=$reply['forward_url']??null;
        $cleaned=$walk($reply);
        if (is_string($target) && strlen($target)<=2048 && preg_match('~^https?://~i',$target) && filter_var($target,FILTER_VALIDATE_URL)
            && str_replace($tokens,'',$target)===$target) { $cleaned['forward_url']=$target; }
        return $cleaned;
    }
}
