<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;
/** The activation text a new domain product starts with. Staff may edit or clear it; publication never writes it again. */
final class NativeActivationInformation
{
    public const TEXT= <<<'BLADE'
@if ($service->product->settings()->where('key', 'domains_action')->value('value') === 'transfer')
Your domain transfer is in progress. Transfers can take several days. We may ask for the auth code from your current registrar.
@else
Your domain registration is in progress. Registrations usually finish within minutes.
@endif

See the domain status and manage your domain on the [service page]({{ route('services.show', $service) }}).
BLADE;
}
