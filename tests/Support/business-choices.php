<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\BusinessSetting;

function fixtureBusinessSettings(): \Illuminate\Database\Query\Builder
{ return DB::table('settings')->where('settingable_type', BusinessSetting::class)->where('settingable_id', 0); }

/** Privileged fixture setup also permits damaged retained values, without invoking the staff writer. */
function fixtureBusinessChoice(string $key,mixed $value,string $type='array',bool $encrypted=false): void
{
    fixtureBusinessSettings()->updateOrInsert(['key' => $key, 'settingable_type' => BusinessSetting::class, 'settingable_id' => 0],
        ['type' => $type, 'encrypted' => $encrypted, 'value' => $type==='array'&&!$encrypted ? json_encode($value, JSON_THROW_ON_ERROR) : $value]);
}
function fixtureBusinessRaw(string $key): ?array
{ $row = fixtureBusinessSettings()->where('key', $key)->first(['type','encrypted','value']); return $row === null ? null : (array) $row; }
function fixtureClearBusinessChoice(string $key): void
{ fixtureBusinessSettings()->where('key', $key)->delete(); }
