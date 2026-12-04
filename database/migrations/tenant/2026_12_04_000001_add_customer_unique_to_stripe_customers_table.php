<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: a Stripe Customer can be linked to only one shopper within one
 * Stripe account context and mode.
 *
 * Safe for existing tenant databases: does nothing when the table is
 * missing or the key already exists, and never deletes or rewrites data.
 * If rows already link one Customer to several shoppers, it stops with the
 * conflicting Customers counted (not named) so they can be reviewed first.
 *
 * Rows recorded with the former account key "platform" are kept unchanged.
 * Checkout no longer reads them (platform contexts are now
 * "platform:legacy" / "platform:sandbox_fallback"); a shopper paying with a
 * card saved on such a Customer restores the link after Stripe confirms the
 * Customer is theirs (StripeCheckoutCustomers::confirmSavedCustomer).
 */
return new class extends Migration
{
    private const INDEX = 'stripe_customers_account_customer_unique';

    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('stripe_customers') || $schema->hasIndex('stripe_customers', self::INDEX)) {
            return;
        }

        $conflicts = DB::connection('tenant')->table('stripe_customers')
            ->select('account_key', 'livemode', 'stripe_customer_id')
            ->groupBy('account_key', 'livemode', 'stripe_customer_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
        if ($conflicts > 0) {
            throw new RuntimeException(
                "stripe_customers: {$conflicts} Stripe Customer(s) are linked to more than one shopper in the same account and mode. "
                . 'Review and remove the wrong links, then run the migration again.'
            );
        }

        $schema->table('stripe_customers', function (Blueprint $table) {
            $table->unique(['account_key', 'livemode', 'stripe_customer_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if ($schema->hasTable('stripe_customers') && $schema->hasIndex('stripe_customers', self::INDEX)) {
            $schema->table('stripe_customers', function (Blueprint $table) {
                $table->dropUnique(self::INDEX);
            });
        }
    }
};
