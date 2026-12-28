@php
    $title = isset($domain->setup['reason']) && !$domain->setup['contacts'] ? 'Enter nameservers' : 'Finish setup';
@endphp
@component('layouts.app', ['title' => $domain->name.' - '.$title, 'sidebar' => true])
@php
    $state = \Paymenter\Extensions\Servers\Domains\Presentation\State::class;
    $contacts = (bool) $domain->setup['contacts'];
    // Nameservers with a default are optional: registration starts without them.
    $optional = !$contacts && (!$domain->setup['required'] || \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::optionalSetup($domain));
    $checking = !$contacts && ($domain->setup['checking'] ?? false);
    $kind = ($domain->order['kind'] ?? null) === 'transfer' ? 'Transfer' : 'Registration';
    // Where the order is: paid, this page's step, then the work it starts and the active domain.
    $order = [
        ...(($domain->order['state'] ?? null) === 'paid' ? [['label' => 'Paid', 'state' => $state::Paid]] : []),
        ['label' => $contacts ? 'Your details' : 'Domain setup', 'state' => $checking ? $state::Checking : ($optional ? null : $state::ActionRequired), 'reason' => $optional && !$checking ? 'Optional.' : null],
        ['label' => $kind, 'reason' => $contacts ? 'Starts when your details are saved.' : ($optional ? null : 'Starts when your setup is saved.')],
        ['label' => 'Active'],
    ];
@endphp
<div class="container mt-14"><div class="domains">
@include('domains::partials.styles')
<x-domains::customer.head :title="$title" :back="[$domain->name, $domain->actions['show']]" :demo="$domain->demo" :test="$domain->testEnvironment" :store="$storeMode ?? false" />
@include('domains::partials.notices', ['fieldKeys' => ['nameservers', 'privacy', 'contact']])
<x-domains::customer.split>
<x-domains::customer.section id="setup" :padded="true">@include('domains::partials.registration-setup')</x-domains::customer.section>
<x-slot:rail><x-domains::customer.section id="order" title="Your order"><x-domains::customer.trace :steps="$order" /></x-domains::customer.section></x-slot:rail>
</x-domains::customer.split>
@include('domains::partials.client-script')
</div></div>
@endcomponent
