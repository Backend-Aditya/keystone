<?php

use App\Modules\Tenancy\Contracts\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('processed_events', function (Blueprint $table) {
            $table->string('consumer');
            $table->uuid('event_id');
            $table->foreignUuid('tenant_id')->index()->constrained()->cascadeOnDelete();
            $table->timestampTz('processed_at')->index();

            $table->primary(['consumer', 'event_id']);
        });

        RowLevelSecurity::enable('processed_events');

        // Pruning works across tenants.
        DB::statement('GRANT SELECT, DELETE ON processed_events TO keystone_relay');
        DB::statement('CREATE POLICY relay ON processed_events TO keystone_relay USING (true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('processed_events');
    }
};
