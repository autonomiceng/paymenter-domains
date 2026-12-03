<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Services;

// These are the network functions used by the installed RDAP reader.
function dns_get_record(string $host, int $type): array
{
    return [['ip' => '8.8.4.4']];
}

function curl_init(string $url): object
{
    return (object) ['url' => $url];
}

function curl_setopt_array(object $handle, array $options): bool
{
    $handle->options = $options;
    return true;
}

function curl_exec(object $handle): bool
{
    $path = parse_url($handle->url, PHP_URL_PATH);
    $response = match (parse_url($handle->url, PHP_URL_HOST)) {
        'data.iana.org' => ['services' => [[['com'], ['https://rdap.example.com/']]]],
        'rdap.example.com' => [
            'objectClassName' => 'domain', 'ldhName' => basename($path), 'status' => ['active'],
            'events' => [
                ['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z'],
                ['eventAction' => 'expiration', 'eventDate' => $GLOBALS['registrar']->transferExpiry.'T00:00:00Z'],
            ],
        ],
        default => throw new \LogicException('Unconfigured synthetic registry host'),
    };
    $payload = json_encode($response, JSON_THROW_ON_ERROR);
    return ($handle->options[CURLOPT_WRITEFUNCTION])($handle, $payload) === strlen($payload);
}

function curl_errno(object $handle): int
{
    return 0;
}

function curl_getinfo(object $handle, int $option): int
{
    return 200;
}

function curl_close(object $handle): void
{
}
