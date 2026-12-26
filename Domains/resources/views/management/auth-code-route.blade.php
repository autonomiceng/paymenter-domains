{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Where the auth code goes. An address with a hyphen stays whole on one line. --}}
@foreach (explode(' ', $section['recipient']) as $word)<span class="domains-whole">{{ $word }}</span> @endforeach
