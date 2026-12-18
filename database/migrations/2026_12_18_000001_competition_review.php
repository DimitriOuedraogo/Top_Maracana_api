<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Validation des Maracanas : états pending_review et failed, suivi des envois et des refus,
 * expiration des brouillons, clé anti-doublon de création, historique des décisions.
 */
return new class extends Migration {
    private const STATUSES = ['draft', 'pending_review', 'registration_open', 'full', 'ongoing', 'finished', 'failed'];
    private const OLD_STATUSES = ['draft', 'registration_open', 'full', 'ongoing', 'finished'];

    public function up(): void
    {
        $this->setStatuses(self::STATUSES);

        Schema::table('competitions', function (Blueprint $table) {
            $table->string('creation_key', 100)->nullable();
            $table->timestamp('draft_touched_at')->nullable();
            $table->timestamp('draft_warning_sent_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedSmallInteger('submissions_count')->default(0);
            $table->unsignedSmallInteger('rejections_count')->default(0);
            $table->string('rejection_reason', 50)->nullable();
            $table->text('rejection_message')->nullable();
            $table->unsignedTinyInteger('rejection_step')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unique(['organizer_id', 'creation_key']);
        });

        Schema::create('competition_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('competition_id')->constrained()->cascadeOnDelete();
            // Null : décision automatique (date de début dépassée)
            $table->foreignUuid('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 20); // approved, rejected, failed
            $table->string('reason', 50)->nullable();
            $table->text('message')->nullable();
            $table->unsignedTinyInteger('step')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['competition_id', 'created_at']);
        });

        // Brouillons existants : 10 jours à partir de la mise en route
        DB::table('competitions')->where('status', 'draft')->update(['draft_touched_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_reviews');

        DB::table('competitions')->whereIn('status', ['pending_review', 'failed'])->update(['status' => 'draft']);

        Schema::table('competitions', function (Blueprint $table) {
            $table->dropUnique(['organizer_id', 'creation_key']);
            $table->dropColumn([
                'creation_key', 'draft_touched_at', 'draft_warning_sent_at', 'submitted_at', 'reviewed_at',
                'submissions_count', 'rejections_count', 'rejection_reason', 'rejection_message',
                'rejection_step', 'rejected_at', 'failed_at',
            ]);
        });

        $this->setStatuses(self::OLD_STATUSES);
    }

    private function setStatuses(array $statuses): void
    {
        $list = "'" . implode("','", $statuses) . "'";

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE competitions DROP CONSTRAINT IF EXISTS competitions_status_check');
            DB::statement("ALTER TABLE competitions ADD CONSTRAINT competitions_status_check CHECK (status IN ($list))");
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE competitions MODIFY COLUMN status ENUM($list) NOT NULL DEFAULT 'draft'");
        }
    }
};
