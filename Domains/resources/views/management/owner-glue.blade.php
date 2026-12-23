{{-- Enom 444f31c child-host layout and copy; MIT, Copyright (c) 2026 Autonomic Engineering. The two glue dialogs: Add glue record, and Glue records for the ones on file.
     A record's Delete is a form of its own, with its confirm step; its button sits in the record's button row. --}}
@php
    $actions = $section['actions'] ?? []; $records = $section['records'] ?? []; $retry = $section['retry'] ?? null; $failed = session('domains_failed_form');
    $tried = static fn (string $action, ?string $host = null) => $retry && $retry['action'] === $action && ($host === null || $retry['values']['host'] === $host);
    $ip = static fn (string $id, string $value, bool $error, string $suffix = '') => ['key' => 'glue.ip', 'id' => $id, 'name' => 'ip', 'label' => 'IP address', 'labelSuffix' => $suffix, 'current' => $value, 'showError' => $error,
        'required' => true, 'limit' => 64, 'options' => null, 'type' => 'text', 'hintId' => $id.'-hint', 'hint' => ($section['ipv4Only'] ?? false) ? 'One public IPv4 address.' : 'One public IPv4 or IPv6 address.'];
    $addOpen = request()->query('edit') === 'glue-add' || $tried('glue_add') || $failed === ($actions['glue_add'] ?? false);
    $editOpen = request()->query('edit') === 'glue' || $retry && !$tried('glue_add') || in_array($failed, array_values(array_diff_key($actions, ['glue_add' => 1])), true);
@endphp
@if ($action !== null && isset($actions['glue_add']))
@component('domains::management.owner-edit', ['id' => 'glue-add', 'title' => 'Add glue record', 'open' => $addOpen, 'cancel' => $show, 'buttons' => true])
<form method="POST" action="{{ $actions['glue_add'] }}" class="domains-owner-form">
@include('domains::partials.form-key', ['action' => 'glue_add'])
<p>Register your own nameservers, like ns1.example.com, with their IP addresses.</p>
@include('domains::management.record-field', ['key' => 'glue.host', 'id' => 'glue-host', 'name' => 'host', 'label' => 'Hostname', 'labelSuffix' => '', 'current' => $tried('glue_add') ? $retry['values']['host'] : '', 'showError' => $tried('glue_add'), 'required' => true, 'limit' => 253, 'options' => null, 'type' => 'text', 'hintId' => 'glue-host-hint', 'hint' => 'Include this domain.'])
@include('domains::management.record-field', $ip('glue-ip', $tried('glue_add') ? $retry['values']['ip'] : '', $tried('glue_add')))
@include('domains::management.edit-buttons', ['open' => $addOpen, 'cancel' => $show, 'label' => 'Add'])
</form>
@endcomponent
@endif
@if ($action === 'glue')
@component('domains::management.owner-edit', ['id' => 'glue', 'title' => 'Glue records', 'open' => $editOpen, 'cancel' => $show, 'buttons' => true])
@isset($actions['glue_add'])<p><a class="domains-a" data-dialog-open href="{{ $show }}?edit=glue-add#edit-glue-add">Add glue record</a></p>@endisset
@foreach ($records as $index => $record)
<div class="domains-glue">
<p class="domains-record-value">{{ $record['host'] }}</p>
@isset($actions['glue_update'])
<form method="POST" action="{{ $actions['glue_update'] }}" class="domains-owner-form">
@include('domains::partials.form-key', ['action' => 'glue_update'])
<input type="hidden" name="host" value="{{ $record['host'] }}">
@include('domains::management.record-field', ['autofocus' => $loop->first] + $ip('glue-'.$index.'-ip', $tried('glue_update', $record['host']) ? $retry['values']['ip'] : $record['ip'], $tried('glue_update', $record['host']), ' for '.$record['host']))
@include('domains::management.edit-buttons', ['open' => $editOpen, 'cancel' => $show, 'label' => 'Save IP address', 'remove' => isset($actions['glue_delete']) ? ['form' => 'form-glue-'.$index, 'label' => 'Delete glue record'] : null])
</form>
@endisset
@isset($actions['glue_delete'])
<form id="form-glue-{{ $index }}" method="POST" action="{{ $actions['glue_delete'] }}" class="domains-owner-form" data-confirm>
@include('domains::partials.form-key', ['action' => 'glue_delete'])
<input type="hidden" name="host" value="{{ $record['host'] }}">
@include('domains::management.owner-confirm', ['id' => 'glue-'.$index, 'open' => $tried('glue_delete', $record['host']) && ($retry['confirm'] ?? false), 'cancel' => $show.'?edit=glue#edit-glue', 'title' => 'Delete glue record?', 'button' => 'Delete',
    'facts' => [['label' => 'Nameserver', 'value' => $record['host']], ['label' => 'IP address', 'value' => $record['ip']]],
    'risk' => 'Domains that use this nameserver can stop resolving.'])
</form>
@endisset
</div>
@endforeach
@endcomponent
@endif
