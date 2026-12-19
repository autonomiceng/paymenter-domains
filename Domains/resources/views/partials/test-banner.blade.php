@use('Paymenter\Extensions\Servers\Domains\Support\DemoData')
@if (!empty($test) && (!DemoData::tagView() || !DemoData::testPayments()))
    <div class="domains-testbar" role="note"><x-ri-flask-line class="domains-i" aria-hidden="true" /><span><strong>Test mode:</strong> @if ($test === 'some')Items marked Test use a test system and aren't registered for real.@else nothing here is registered for real.@endif</span></div>
@endif
