<?php

use App\Modules\Tenancy\Contracts\RowLevelSecurity;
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
        Schema::create('activity_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event');
            $table->string('actor_type');
            $table->string('actor_id');
            $table->string('subject_id');
            $table->jsonb('data');
            $table->timestampTz('occurred_at');

            $table->unique(['tenant_id', 'event_id']);
            $table->index(['tenant_id', 'id']);
        });

        Schema::create('tenant_usage', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->primary()->constrained()->cascadeOnDelete();
            $table->integer('members')->default(0);
            $table->integer('workspaces')->default(0);
            $table->integer('api_clients')->default(0);
        });

        RowLevelSecurity::enable('activity_entries');
        RowLevelSecurity::enable('tenant_usage');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_usage');
        Schema::dropIfExists('activity_entries');
    }
};
