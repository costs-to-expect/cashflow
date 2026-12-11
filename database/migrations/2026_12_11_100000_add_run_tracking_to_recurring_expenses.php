<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Posting a recurring occurrence is now resumable: a run is claimed before
 * anything is posted, and each allocation's item (and its categorisation) is
 * recorded the moment it exists, so a retry only does what's still missing.
 * That needs somewhere to keep the per-allocation state, which replaces the
 * created_item_ids JSON a run used to be written with once everything had
 * already posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_expense_runs', function (Blueprint $table) {
            $table->timestamp('completed_at')->nullable()->after('run_date');
        });

        Schema::create('recurring_expense_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_expense_run_id')->constrained()->cascadeOnDelete();
            $table->string('resource_id');
            $table->string('api_item_id')->nullable();
            // The API's own id for the item's category assignment, kept so a retry
            // after the category went through but the subcategory didn't doesn't
            // assign the category a second time.
            $table->string('api_item_category_id')->nullable();
            $table->timestamp('categorised_at')->nullable();
            $table->timestamps();

            $table->unique(['recurring_expense_run_id', 'resource_id'], 'run_items_run_resource_unique');
        });

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->string('last_error', 500)->nullable()->after('next_run_date');
            $table->timestamp('last_failed_at')->nullable()->after('last_error');
        });

        $this->backfillRuns();

        Schema::table('recurring_expense_runs', function (Blueprint $table) {
            $table->dropColumn('created_item_ids');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_expense_runs', function (Blueprint $table) {
            // Nullable, a JSON column can't take a default on every database.
            $table->json('created_item_ids')->nullable()->after('run_date');
        });

        $this->restoreCreatedItemIds();

        Schema::table('recurring_expenses', function (Blueprint $table) {
            $table->dropColumn(['last_error', 'last_failed_at']);
        });

        Schema::dropIfExists('recurring_expense_run_items');

        Schema::table('recurring_expense_runs', function (Blueprint $table) {
            $table->dropColumn('completed_at');
        });
    }

    /**
     * A run was only ever written once every allocation had posted, so each
     * existing one is complete, and its items were categorised then too.
     */
    private function backfillRuns(): void
    {
        DB::table('recurring_expense_runs')->orderBy('id')->each(function (object $run) {
            DB::table('recurring_expense_runs')->where('id', $run->id)->update(['completed_at' => $run->created_at]);

            foreach ((array) json_decode((string) $run->created_item_ids, true) as $resourceId => $itemId) {
                DB::table('recurring_expense_run_items')->insert([
                    'recurring_expense_run_id' => $run->id,
                    'resource_id' => (string) $resourceId,
                    'api_item_id' => (string) $itemId,
                    'categorised_at' => $run->created_at,
                    'created_at' => $run->created_at,
                    'updated_at' => $run->created_at,
                ]);
            }
        });
    }

    private function restoreCreatedItemIds(): void
    {
        DB::table('recurring_expense_runs')->orderBy('id')->each(function (object $run) {
            $items = DB::table('recurring_expense_run_items')
                ->where('recurring_expense_run_id', $run->id)
                ->whereNotNull('api_item_id')
                ->pluck('api_item_id', 'resource_id')
                ->all();

            DB::table('recurring_expense_runs')->where('id', $run->id)->update([
                'created_item_ids' => json_encode((object) $items),
            ]);
        });
    }
};
