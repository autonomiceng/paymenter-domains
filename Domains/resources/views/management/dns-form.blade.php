{{-- MIT, Copyright (c) 2026 Autonomic Engineering. The form for one DNS record, with the question before a delete. --}}
@use('Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord')
@php
    $row = $form['row']; $type = $row['type']; $failed = $form['failed'] ?? null; $errors = (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag($form['errors'] ?? []));
    // Columns of 12 on a wide screen; on a phone the short fields go two to a line.
    $wide = ['CAA' => ['name' => 9, 'flags' => 2, 'tag' => 3, 'value' => 7], 'MX' => ['name' => 4, 'value' => 3, 'priority' => 2], 'TXT' => ['name' => 9, 'value' => 12], 'SRV' => ['service' => 3, 'protocol' => 2, 'name' => 4, 'value' => 6, 'port' => 2, 'priority' => 2, 'weight' => 2]][$type] ?? ['name' => 5, 'value' => 4];
    $first = array_key_first($form['errors'] ?? []) ?? ($form['key'] === null ? array_key_first(DnsRecord::fields($type)) : 'value');
    // The name as a save would read it. A service record has none until its service is typed.
    $typed = DnsRecord::typed($row, $domain->name); $owner = ($typed['service'] ?? null) === '' ? null : DnsRecord::owner($typed);
    $whole = [...match ($owner) { null => ['', ''], '' => [$domain->name, ''], default => [$owner, '.'.$domain->name] }, $domain->name];
    $old = $page->entry($form['key']);
    $editing = $form['key'] !== null;
    $set = $old ? $page::recordSet($old['row']) : ($form['set'] ?? '');
    if ($old && count($page->matches($set)) !== 1) { $set = ''; }
    $deletable = $old && !$page->moving && !$readFailed;
    $hidden = ['key' => $form['key'], 'set' => $set, 'digest' => $form['digest'] ?? $page->digest, 'live' => $form['live'] ?? ($page->saved ? '0' : '1')];
@endphp
<div id="record" data-dns-record>
<form method="POST" action="{{ $here }}" class="domains-dns-form" novalidate>
@include('domains::partials.form-key', ['action' => 'dns'])
@foreach ($hidden + ['shown' => $type] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
<h2>{{ $editing ? 'Edit record' : 'Add record' }}</h2>
@if ($conflict)
<p data-dns-comparison class="domains-error domains-wrap" role="alert">
@if (!$set)This record changed. Copy your edit and reload the page.
@elseif (!$matches)This record is gone. Copy your edit and add a new record.
@elseif (!$currentRecord)Several records match. Copy your edit and choose a record again.
@else This record changed. Your edit wasn’t saved. <span class="domains-sub">Current value: {{ implode(' · ', array_filter($page::value($currentRecord['row']), 'is_string')) }}</span>
@endif
</p>
@elseif ($editing)
<p data-dns-comparison class="domains-wrap domains-hint" hidden></p>
@endif
@if ($failed)<p class="domains-error" role="alert">{{ ['unsent' => 'Your edit wasn’t sent. Try again', 'unconfirmed' => 'We couldn’t confirm this change. Select Cancel to check the record', 'save left' => 'The old record was deleted, but this one wasn’t saved. Save it again', 'delete left' => 'The new record was saved, but this old one wasn’t deleted. Delete it'][$failed] ?? 'The registrar didn’t '.$failed.' this record. Try again' }}@include('domains::partials.contact-support', ['before' => ', or ', 'supportLabel' => 'open a ticket']).</p>@endif
@isset($form['said'])<p class="domains-error" role="alert">{{ $form['said'] }}</p>@endisset
<div class="domains-dns-grid">
@include('domains::management.record-field', ['key' => 'type', 'id' => 'record-type', 'name' => 'record[type]', 'label' => 'Type', 'current' => $type, 'options' => $page->types($currentRecord['key'] ?? $form['key']), 'width' => 3])
@foreach (DnsRecord::fields($type) as $field => [$label, $help])
@include('domains::management.record-field', ['key' => $field, 'id' => 'record-'.$field, 'name' => 'record['.$field.']', 'label' => $label, 'current' => $row[$field], 'options' => $field === 'protocol' ? ['tcp' => 'TCP', 'udp' => 'UDP'] : (DnsRecord::CHOICES[$field] ?? null),
    'type' => 'text', 'limit' => $field === 'value' ? 2048 : 253, 'autofocus' => $field === $first, 'hint' => isset($form['errors'][$field]) ? null : $help, 'hintId' => $field === 'name' ? 'record-name-line' : ($help && ($type === 'CAA' || !isset($form['errors'][$field])) ? 'record-'.$field.'-hint' : null), 'named' => $field === 'name' ? $whole : null, 'width' => $wide[$field], 'tags' => $type === 'CAA' && $field === 'value' ? ['issue' => $help, 'iodef' => DnsRecord::fields('CAA', 'iodef')['value'][1]] : null, 'tag' => ($row['tag'] ?? '') === 'iodef' ? 'iodef' : 'issue',
    'grow' => $type === 'TXT' && $field === 'value', 'numeric' => $number = in_array($field, ['port', 'priority', 'weight'], true), 'third' => $number && $type === 'SRV', 'half' => in_array($type, ['SRV', 'CAA'], true) && !in_array($field, ['name', 'value'], true)])
@endforeach
</div>
<div class="domains-buttons">
@if ($deletable)<a class="domains-btn domains-btn--secondary domains-btn--sm domains-dns-delete" href="{{ $here }}?edit={{ $old['key'] }}&amp;delete=1#delete-record" data-dialog-open>Delete</a>@endif
<a class="domains-btn domains-btn--secondary domains-btn--sm" href="{{ $here }}">Cancel</a>
{{-- Nobody knows during a nameserver change whether a saved record would go live, so the form offers no Save and no Delete. --}}
@unless ($page->moving)
@if ($readFailed && $saved)
<button type="submit" class="domains-btn domains-btn--primary domains-btn--sm" name="do" value="check">Check records</button>
@elseif ($currentRecord && $page->editable)
<button type="submit" class="domains-btn domains-btn--primary domains-btn--sm" name="replace" value="{{ $currentRecord['key'] }}">Replace current record</button>
@elseif (!$conflict)
<button type="submit" class="domains-btn domains-btn--primary domains-btn--sm">{{ $page->saved ? 'Save for later' : 'Save' }}</button>
@endif
@endunless
</div>
</form>
@if ($deletable)
<dialog class="domains-confirm" id="delete-record" aria-labelledby="delete-record-title" @if ($form['delete'] ?? false) open @endif>
<form method="POST" action="{{ $here }}">
@include('domains::partials.form-key', ['action' => 'dns'])
@foreach ($hidden + ['do' => 'delete'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
<h3 id="delete-record-title" class="domains-h3">{{ $page::question($old['row'], $domain->name) }}</h3>
@if ($old['row']['type'] === 'CAA')<p>{{ $page::value($old['row'])[0] }}</p>
@elseif (!$page->saved)<p>Your website or email may stop working.</p>@endif
<div class="domains-buttons">
@if ($form['delete'] ?? false)<a class="domains-btn domains-btn--secondary" href="{{ $here }}?edit={{ $old['key'] }}">Cancel</a>@else<button type="button" class="domains-btn domains-btn--secondary" data-dialog-close autofocus>Cancel</button>@endif
<button type="submit" class="domains-btn domains-btn--danger">Delete</button>
</div>
</form>
</dialog>
@endif
</div>
