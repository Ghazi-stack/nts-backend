<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store identity: stripe_currency_accounts.store_id becomes the store ID
 * (stores.legacy_store_id) instead of the central primary key stores.id,
 * and its foreign key follows it.
 *
 * - Safe to repeat: the original keys are kept in
 *   stripe_currency_accounts_store_key_backup and the re-key always maps
 *   from that backup, never from already re-keyed values.
 * - The update goes through a temporary offset so the unique
 *   (store_id, currency) index never sees a transient duplicate when the
 *   two ID ranges overlap.
 * - Stops, changing nothing, if any record belongs to a store without a
 *   legacy_store_id.
 *
 * Runs before 2026_12_02_000002 (one record per store currency).
 */
return new class extends Migration
{
    private const TABLE = 'stripe_currency_accounts';
    private const BACKUP = 'stripe_currency_accounts_store_key_backup';
    private const OLD_FK = 'stripe_currency_accounts_store_fk';
    private const NEW_FK = 'stripe_currency_accounts_store_legacy_fk';
    private const OFFSET = 1000000000000;

    public function up(): void
    {
        $central = DB::connection('central');
        $schema = Schema::connection('central');

        if (!$schema->hasTable(self::BACKUP)) {
            $schema->create(self::BACKUP, function (Blueprint $table) {
                $table->unsignedBigInteger('account_row_id')->primary();
                $table->unsignedBigInteger('registry_store_id');
            });
            $central->table(self::BACKUP)->insertUsing(
                ['account_row_id', 'registry_store_id'],
                $central->table(self::TABLE)->select('id', 'store_id')
            );
        }

        $unmapped = $central->table(self::BACKUP . ' as b')
            ->leftJoin('stores as s', 's.id', '=', 'b.registry_store_id')
            ->where(fn ($query) => $query->whereNull('s.id')->orWhereNull('s.legacy_store_id'))
            ->pluck('b.registry_store_id')->unique()->values();
        if ($unmapped->isNotEmpty()) {
            throw new RuntimeException(
                'stripe_currency_accounts has records for stores without a legacy_store_id (stores.id: '
                . $unmapped->implode(', ') . '). Assign their legacy_store_id or remove those records first.'
            );
        }

        // Neither foreign key can hold while rows pass through the offset
        // (the legacy one also exists when this migration is repeated).
        $this->dropForeignKeyTo('id');
        $this->dropForeignKeyTo('legacy_store_id');

        $central->transaction(function () use ($central) {
            $rows = $central->table(self::BACKUP . ' as b')
                ->join('stores as s', 's.id', '=', 'b.registry_store_id')
                ->get(['b.account_row_id', 's.legacy_store_id']);

            foreach ($rows as $row) {
                $central->table(self::TABLE)->where('id', $row->account_row_id)
                    ->update(['store_id' => (int) $row->legacy_store_id + self::OFFSET]);
            }
            $central->table(self::TABLE)->where('store_id', '>=', self::OFFSET)
                ->update(['store_id' => DB::raw('store_id - ' . self::OFFSET)]);
        });

        $schema->table(self::TABLE, function (Blueprint $table) {
            $table->foreign('store_id', self::NEW_FK)
                ->references('legacy_store_id')
                ->on('stores')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $central = DB::connection('central');
        $schema = Schema::connection('central');

        $this->dropForeignKeyTo('legacy_store_id');
        $this->dropForeignKeyTo('id');

        $central->transaction(function () use ($central) {
            $rows = $central->table(self::TABLE . ' as a')
                ->join('stores as s', 's.legacy_store_id', '=', 'a.store_id')
                ->get(['a.id', 's.id as registry_store_id']);

            foreach ($rows as $row) {
                $central->table(self::TABLE)->where('id', $row->id)
                    ->update(['store_id' => (int) $row->registry_store_id + self::OFFSET]);
            }
            $central->table(self::TABLE)->where('store_id', '>=', self::OFFSET)
                ->update(['store_id' => DB::raw('store_id - ' . self::OFFSET)]);
        });

        $schema->table(self::TABLE, function (Blueprint $table) {
            $table->foreign('store_id', self::OLD_FK)
                ->references('id')
                ->on('stores')
                ->cascadeOnDelete();
        });

        $schema->dropIfExists(self::BACKUP);
    }

    /** Foreign keys on stripe_currency_accounts.store_id that reference stores.<column>. */
    private function foreignKeysTo(string $column): array
    {
        return array_values(array_filter(
            Schema::connection('central')->getForeignKeys(self::TABLE),
            fn (array $key) => $key['columns'] === ['store_id']
                && $key['foreign_table'] === 'stores'
                && $key['foreign_columns'] === [$column]
        ));
    }

    private function dropForeignKeyTo(string $column): void
    {
        foreach ($this->foreignKeysTo($column) as $key) {
            Schema::connection('central')->table(self::TABLE, function (Blueprint $table) use ($key) {
                // MySQL keys are dropped by name; SQLite keys have none.
                $table->dropForeign(!empty($key['name']) ? $key['name'] : $key['columns']);
            });
        }
    }
};
