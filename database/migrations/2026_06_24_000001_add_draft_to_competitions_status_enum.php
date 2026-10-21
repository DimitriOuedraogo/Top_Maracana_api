<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE competitions DROP CONSTRAINT IF EXISTS competitions_status_check");
            DB::statement("ALTER TABLE competitions ADD CONSTRAINT competitions_status_check CHECK (status IN ('draft','registration_open','full','ongoing','finished'))");
            DB::statement("ALTER TABLE competitions ALTER COLUMN status SET DEFAULT 'draft'");
            return;
        }

        DB::statement("ALTER TABLE competitions MODIFY COLUMN status ENUM('draft','registration_open','full','ongoing','finished') NOT NULL DEFAULT 'draft'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE competitions DROP CONSTRAINT IF EXISTS competitions_status_check");
            DB::statement("ALTER TABLE competitions ADD CONSTRAINT competitions_status_check CHECK (status IN ('registration_open','full','ongoing','finished'))");
            DB::statement("ALTER TABLE competitions ALTER COLUMN status SET DEFAULT 'registration_open'");
            return;
        }

        DB::statement("ALTER TABLE competitions MODIFY COLUMN status ENUM('registration_open','full','ongoing','finished') NOT NULL DEFAULT 'registration_open'");
    }
};
