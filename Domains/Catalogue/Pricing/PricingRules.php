<?php
// Adapted from Enom 444f31c Services/Catalogue{,Runtime}.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, Pricing};

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};

final class PricingRules
{
    public const ACCOUNT_REQUIRED = 'Bound Domains account required.';
    public const DEFAULT_INVALID = 'Invalid default pricing rule.';
    public const KEY = SettingsInventory::PRICING_RULE;
    /** Until staff save Default pricing: count card fees, add 8%, then round up to .99. */
    private const NEW_ACCOUNT_DEFAULT = SettingsInventory::BUSINESS[self::KEY]['default'];
    /** Fee snapshot for list reads; locked writers omit it. */
    public function rule(Tld $tld, bool $lock = false, ?array $fee = null): array
    {
        // Locks keep their order: the TLD's account first, then the business-wide rows.
        if ($lock || !Pricing::hasOwn($tld)) { $this->boundServer((int) $tld->server_id, $lock); }
        return Pricing::rule($tld, fee: $fee, lock: $lock);
    }

    /** One default for the whole business. Each account still publishes its own retail table from it. */
    public function defaultRule(bool $lock = false, ?array $fee = null): array
    {
        if ($lock && DB::transactionLevel() === 0) { throw new \LogicException('Rule locks require an outer transaction.'); }
        $setting = BusinessSetting::row(self::KEY, $lock);
        $rule = $setting ? $setting->value : self::NEW_ACCOUNT_DEFAULT;
        if (!is_array($rule)) { throw new \DomainException(self::DEFAULT_INVALID); }
        if (($rule['mode'] ?? null) === 'markup_fee_percent') { $rule['card_fee'] = $fee ?? CardFee::read($lock); }
        return PricingRule::validate($rule);
    }

    /** Default pricing's markup. Fixed prices only cover sales, so the rule for new accounts stands in for them. */
    public function markupRule(): array
    {
        $rule = $this->defaultRule();
        return $rule['mode'] === 'fixed' ? PricingRule::validate([...self::NEW_ACCOUNT_DEFAULT, 'card_fee' => CardFee::read()]) : $rule;
    }

    /** Staff review owns the outer transaction and publishes each TLD separately. */
    public function saveDefaultRuleLocked(array $rule): void
    {
        if (DB::transactionLevel() !== 1) { throw new \LogicException('Outer rule transaction required.'); }
        CatalogueActivation::active(CatalogueActivation::generation());
        BusinessSetting::saveLocked(self::KEY, PricingRule::validate($rule));
        StorefrontCatalogueCache::invalidateAfterCommit();
    }

    private function boundServer(int $id, bool $lock): void
    {
        $query = Server::whereKey($id); if ($lock) { $query->lockForUpdate(); }
        $server = $query->firstOrFail();
        $account = Account::where('server_id', $id); if ($lock) { $account->lockForUpdate(); }
        if ($server->extension !== 'Domains' || !$account->first()) {
            throw new \DomainException(self::ACCOUNT_REQUIRED);
        }
    }
}
