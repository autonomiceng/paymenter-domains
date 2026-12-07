<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

function fixtureOrigin(): void
{
    $site = config('app.url');
    Illuminate\Support\Facades\URL::forceRootUrl($site);
    Illuminate\Support\Facades\URL::forceScheme(parse_url($site, PHP_URL_SCHEME));
}
