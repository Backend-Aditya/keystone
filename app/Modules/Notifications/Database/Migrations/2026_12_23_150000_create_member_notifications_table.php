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
        Schema::create('member_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event');
            $table->jsonb('data');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('occurred_at');

            $table->unique(['tenant_id', 'event_id', 'user_id']);
            $table->index(['tenant_id', 'user_id', 'id']);
            $table->index('user_id');
        });

        RowLevelSecurity::enable('member_notifications');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('member_notifications');
    }
};
