<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;

$ownerDocument = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
};

// Use the rendered form's signed intent and the same session for its next request.
$ownerForm = static function (User $user, string $page, string $action) use ($http, $ownerDocument): array {
    $response = $http->asOwner($user)->get($page)->assertOk();
    $cookieName = config('session.cookie');
    $cookie = $response->getCookie($cookieName);
    expect($cookie !== null, 'Owner page sets a session cookie');
    $http->withCookie($cookieName, $cookie->getValue());

    $query = $ownerDocument($response->getContent());
    $forms = $query->query('//form[@action="'.$action.'"]');
    if ($forms === false || $forms->length === 0) {
        $available = [];
        foreach ($query->query('//form[@action]') as $form) {
            $available[] = parse_url($form->getAttribute('action'), PHP_URL_PATH);
        }
        throw new RuntimeException('Owner form missing for '.$action.'; offered '.implode(', ', array_unique($available)));
    }
    $input = [];
    foreach ($query->query('.//input[@type="hidden"][@name]', $forms->item(0)) as $field) {
        $input[$field->getAttribute('name')] = $field->getAttribute('value');
    }
    expect(isset($input['_request_key']), 'Owner form has a request key');
    return $input;
};
$runNewJobs = static function (int $before) use ($run): void {
    foreach (Queue::pushed(RunOperation::class)->slice($before) as $job) {
        $run($job);
    }
};
