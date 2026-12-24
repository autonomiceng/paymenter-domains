{{-- History as a trace: newest work first, the mark and the word are the step's State for customers (customer.trace). --}}
@php
    $values = \Paymenter\Extensions\Servers\Domains\Presentation\CustomerValues::class;
    $all = request()->query('history') === 'all';
    $steps = array_map(function ($step) use ($values, $domain) {
        if (isset($step['event'])) { return $step; }
        $word = $step['state'] ?? $step['status'];
        $note = $step['note'] ?? null;
        $what = implode(' ', array_map(fn ($c) => ucfirst($c[0]).' the '.$c[1].' record for '.ltrim($c[2].'.'.$domain->name, '.').'.', $step['changed'] ?? []));
        // A failed change the customer cannot finish alone says how to get it done.
        if ($note !== null && $word === 'Failed' && !($step['noteComplete'] ?? false)) {
            $help = ($step['retry'] ?? false)
                ? ' Try again. '.view('domains::partials.contact-support', ['before' => 'Still stuck? '])->render()
                : ' '.view('domains::partials.contact-support', ['after' => ' to make this change.'])->render();
            $note = new \Illuminate\Support\HtmlString(e($note).$help);
        }
        return [
            'label' => ($step['url'] ?? null) ? $values::invoice($step['number']) : $step['label'],
            'url' => $step['url'] ?? null, 'invoice' => $step['invoice'] ?? null, 'state' => $values::step($word), 'word' => $word, 'says' => $step['says'] ?? null, 'by' => $step['by'] ?? null, 'what' => $what,
            'reason' => $note, 'date' => $step['date'] ?? null, 'moment' => $step['moment'] ?? false,
        ];
    }, $domain->historySteps());
@endphp
@if ($steps)
<x-domains::customer.section id="history" title="History">
<x-slot:link>@if (count($steps) > 5 && !$all)<a class="domains-a" href="{{ $domain->actions['show'] }}?history=all#history">View all {{ count($steps) }}</a>@endif</x-slot:link>
<x-domains::customer.trace :steps="$all ? $steps : array_slice($steps, 0, 5)" />
</x-domains::customer.section>
@endif
