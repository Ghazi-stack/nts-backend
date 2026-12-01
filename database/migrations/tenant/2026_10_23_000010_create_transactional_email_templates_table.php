<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $schema = Schema::connection('tenant');

        // Validate every existing table before creating anything. This keeps a
        // partially applied migration from making further changes when an
        // existing table is incompatible with the schema this migration owns.
        $this->assertCompatibleTable($schema, 'transactional_email_templates', [
            'id' => ['bigint', false, null],
            'store_id' => ['bigint', false, null],
            'key' => ['string', false, null],
            'name' => ['string', false, null],
            'description' => ['text', true, null],
            'enabled' => ['boolean', false, true],
            'from_name' => ['string', true, null],
            'from_email' => ['string', true, null],
            'reply_to' => ['string', true, null],
            'cc' => ['string', true, null],
            'bcc' => ['string', true, null],
            'subject' => ['string', true, null],
            'body_html' => ['text', true, null],
            'body_text' => ['text', true, null],
            'variables' => ['json', true, null],
            'locale' => ['string', true, null],
            'updated_by' => ['bigint', true, null],
            'created_at' => ['timestamp', true, null],
            'updated_at' => ['timestamp', true, null],
        ], [
            ['store_id'],
            ['key'],
            ['store_id', 'key'],
        ], [['store_id', 'key']]);

        $this->assertCompatibleTable($schema, 'transactional_email_phrases', [
            'id' => ['bigint', false, null],
            'template_id' => ['bigint', false, null],
            'phrase_name' => ['string', false, null],
            'phrase_value' => ['text', true, null],
            'is_system' => ['boolean', false, false],
            'created_at' => ['timestamp', true, null],
            'updated_at' => ['timestamp', true, null],
        ], [
            ['template_id', 'phrase_name'],
        ], [], [[
            'column' => 'template_id',
            'table' => 'transactional_email_templates',
            'referenced_column' => 'id',
            'on_delete' => 'cascade',
        ]]);

        if (!$schema->hasTable('transactional_email_templates')) {
            $schema->create('transactional_email_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('store_id')->index();
                $table->string('key')->index();
                $table->string('name');
                $table->text('description')->nullable();
                $table->boolean('enabled')->default(true);
                $table->string('from_name')->nullable();
                $table->string('from_email')->nullable();
                $table->string('reply_to')->nullable();
                $table->string('cc')->nullable();
                $table->string('bcc')->nullable();
                $table->string('subject')->nullable();
                $table->longText('body_html')->nullable();
                $table->longText('body_text')->nullable();
                $table->json('variables')->nullable();
                $table->string('locale', 12)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['store_id', 'key']);
            });
        }

        if (!$schema->hasTable('transactional_email_phrases')) {
            $schema->create('transactional_email_phrases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('template_id');
                $table->string('phrase_name');
                $table->text('phrase_value')->nullable();
                $table->boolean('is_system')->default(false);
                $table->timestamps();
                $table->foreign('template_id')
                    ->references('id')
                    ->on('transactional_email_templates')
                    ->cascadeOnDelete();
                $table->unique(['template_id', 'phrase_name']);
            });
        }
    }

    /**
     * Refuse to treat a same-named but structurally different table as migrated.
     * Extra columns and indexes are accepted to preserve additive tenant changes.
     */
    private function assertCompatibleTable($schema, string $table, array $columns, array $indexes, array $uniqueIndexes = [], array $foreignKeys = []): void
    {
        if (!$schema->hasTable($table)) {
            return;
        }

        $actualColumns = collect($schema->getColumns($table))->keyBy('name');
        $actualIndexes = collect($schema->getIndexes($table));
        $actualForeignKeys = collect($schema->getForeignKeys($table));
        $differences = [];

        foreach ($columns as $name => [$expectedType, $nullable, $default]) {
            $actual = $actualColumns->get($name);
            if (!$actual) {
                $differences[] = "missing column {$name}";
                continue;
            }

            $actualType = strtolower((string) ($actual['type_name'] ?? $actual['type'] ?? ''));
            if (!$this->typeMatches($expectedType, $actualType)) {
                $differences[] = "column {$name} type is {$actualType}, expected {$expectedType}";
            }
            if ((bool) ($actual['nullable'] ?? false) !== $nullable) {
                $differences[] = "column {$name} nullability differs";
            }
            if (!$this->defaultMatches($default, $actual['default'] ?? null)) {
                $differences[] = "column {$name} default differs";
            }
        }

        $hasPrimaryKey = $actualIndexes->contains(function (array $index) {
            return ($index['primary'] ?? false)
                && array_map('strtolower', $index['columns'] ?? []) === ['id'];
        });
        if (!$hasPrimaryKey) {
            $differences[] = 'missing primary key on (id)';
        }
        if (!($actualColumns->get('id')['auto_increment'] ?? false)) {
            $differences[] = 'id is not an auto-incrementing primary key';
        }

        foreach ($indexes as $expectedColumns) {
            $found = $actualIndexes->contains(function (array $index) use ($expectedColumns) {
                return array_map('strtolower', $index['columns'] ?? []) === array_map('strtolower', $expectedColumns);
            });
            if (!$found) {
                $differences[] = 'missing index on (' . implode(', ', $expectedColumns) . ')';
            }
        }

        foreach ($uniqueIndexes as $expectedColumns) {
            $found = $actualIndexes->contains(function (array $index) use ($expectedColumns) {
                return ($index['unique'] ?? false)
                    && array_map('strtolower', $index['columns'] ?? []) === array_map('strtolower', $expectedColumns);
            });
            if (!$found) {
                $differences[] = 'missing unique index on (' . implode(', ', $expectedColumns) . ')';
            }
        }

        foreach ($foreignKeys as $expected) {
            $found = $actualForeignKeys->contains(function (array $foreignKey) use ($expected) {
                return strtolower(implode(',', $foreignKey['columns'] ?? [])) === $expected['column']
                    && strtolower((string) ($foreignKey['foreign_table'] ?? '')) === $expected['table']
                    && strtolower(implode(',', $foreignKey['foreign_columns'] ?? [])) === $expected['referenced_column']
                    && strtolower((string) ($foreignKey['on_delete'] ?? '')) === $expected['on_delete'];
            });
            if (!$found) {
                $differences[] = "missing or incompatible foreign key on {$expected['column']}";
            }
        }

        if ($differences !== []) {
            throw new \RuntimeException(
                "Cannot reconcile existing {$table}: " . implode('; ', $differences)
            );
        }
    }

    private function typeMatches(string $expected, string $actual): bool
    {
        $actual = strtolower($actual);

        return match ($expected) {
            'bigint' => str_contains($actual, 'bigint') || $actual === 'integer' || $actual === 'int',
            'string' => str_contains($actual, 'varchar') || str_contains($actual, 'character varying') || $actual === 'text',
            'text' => str_contains($actual, 'text') || str_contains($actual, 'clob'),
            'boolean' => str_contains($actual, 'bool') || str_starts_with($actual, 'tinyint') || $actual === 'integer',
            'json' => str_contains($actual, 'json') || $actual === 'text',
            'timestamp' => str_contains($actual, 'timestamp') || str_contains($actual, 'datetime'),
            default => false,
        };
    }

    private function defaultMatches($expected, $actual): bool
    {
        if ($expected === null) {
            return $actual === null || strtoupper(trim((string) $actual, "'\" ")) === 'NULL';
        }

        if (is_bool($expected)) {
            return in_array(strtolower(trim((string) $actual, "'\"() ")), $expected ? ['1', 'true'] : ['0', 'false'], true);
        }

        return (string) $actual === (string) $expected;
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transactional_email_phrases');
        Schema::dropIfExists('transactional_email_templates');
    }
};
