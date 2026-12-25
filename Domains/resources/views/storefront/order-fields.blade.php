{{-- MIT, Copyright (c) 2026 Autonomic Engineering. What an order from the search posts, for the large card and the small ones. The years
     come from storefront.term-price's own control when there is a choice, and the script keeps the quoted total in step with it. --}}
@include('domains::partials.form-key', ['keys' => ['order' => $result['key']], 'action' => 'order'])
@if ($replace ?? null)<input type="hidden" name="replace" value="{{ $replace['id'] }}">@endif
<input type="hidden" name="domain" value="{{ $result['domain'] }}">
<input type="hidden" name="action" value="{{ $result['status'] === 'available' ? 'register' : 'transfer' }}">
@if (count($lines) === 1)<input type="hidden" name="term" value="{{ $result['term'] }}">@endif
<input type="hidden" name="quoted_total" value="{{ $lines[$result['term']]['cents'] }}">
