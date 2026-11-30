{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
@php
    use Paymenter\Extensions\Servers\Domains\Presentation\{Reader, State, TransferWay};
    $way = TransferWay::of($row);
@endphp
@if ($way === TransferWay::Online)
    {{ $row['transfer'] }}
@elseif ($way === TransferWay::ByRequest)
    @if (($linkToTransfer ?? false) && \Illuminate\Support\Facades\Route::has('domains.domains.transfer'))
        <a class="domains-a" href="{{ route('domains.domains.transfer', ['tld' => $row['tld']]) }}">By request</a>
    @else
        By request
    @endif
@else
    <span data-not-for-sale>{{ \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value::state(State::NotForSale, Reader::Customer, TransferWay::refusal($row['tld'])) }}</span>
@endif
