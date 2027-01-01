<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Models;

use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Decrypts and decodes a stored value once per model instead of on every read. The result is kept beside the stored
 * string it came from and returned only while the attribute still holds that same string, so a filled, saved or
 * refreshed attribute is decoded again and a read never returns an older value. Only results a caller cannot change in
 * place are kept: arrays, strings and immutable dates.
 * An encrypted record that holds something else is as unreadable as one that can't be decrypted, and fails the same way.
 */
trait DecodesStoredValuesOnce
{
    /** @var array<string, array{0: string, 1: mixed}> */
    private array $decodedStoredValues = [];

    protected function castAttribute($key, $value)
    {
        if (!is_string($value) || !in_array($this->casts[$key] ?? null, self::KEPT_DECODED_CASTS, true)) {
            return parent::castAttribute($key, $value);
        }
        $kept = $this->decodedStoredValues[$key] ?? null;
        if ($kept !== null && $kept[0] === $value) {
            return $kept[1];
        }
        $decoded = parent::castAttribute($key, $value);
        if ($this->casts[$key] === 'encrypted:array' && $decoded !== null && !is_array($decoded)) { throw new DecryptException('Saved data is not a record.'); }
        $this->decodedStoredValues[$key] = [$value, $decoded];
        return $decoded;
    }

    private const KEPT_DECODED_CASTS = ['array', 'json', 'encrypted', 'encrypted:array', 'encrypted:json', 'immutable_date', 'immutable_datetime'];
}
