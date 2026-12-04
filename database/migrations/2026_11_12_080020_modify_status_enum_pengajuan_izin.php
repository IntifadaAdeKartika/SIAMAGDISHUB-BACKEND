<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EXISTING_STATUSES = ['pending', 'approved', 'rejected'];

    private const ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    public function up(): void
    {
        $this->replaceStatusConstraint(self::ALLOWED_STATUSES);
    }

    public function down(): void
    {
        if (DB::table('pengajuan_izin')->whereNotIn('status', self::EXISTING_STATUSES)->exists()) {
            throw new RuntimeException(
                'Cannot roll back izin status while statuses outside pending, approved, and rejected are in use.',
            );
        }

        $this->replaceStatusConstraint(self::EXISTING_STATUSES);
    }

    /**
     * @param  list<string>  $statuses
     */
    private function replaceStatusConstraint(array $statuses): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            $this->dropKnownStatusConstraints();

            $values = implode(', ', array_map(
                fn (string $status): string => DB::connection()->getPdo()->quote($status),
                $statuses,
            ));

            DB::statement("
                ALTER TABLE pengajuan_izin
                ADD CONSTRAINT pengajuan_izin_status_check
                CHECK (status IN ({$values}))
            ");

            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('pengajuan_izin', function (Blueprint $table) use ($statuses): void {
                $table->enum('status', $statuses)
                    ->default('pending')
                    ->change();
            });

            return;
        }

        throw new RuntimeException("Unsupported database driver for izin status migration: {$driver}");
    }

    private function dropKnownStatusConstraints(): void
    {
        $constraints = DB::select("
            SELECT constraint_record.conname, pg_get_constraintdef(constraint_record.oid) AS definition
            FROM pg_constraint AS constraint_record
            JOIN pg_class AS table_record
                ON table_record.oid = constraint_record.conrelid
            JOIN pg_namespace AS schema_record
                ON schema_record.oid = table_record.relnamespace
            JOIN pg_attribute AS column_record
                ON column_record.attrelid = table_record.oid
            WHERE schema_record.nspname = current_schema()
                AND table_record.relname = ?
                AND constraint_record.contype = 'c'
                AND column_record.attname = 'status'
                AND column_record.attisdropped = false
                AND constraint_record.conkey = ARRAY[column_record.attnum]::smallint[]
        ", ['pengajuan_izin']);

        $knownValueSets = [
            self::EXISTING_STATUSES,
            self::ALLOWED_STATUSES,
        ];
        $matchingConstraints = array_values(array_filter(
            $constraints,
            fn (object $constraint): bool => $this->isKnownStatusConstraint(
                (string) $constraint->definition,
                $knownValueSets,
            ),
        ));

        if ($matchingConstraints === []) {
            throw new RuntimeException(
                'Could not identify the existing izin status CHECK constraint from PostgreSQL metadata.',
            );
        }

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable('pengajuan_izin');

        foreach ($matchingConstraints as $constraint) {
            $name = $grammar->wrap((string) $constraint->conname);

            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
        }
    }

    /**
     * @param  list<string>  $definition
     * @param  list<list<string>>  $knownValueSets
     */
    private function isKnownStatusConstraint(string $definition, array $knownValueSets): bool
    {
        if (
            ! preg_match('/\bstatus\b/i', $definition)
            || ! preg_match('/\b(?:ANY|IN)\b/i', $definition)
            || ! preg_match_all("/'((?:[^']|'')*)'/", $definition, $matches)
        ) {
            return false;
        }

        $values = $matches[1];

        if (count($values) !== count(array_unique($values))) {
            return false;
        }

        sort($values);

        foreach ($knownValueSets as $knownValues) {
            sort($knownValues);

            if ($values === $knownValues) {
                return true;
            }
        }

        return false;
    }
};
