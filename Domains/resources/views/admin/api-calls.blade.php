@if ($calls === null || $calls['used'] === 0)
    <p>{{ $calls === null ? "Couldn't read today's API calls." : 'No API calls today.' }}</p>
@else
    <div class="space-y-4">
        @if (($earlier = $calls['used'] - array_sum($calls['commands'])) > 0)
            <p>{{ number_format($earlier) }} earlier calls have no breakdown.</p>
        @endif
        @foreach (['commands' => 'Command', 'consumers' => 'Used by'] as $group => $heading)
            @continue($calls[$group] === [])
            <table class="w-full text-sm">
                <thead class="border-b" style="border-color: var(--line-edge)">
                    <tr><th scope="col" class="py-2 text-start">{{ $heading }}</th><th scope="col" class="py-2 text-end">Calls</th></tr>
                </thead>
                <tbody>
                    @foreach ($calls[$group] as $label => $total)
                        <tr>
                            <td class="py-1">{{ $label }}</td>
                            <td class="py-1 text-end tabular-nums">{{ number_format($total) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    </div>
@endif
