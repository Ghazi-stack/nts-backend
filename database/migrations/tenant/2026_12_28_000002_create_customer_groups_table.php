<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: Customer Groups, like BigCommerce (Customers > Customer Groups).
 * Additive only: one new table, no existing column or row is changed.
 *
 * A customer still belongs to a group by name (customers.customer_group),
 * as price lists (price_list_assignments.customer_group) and promotions
 * already do, so everything that works today keeps working.
 *
 * Every group name already used by a customer or a price list is added as a
 * group, so nothing disappears from the dropdowns.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if (!$schema->hasTable('customer_groups')) {
            $schema->create('customer_groups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id');
                $table->string('name');
                // "Default group for new customers": storefront sign-ups join it.
                $table->boolean('is_default')->default(false);
                // "Group for guests": shoppers who are not signed in get its pricing.
                $table->boolean('is_group_for_guests')->default(false);
                // all, specific or none (BigCommerce category_access.type)
                $table->string('category_access_type', 20)->default('all');
                $table->json('category_access_ids')->nullable();
                // [{type: all|category|product, method: percent|fixed|price, amount, categoryId, productId, includeSubcategories}]
                $table->json('discount_rules')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'name']);
            });
        }

        $connection = DB::connection('tenant');
        $now = now();
        $names = [];
        foreach ($connection->table('customers')->whereNotNull('customer_group')->where('customer_group', '!=', '')
            ->distinct()->get(['store_id', 'customer_group']) as $row) {
            $names[] = [(int) $row->store_id, trim((string) $row->customer_group)];
        }
        if ($schema->hasTable('price_list_assignments')) {
            foreach ($connection->table('price_list_assignments')->where('customer_group', '!=', '')
                ->distinct()->get(['store_id', 'customer_group']) as $row) {
                $names[] = [(int) $row->store_id, trim((string) $row->customer_group)];
            }
        }

        $seen = [];
        foreach ($names as [$storeId, $name]) {
            $key = $storeId . '|' . mb_strtolower($name);
            if ($storeId < 1 || $name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $connection->table('customer_groups')->insertOrIgnore([
                'store_id'   => $storeId,
                'name'       => mb_substr($name, 0, 255),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('customer_groups');
    }
};
