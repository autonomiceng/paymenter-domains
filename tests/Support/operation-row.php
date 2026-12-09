<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\InvoiceItem;

/**
 * Attributes for a seeded operation row. Seeders name native keys and never the operation's own amount or currency:
 * a billed row takes its issued invoice line, whose price is what the request owes in USD; a row with no line is bare
 * or nonbillable and owes nothing. This is the one test writer of those two columns, so dropping them changes only
 * this function. A case that corrupts them on purpose writes the fault itself after seeding.
 */
function operationRow(array $row, ?InvoiceItem $line = null): array
{
    if ($copied = array_intersect_key($row, ['amount' => true, 'currency' => true])) {
        throw new LogicException('Seed the native invoice line, not the operation copy: '.implode(', ', array_keys($copied)).'.');
    }
    if ($line === null) {
        if (isset($row['invoice_item_id'])) { throw new LogicException('Pass the invoice line the seeded row names.'); }
        return $row + ['amount' => '0.00', 'currency' => 'USD'];
    }
    $keys = ['invoice_id' => (int) $line->invoice_id, 'invoice_item_id' => (int) $line->id];
    foreach ($keys as $key => $id) {
        if (isset($row[$key]) && (int) $row[$key] !== $id) { throw new LogicException('The seeded row names another invoice line.'); }
    }
    return $keys + $row + ['amount' => (string) $line->price, 'currency' => 'USD'];
}
