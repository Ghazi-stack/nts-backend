<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Static regression tests for the consolidated tenant schema migration.
 *
 * MySQL 8.4 rejected a fresh tenant install with
 *   SQLSTATE[HY000]: 6125 Missing unique key for constraint
 *   'carts_product_id_foreign' in referenced table 'products'
 * because the dump's index section held foreign keys for carts,
 * checkout_form_data and reviews in place of their primary keys, so the
 * constraints ran before products/users had a primary key. These tests read
 * the statements in execution order, so they need no database server.
 */
class ConsolidatedTenantSchemaStructureTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../database/migrations/tenant/2026_10_20_000002_create_consolidated_tenant_schema.php';

    /** Every foreign key the consolidated schema must create, with its delete rule. */
    private const EXPECTED_FOREIGN_KEYS = [
        'carts_product_id_foreign' => ['carts', 'product_id', 'products', 'id', 'CASCADE'],
        'carts_user_id_foreign' => ['carts', 'user_id', 'users', 'id', 'CASCADE'],
        'categories_parent_id_foreign' => ['categories', 'parent_id', 'categories', 'id', 'CASCADE'],
        'checkout_form_data_user_id_foreign' => ['checkout_form_data', 'user_id', 'users', 'id', 'SET NULL'],
        'coupon_usages_coupon_id_foreign' => ['coupon_usages', 'coupon_id', 'coupon_code', 'id', 'CASCADE'],
        'customer_addresses_customer_id_foreign' => ['customer_addresses', 'customer_id', 'customers', 'id', 'CASCADE'],
        'fedex_configurations_shipping_method_id_foreign' => ['fedex_configurations', 'shipping_method_id', 'shipping_methods', 'id', 'CASCADE'],
        'fedex_quote_logs_fedex_configuration_id_foreign' => ['fedex_quote_logs', 'fedex_configuration_id', 'fedex_configurations', 'id', 'CASCADE'],
        'order_timelines_order_id_foreign' => ['order_timelines', 'order_id', 'orders', 'id', 'CASCADE'],
        'product_extra_product_id_foreign' => ['product_extra', 'product_id', 'products', 'id', 'CASCADE'],
        'reviews_product_id_foreign' => ['reviews', 'product_id', 'products', 'id', 'CASCADE'],
        'reviews_user_id_foreign' => ['reviews', 'user_id', 'users', 'id', 'CASCADE'],
    ];

    /** @return list<string> SQL statements in the order the migration runs them. */
    private function statements(): array
    {
        $source = file_get_contents(self::MIGRATION);
        preg_match_all("/base64_decode\\('([^']+)'\\)/", $source, $matches);
        $this->assertNotEmpty($matches[1], 'No schema statements found in the consolidated migration.');

        return array_map(fn ($b64) => base64_decode($b64, true), $matches[1]);
    }

    /** @return array<string, array{table: string, column: string, refTable: string, refColumn: string, onDelete: string, position: int}[]> */
    private function foreignKeys(): array
    {
        $found = [];
        foreach ($this->statements() as $position => $sql) {
            if (!preg_match('/^\s*ALTER TABLE `(\w+)`/', $sql, $table)) {
                continue;
            }
            preg_match_all(
                '/ADD CONSTRAINT `(\w+)` FOREIGN KEY \(`(\w+)`\) REFERENCES `(\w+)` \(`(\w+)`\)(?: ON DELETE (CASCADE|SET NULL|RESTRICT|NO ACTION))?/',
                $sql,
                $constraints,
                PREG_SET_ORDER
            );
            foreach ($constraints as $c) {
                $found[$c[1]][] = [
                    'table' => $table[1],
                    'column' => $c[2],
                    'refTable' => $c[3],
                    'refColumn' => $c[4],
                    'onDelete' => $c[5] ?? 'RESTRICT',
                    'position' => $position,
                ];
            }
        }

        return $found;
    }

    /** @return array<string, int> table => position of its ADD PRIMARY KEY statement */
    private function primaryKeyPositions(): array
    {
        $positions = [];
        foreach ($this->statements() as $position => $sql) {
            if (preg_match('/^\s*ALTER TABLE `(\w+)`.*ADD PRIMARY KEY/s', $sql, $table)) {
                $this->assertArrayNotHasKey($table[1], $positions, "Primary key for {$table[1]} is added twice.");
                $positions[$table[1]] = $position;
            }
        }

        return $positions;
    }

    /** @return array<string, string> table => CREATE TABLE statement */
    private function createdTables(): array
    {
        $tables = [];
        foreach ($this->statements() as $sql) {
            if (preg_match('/^\s*CREATE TABLE `(\w+)`/', $sql, $table)) {
                $tables[$table[1]] = $sql;
            }
        }

        return $tables;
    }

    public function test_every_table_gets_a_primary_key(): void
    {
        $missing = array_diff(array_keys($this->createdTables()), array_keys($this->primaryKeyPositions()));

        $this->assertSame([], array_values($missing), 'Tables without a primary key: ' . implode(', ', $missing));
    }

    public function test_carts_checkout_form_data_and_reviews_have_primary_keys_and_fk_indexes(): void
    {
        $expected = [
            'carts' => ['carts_user_id_foreign' => 'user_id', 'carts_product_id_foreign' => 'product_id'],
            'checkout_form_data' => [
                'checkout_form_data_store_id_foreign' => 'store_id',
                'checkout_form_data_user_id_foreign' => 'user_id',
                'checkout_form_data_session_id_index' => 'session_id',
            ],
            'reviews' => ['reviews_user_id_foreign' => 'user_id', 'reviews_product_id_foreign' => 'product_id'],
        ];

        foreach ($expected as $table => $keys) {
            $indexSql = collect($this->statements())
                ->first(fn ($sql) => preg_match("/^\\s*ALTER TABLE `{$table}`\\s+ADD PRIMARY KEY \\(`id`\\)/", $sql));
            $this->assertNotNull($indexSql, "{$table} has no ADD PRIMARY KEY (`id`) statement.");
            $this->assertStringNotContainsString('FOREIGN KEY', $indexSql, "{$table} index statement must not create foreign keys.");
            foreach ($keys as $name => $column) {
                $this->assertStringContainsString("ADD KEY `{$name}` (`{$column}`)", $indexSql);
            }
        }
    }

    public function test_auto_increment_is_only_added_after_the_primary_key(): void
    {
        $primaryKeys = $this->primaryKeyPositions();
        foreach ($this->statements() as $position => $sql) {
            if (preg_match('/^\s*ALTER TABLE `(\w+)`\s+MODIFY `id` .*AUTO_INCREMENT/s', $sql, $table)) {
                $this->assertArrayHasKey($table[1], $primaryKeys, "{$table[1]}.id is AUTO_INCREMENT without a primary key.");
                $this->assertLessThan($position, $primaryKeys[$table[1]], "{$table[1]}.id is AUTO_INCREMENT before its primary key exists.");
            }
        }
    }

    /** The exact MySQL 8.4 error 6125: a foreign key ran before the referenced primary key existed. */
    public function test_every_foreign_key_runs_after_the_referenced_primary_key_exists(): void
    {
        $tables = $this->createdTables();
        $primaryKeys = $this->primaryKeyPositions();

        foreach ($this->foreignKeys() as $name => $definitions) {
            foreach ($definitions as $fk) {
                $this->assertArrayHasKey($fk['refTable'], $tables, "{$name} references a table the tenant schema does not create.");
                $this->assertSame('id', $fk['refColumn'], "{$name} must reference a primary key column.");
                $this->assertArrayHasKey($fk['refTable'], $primaryKeys, "{$name} references {$fk['refTable']}, which has no primary key.");
                $this->assertLessThan(
                    $fk['position'],
                    $primaryKeys[$fk['refTable']],
                    "{$name} is created before {$fk['refTable']} has a primary key (MySQL error 6125 / 1822)."
                );
                $this->assertArrayHasKey($fk['table'], $primaryKeys);
                $this->assertLessThan($fk['position'], $primaryKeys[$fk['table']], "{$name} is created before {$fk['table']}'s own keys.");
            }
        }
    }

    public function test_no_foreign_key_is_declared_twice(): void
    {
        foreach ($this->foreignKeys() as $name => $definitions) {
            $this->assertCount(1, $definitions, "Foreign key {$name} is declared " . count($definitions) . ' times.');
        }
    }

    public function test_the_complete_foreign_key_set_is_preserved(): void
    {
        $actual = [];
        foreach ($this->foreignKeys() as $name => $definitions) {
            $fk = $definitions[0];
            $actual[$name] = [$fk['table'], $fk['column'], $fk['refTable'], $fk['refColumn'], $fk['onDelete']];
        }
        ksort($actual);
        $expected = self::EXPECTED_FOREIGN_KEYS;
        ksort($expected);

        $this->assertSame($expected, $actual);
    }

    public function test_tables_with_foreign_keys_use_innodb(): void
    {
        $tables = $this->createdTables();
        foreach (self::EXPECTED_FOREIGN_KEYS as $name => [$table, , $refTable]) {
            foreach ([$table, $refTable] as $t) {
                $this->assertMatchesRegularExpression('/ENGINE=InnoDB/', $tables[$t], "{$t} ({$name}) must declare ENGINE=InnoDB.");
            }
        }
    }

    public function test_no_foreign_key_targets_the_central_stores_table(): void
    {
        $this->assertArrayNotHasKey('stores', $this->createdTables());
        foreach ($this->foreignKeys() as $name => $definitions) {
            $this->assertNotSame('stores', $definitions[0]['refTable'], "{$name} must not reference the central stores table.");
        }
    }
}
