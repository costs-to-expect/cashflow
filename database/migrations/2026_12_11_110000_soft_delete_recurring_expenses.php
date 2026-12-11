<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Disabled" is now a soft delete, so a recurring expense can be restored,
 * and there is no Pause/Resume. The active flag goes.
 *
 * A paused row becomes a disabled (soft-deleted) one. Not every inactive row
 * was paused though: the old scheduler also switched a template off once it
 * had gone past its end date. Those have ended rather than been disabled, so
 * they stay in the active list, where an ended template is shown as ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->softDeletes();
        });

        DB::table('recurring_expenses')
            ->where('active', false)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereColumn('next_run_date', '<=', 'ends_on'))
            ->update(['deleted_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropColumn('active');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->boolean('active')->default(true)->after('next_run_date');
        });

        // Disabled rows go back to paused, and an ended one to what the old
        // scheduler left it as: inactive.
        DB::table('recurring_expenses')
            ->whereNotNull('deleted_at')
            ->orWhere(fn ($query) => $query->whereNotNull('ends_on')->whereColumn('next_run_date', '>', 'ends_on'))
            ->update(['active' => false]);

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
