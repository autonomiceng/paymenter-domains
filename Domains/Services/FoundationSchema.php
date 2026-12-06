<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Services;

// Column declarations adapted from Enom d2c55e2.
use Illuminate\Database\Schema\Blueprint;
use Paymenter\Extensions\Servers\Domains\Installation\{Installer, TableSchema};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;

/** Holdings and registrar accounts. */
final class FoundationSchema extends TableSchema
{
    protected static function definitions(): array
    {
        return [
            'domains_domains' => static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('service_id')->unique();
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedBigInteger('server_id');
                $t->string('registrar_key', 32);
                $t->string('account_fingerprint', 64);
                $t->string('domain', 253)->index();
                $t->string('reservation_name', 253)->nullable()->unique();
                $t->string('sld', 63);
                $t->string('tld', 63);
                $t->string('status', 32);
                $t->date('provider_expires_at')->nullable();
                $t->string('provider_order_id', 128)->nullable();
                $t->longText('snapshot')->nullable();
                $t->timestamp('last_synced_at')->nullable();
                $t->string('provider_domain_id', 128)->nullable();
                $t->boolean('billing_managed')->default(true);
                $t->longText('renewal_policy')->nullable();
                $t->longText('observation')->nullable();
                $t->unsignedBigInteger('authority_generation')->default(0);
                $t->unsignedBigInteger('confirmed_revision')->default(0);
                $t->string('price_mode', 32)->default('standard');
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->string('provenance', 32)->nullable();
                $t->index(['server_id', 'id']);
            },
            'domains_accounts' => static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('server_id');
                $t->string('registrar_key', 32);
                $t->string('account_fingerprint', 64);
                $t->string('identity_fingerprint', 64)->unique();
                $t->string('environment', 16);
                $t->longText('stable_identity');
                $t->longText('profile_index_key');
                $t->string('live_site')->nullable();
                $t->boolean('processing_enabled')->default(false);
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->json('catalogue_defaults')->nullable();
                $t->json('balance_observation')->nullable();
                $t->unsignedBigInteger('offer_feed_tried_at')->nullable();
                $t->unsignedBigInteger('offer_feed_succeeded_at')->nullable();
                $t->unsignedBigInteger('offer_feed_failed_at')->nullable();
                $t->string('offer_feed_failure', 64)->nullable();
                $t->json('offer_work')->nullable();
                $t->string('offer_claim', 64)->nullable();
                $t->unsignedBigInteger('offer_lease')->default(0);
                $t->unique(['server_id']);
            },
        ];
    }

    /**
     * Fixtures and commerce install the holding, operation and allocation schemas in one call. The inventories
     * are checked together before any table is created.
     */
    public static function install(): void
    {
        self::requireWhole([...self::tables(), ...OperationSchema::tables()], Installer::recovering());
        parent::install();
        OperationSchema::install();
    }
}
