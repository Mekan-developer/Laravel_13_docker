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
        Schema::create('monitoring_target_states', function (Blueprint $table) {
            $table->string('target_id')->primary();
            $table->uuid('run_id');
            $table->string('state', 16);
            $table->timestampTz('attempted_at', 6);
            $table->string('failure_reason', 32)->nullable();
            $table->jsonb('result')->nullable();
            $table->string('last_known_status', 16)->nullable();
            $table->timestampTz('last_healthy_at', 6)->nullable();
        });

        $connection = Schema::getConnection();

        // SQLite cannot add constraints to an existing table.
        if ($connection->getDriverName() === 'pgsql') {
            $table = $connection->getQueryGrammar()->wrapTable('monitoring_target_states');

            $connection->statement(<<<SQL
                alter table {$table} add constraint monitoring_target_states_execution_check check (
                    (state = 'completed' and result is not null and failure_reason is null)
                    or (state = 'failed' and result is null and failure_reason is not null)
                )
                SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('monitoring_target_states');
    }
};
