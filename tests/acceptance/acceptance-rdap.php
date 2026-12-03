<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

$rdapRequests = [];
$rdapTransport = static function (string $url) use ($registrar, &$rdapRequests): array {
    $path = parse_url($url, PHP_URL_PATH);
    $rdapRequests[] = $url;
    $response = match (parse_url($url, PHP_URL_HOST)) {
        'data.iana.org' => ['services' => [[['com'], ['https://rdap.example.com/']]]],
        'rdap.example.com' => [
            'objectClassName' => 'domain', 'ldhName' => basename($path), 'status' => ['active'],
            'events' => [
                ['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z'],
                ['eventAction' => 'expiration', 'eventDate' => $registrar->transferExpiry.'T00:00:00Z'],
            ],
        ],
        default => throw new LogicException('Unconfigured synthetic registry host'),
    };
    return ['status' => 200, 'body' => json_encode($response, JSON_THROW_ON_ERROR)];
};

// Supply the registry HTTP response at the reader's transport boundary.
app()->when(Paymenter\Extensions\Servers\Domains\Services\Rdap::class)
    ->needs('$transport')->give(static fn () => $rdapTransport);
