<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
use Illuminate\Support\Facades\DB;

function fixtureBusinessSettings(): \Illuminate\Database\Query\Builder
{ return DB::table('domains_business_choices'); }

/** Privileged fixture setup also permits unreadable saved bytes ($raw), without invoking the staff writer. */
function fixtureBusinessChoice(string $key,mixed $value,bool $raw=false): void
{
    fixtureBusinessSettings()->insertOrIgnore(['id' => 1]);
    fixtureBusinessSettings()->where('id', 1)->update([$key => $raw ? $value : json_encode($value, JSON_THROW_ON_ERROR)]);
}
function fixtureBusinessRaw(string $key): ?string
{ return fixtureBusinessSettings()->where('id', 1)->value($key); }
function fixtureClearBusinessChoice(string $key): void
{ fixtureBusinessSettings()->where('id', 1)->update([$key => null]); }
