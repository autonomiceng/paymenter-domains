<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\InvoiceItem;

/**
 * Attributes for a seeded operation row. An operation stores no amount or currency: a billed row names its issued
 * invoice line, whose price is what the request owes in USD; a row with no line is bare or nonbillable.
 */
function operationRow(array $row, ?InvoiceItem $line = null): array
{
    if ($copied = array_intersect_key($row, ['amount' => true, 'currency' => true])) {
        throw new LogicException('Seed the native invoice line; operations store no '.implode(' or ', array_keys($copied)).'.');
    }
    if ($line === null) {
        if (isset($row['invoice_item_id'])) { throw new LogicException('Pass the invoice line the seeded row names.'); }
        return $row;
    }
    $keys = ['invoice_id' => (int) $line->invoice_id, 'invoice_item_id' => (int) $line->id];
    foreach ($keys as $key => $id) {
        if (isset($row[$key]) && (int) $row[$key] !== $id) { throw new LogicException('The seeded row names another invoice line.'); }
    }
    return $keys + $row;
}
