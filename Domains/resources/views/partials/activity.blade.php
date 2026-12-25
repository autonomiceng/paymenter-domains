{{-- What happened to this domain, newest first (Holding\History\DomainHistory). --}}
@if ($domain->history)
<x-domains::customer.section id="history" title="History"><x-domains::history :entries="$domain->history" :shown="5" /></x-domains::customer.section>
@endif
