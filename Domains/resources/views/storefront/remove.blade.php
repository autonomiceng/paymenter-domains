{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Takes a name in the cart out again. The page's script keeps the search open. --}}
<form method="POST" action="{{ route('domains.domains.remove') }}" data-register-remove>
    @csrf
    <input type="hidden" name="domain" value="{{ $result['domain'] }}">
    <button type="submit" class="domains-tile__remove" aria-label="Remove {{ $result['domain'] }} from the cart">Remove</button>
</form>
