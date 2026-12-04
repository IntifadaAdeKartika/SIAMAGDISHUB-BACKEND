<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PENDING_STATUSES = ['aktif', 'selesai', 'keluar', 'menunggu', 'pending'];

    private const CURRENT_STATUSES = ['aktif', 'selesai', 'keluar', 'pending'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->replaceStatusConstraint(self::PENDING_STATUSES);

        DB::table('peserta_magang')
            ->where('status_peserta', 'menunggu')
            ->update(['status_peserta' => 'pending']);

        $this->replaceStatusConstraint(self::CURRENT_STATUSES);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // A pending value may have existed before this migration or come from "menunggu".
        // Keep both values allowed instead of guessing and rewriting historical statuses.
        $this->replaceStatusConstraint(self::PENDING_STATUSES);
    }

    /**
     * @param  list<string>  $statuses
     */
    private function replaceStatusConstraint(array $statuses): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('
                ALTER TABLE peserta_magang
                DROP CONSTRAINT IF EXISTS peserta_magang_status_peserta_check
            ');

            $values = implode(', ', array_map(
                fn (string $status): string => DB::connection()->getPdo()->quote($status),
                $statuses,
            ));

            DB::statement("
                ALTER TABLE peserta_magang
                ADD CONSTRAINT peserta_magang_status_peserta_check
                CHECK (status_peserta IN ({$values}))
            ");

            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('peserta_magang', function (Blueprint $table) use ($statuses): void {
                $table->enum('status_peserta', $statuses)
                    ->default('aktif')
                    ->change();
            });

            return;
        }

        throw new RuntimeException("Unsupported database driver for participant status migration: {$driver}");
    }
};
