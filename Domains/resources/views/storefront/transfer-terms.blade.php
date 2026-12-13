@use('Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay')
{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<dl class="domains-term-rows">
    <div><dt>Years</dt><dd>{{ \Paymenter\Extensions\Servers\Domains\Presentation\TermChoice::years((int) $result['term']) }}</dd></div>
    <div><dt>Total</dt><dd class="domains-result__price"><strong>{{ $result['price'] }}</strong></dd></div>
    <div><dt>Annual renewal</dt><dd>{{ MoneyDisplay::perYear($result['renew']) }}</dd></div>
</dl>
