<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;

use Paymenter\Extensions\Servers\Domains\Catalogue\{Projection, SalesSetupDraft, StaffCommands};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\{OfferPublication, OfferReader, OfferTerms};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, State};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

final class SalesSetupReview
{
    public const ANNUAL = ['register:1' => 'Register, 1 year', 'renew:1' => 'Renew, 1 year', 'transfer:1' => 'Transfer, 1 year'];

    public static function blocked(?string $reason, string $account = 'the registrar account'): string
    {
        if (in_array($reason, TldFacts::UNSUPPORTED, true)) {
            return TldFacts::unmet($reason).'.';
        }
        return match ($reason) {
            OfferPublication::ACCOUNT_OFF => 'This registrar account is off. Turn it on in Servers or choose another account.',
            SalesSetupDraft::FRESHNESS_UNREADABLE => 'Check Registrar prices in Domains > Settings.',
            SalesSetupDraft::IDENTITY_UNREADABLE => 'Ask a site admin to check the registrar identity on '.$account.'.',
            SalesSetupDraft::SETTINGS_UNREADABLE => 'Check the saved sales settings for this TLD on '.$account.'.',
            NativeCatalogue::PRODUCT_MAPPING_INVALID, Projection::PLAN_INVALID, Projection::DUPLICATE_PRICE, Projection::PRICE_INVALID =>
                'Ask a site admin to check the checkout product, its plans and their USD prices.',
            StaffCommands::PRICE_MISSING => 'No eligible prices are saved on this account.',
            StaffCommands::PRICE_UNREADABLE => 'The saved prices on this account cannot be read.',
            SalesSetupDraft::TERMS_UNSUPPORTED, OfferTerms::WIDENING_REQUIRED =>
                'This registrar does not offer the requested terms. Check what to sell and the longest term.',
            OfferReader::PRICE_BINDING_CHANGED => 'The saved prices belong to a different registrar account.',
            default => 'The saved TLD settings or prices could not be used. Check the TLD’s settings.',
        };
    }

    public static function priceNote(string $term, ?string $reason, ?string $off): ?string
    {
        return match ($reason) {
            null => null,
            'account_unavailable' => $off ?? TldFacts::CHECK_ACCOUNT,
            'native_price_mismatch' => 'Checkout price differs. '.self::priceRecovery(),
            'native_mapping_unavailable' => 'Ask a site admin to check the checkout product, its plan and its USD price.',
            'staff_stopped' => 'Sales are off',
            'renewal_stopped' => 'Renewals are off',
            'seller_changed' => 'Off for this registrar',
            'staff_term_stopped' => str_starts_with($term, 'register:') ? 'Term is off' : 'Transfers are off',
            'unsupported_facts' => 'Registrar requirements prevent sales',
            'unsupported_term', 'provider_disabled' => 'Registrar does not offer this term',
            'unknown_facts', 'stale_facts' => 'Registrar terms need checking',
            'unknown_price' => 'Cost missing',
            'stale_price' => 'Cost out of date',
            'below_cost' => 'Below cost',
            'cost_limit' => 'Over the cost limit',
            'publication_pending' => 'Prices not published',
            'unpublished_price' => 'Price missing',
            default => 'Check TLD settings',
        };
    }

    private static function priceRecovery(): string
    {
        $options = [];
        if (Staff::can(Review::permission('publish'))) {
            if (Staff::can(Review::permission('remove_override'))) { $options[] = 'Default pricing'; }
            if (Staff::can(Review::permission('override'))) { $options[] = 'Custom pricing'; }
        }
        return $options ? 'Review '.implode(' or ', $options).' to publish the checkout price.'
            : 'Ask staff with pricing access to publish the checkout price.';
    }

    /** Which of the account's two switches keeps this row from selling, in words. */
    public static function accountOff(array $row): ?string
    { return match ($row['account_off']) { null => null, RuntimeReason::SalesOff->value => TldFacts::SALES_OFF, default => 'Registrar requests are off' }; }

    public static function summary(array $rows): array
    {
        $counts = ['selling' => 0, 'checking' => 0, 'paused' => 0, 'sales_off' => 0, 'ready' => 0, 'unchanged' => 0, 'blocked' => 0];
        foreach ($rows as $row) {
            $kind = $row['status'] !== 'ready' ? $row['status'] : match (self::saleState($row)) {
                State::ForSale => 'selling',
                State::Checking => 'checking',
                default => match ($row['account_off']) { null => 'ready', RuntimeReason::SalesOff->value => 'sales_off', default => 'paused' },
            };
            $counts[$kind]++;
        }
        return $counts;
    }
    /** How many TLDs a save writes: every row but the unchanged and the refused. */
    public static function saves(array $rows): int { $c = self::summary($rows); return count($rows) - $c['unchanged'] - $c['blocked']; }

    public static function saleState(array $row): State
    {
        if ($row['status'] === 'blocked') {
            return $row['previous_sales'] === [] ? State::NotForSale : State::ForSale;
        }
        if (self::firstSale($row['prices']) !== null) {
            return State::ForSale;
        }
        foreach (array_diff_key($row['prices'], ['renew:1' => true]) as $price) {
            if (self::waits($price['reason'])) {
                return State::Checking;
            }
        }
        return State::NotForSale;
    }

    /** Only a read of the registrar's terms stands between this term and its sale. */
    public static function waits(?string $reason): bool { return in_array($reason, ['unknown_facts', 'stale_facts'], true); }

    public static function termsCheck(array $row, bool $saved): string
    {
        if (!$saved) { return 'Sales start when the registrar checks pass.'; }
        return ($row['facts_state'] ?? null) === 'stale'
            ? 'The registrar’s terms expired. Sales wait for a new check.'
            : 'Sales wait for the registrar check.';
    }

    public static function firstSale(array $prices): ?string
    {
        foreach ($prices as $term => $price) {
            if ($term !== 'renew:1' && $price['available']) {
                return $term;
            }
        }
        return null;
    }

    public static function termLabel(string $term): string
    {
        return self::ANNUAL[$term] ?? 'Register, '.substr($term, strlen('register:')).' years';
    }

    public static function missingDraft(array $row, array $price): string
    {
        return match (true) {
            $row['reason'] === StaffCommands::PRICE_MISSING => 'No price saved',
            $row['reason'] === StaffCommands::PRICE_UNREADABLE => 'Saved price unreadable',
            ($price['reason'] ?? null) === 'unknown_price' => 'No cost read',
            ($price['reason'] ?? null) === 'provider_disabled' => 'Registrar does not offer this term',
            default => 'No price set',
        };
    }

    /** Only live terms have a current price. Existing domains keep their annual renewal when new sales pause. */
    public static function priceRows(array $row, array $terms, array $previous, bool $revised, bool $costs, bool $result): array
    {
        $items = [];
        foreach ($terms as $term) {
            $price = $row['prices'][$term] ?? [];
            $now = $term === 'renew:1' ? ($row['previous_retail'][$term] ?? null) : ($row['previous_sales'][$term] ?? null);
            $amount = Fact::money($price['after'] ?? null)?->text;
            $was = Fact::money($previous[$term]['after'] ?? null)?->text;
            $notes = [];
            if ($revised && $was !== $amount) { $notes[] = 'Previously proposed '.($was ?? 'no price').'.'; }
            $reason = $price['reason'] ?? null;
            if ($row['status'] === 'blocked') { $notes[] = 'Not sold'; }
            elseif ($amount !== null && !$price['available'] && !($reason === 'account_unavailable' && $row['account_off'])
                && ($result || !self::waits($reason) || self::saleState($row) !== State::Checking)) {
                $notes[] = self::priceNote($term, $reason, self::accountOff($row)) ?? 'Not sold';
            }
            $items[] = [
                'key'=>$term, 'label'=>match ($term) {
                    'register:1'=>'Registration', 'renew:1'=>'Renewal', 'transfer:1'=>'Transfer',
                    default=>substr($term, strlen('register:')).' years',
                },
                'cost'=>$costs ? Fact::money($price['cost'] ?? null)?->text : null,
                'now'=>Fact::money($now)?->text, 'price'=>$amount,
                'missing'=>$amount !== null ? null : (in_array($reason, ['unsupported_term','provider_disabled'], true) ? 'Not offered' : self::missingDraft($row, $price)),
                'profit'=>$costs ? ($price['profit'] ?? null) : null, 'loss'=>$costs && ($price['loss'] ?? false), 'note'=>implode(' ', $notes),
            ];
        }
        return $items;
    }

    /** Compare prices offered at the two reviews of the same draft. A missing cost field can also mean access changed. */
    public static function changes(array $previous, array $current, bool $showCosts): array
    {
        $changes = [];
        foreach ($current as $suffix => $row) {
            $oldPrices = $previous[$suffix]['prices'] ?? [];
            $groups = [];
            foreach (self::ANNUAL + $oldPrices + $row['prices'] as $term => $_) {
                $old = $oldPrices[$term] ?? [];
                $new = $row['prices'][$term] ?? [];
                foreach (['after' => 'proposed price', 'cost' => 'cost'] as $field => $label) {
                    if ($field === 'cost' && (!$showCosts || !array_key_exists('cost', $old) || !array_key_exists('cost', $new))) {
                        continue;
                    }
                    $from = Fact::money($old[$field] ?? null)?->text ?? 'Not set';
                    $to = Fact::money($new[$field] ?? null)?->text ?? 'Not set';
                    if ($from !== $to) {
                        $key = $label.' '.$from.' to '.$to;
                        $groups[$key][] = self::termLabel($term);
                    }
                }
            }
            if ($groups !== []) {
                $changes[$suffix] = $groups;
            }
        }
        return $changes;
    }
}
