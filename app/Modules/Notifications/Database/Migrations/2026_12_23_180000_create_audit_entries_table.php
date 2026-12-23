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
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // No foreign key: the log must remain after the tenant is deleted.
            $table->uuid('tenant_id');
            $table->unsignedBigInteger('sequence');
            $table->uuid('event_id');
            $table->string('event');
            $table->string('actor_type');
            $table->string('actor_id');
            $table->string('subject_id');
            $table->jsonb('data');
            $table->timestampTz('occurred_at', 6);
            $table->char('previous_hash', 64);
            $table->char('hash', 64);

            $table->unique(['tenant_id', 'sequence']);
            $table->unique(['tenant_id', 'event_id']);
            $table->index(['tenant_id', 'id']);
        });

        RowLevelSecurity::enable('audit_entries');

        // The app only adds entries. The relay role may list the tenants that have a log, to verify them all.
        DB::statement('REVOKE UPDATE, DELETE ON audit_entries FROM keystone_app');
        DB::statement('GRANT SELECT (tenant_id) ON audit_entries TO keystone_relay');
        DB::statement('CREATE POLICY relay ON audit_entries FOR SELECT TO keystone_relay USING (true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
    }
};
