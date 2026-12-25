@if ($domain->setup['contacts'])
<h2 class="domains-h2">Update your details</h2>
<p>The registry needs a full address and phone number for the domain owner.</p>
<form method="POST" action="{{ $domain->actions['contactsSave'] }}" class="domains-owner-form">
@include('domains::partials.form-key', ['action' => 'recovery'])
@include('domains::partials.contact', ['prefix'=>'contact', 'values'=>$recoveryContact??[], 'limits'=>$recoveryLimits??null, 'stateRequired'=>$recoveryStateRequired??false])
@include('domains::partials.contact-save-account')
<button type="submit" class="domains-btn domains-btn--primary">Save details and continue</button></form>
@elseif ($domain->setup['required'])
@empty($domain->setup['reason'])<h2 class="domains-h2">{{ $domain->setup['defaults'] ? 'Choose your nameservers' : 'Complete your domain setup' }}</h2>@endempty @if ($domain->setup['defaults'])<p>Leave blank to use {{ $domain->setup['defaultNameservers'] }}. You can change them later.</p>@endif
@isset($domain->setup['reason'])<p>{{ $domain->setup['reason'] }}</p>@endisset
<form method="POST" action="{{ $domain->actions['setupSave'] }}" class="domains-owner-form">
@include('domains::partials.form-key', ['action' => 'setup'])
@include('domains::partials.nameservers', ['id' => 'setup-ns', 'max' => $domain->setup['maxNameservers'], 'required' => !$domain->setup['defaults'], 'useOld' => session('domains_failed_form') === $domain->actions['setupSave'], 'hint' => $domain->setup['defaults'] ? '2 to '.$domain->setup['maxNameservers'].' hostnames.' : 'Enter 2 to '.$domain->setup['maxNameservers'].' hostnames, such as ns1.example.com.'.(($domain->setup['asksHost'] ?? false) ? '' : ' Your website or email host can tell you which to use.')])
<button type="submit" class="domains-btn domains-btn--primary">{{ $domain->setup['defaults'] || isset($domain->setup['reason']) ? 'Save nameservers' : 'Save domain setup' }}</button></form>
@else
<p>@include('domains::partials.status-pill', ['pill' => \Paymenter\Extensions\Servers\Domains\Presentation\StatusPill::of('held')]) Your order is on hold. @include('domains::partials.contact-support', ['after' => ' and we’ll sort it out.'])</p>
@endif
