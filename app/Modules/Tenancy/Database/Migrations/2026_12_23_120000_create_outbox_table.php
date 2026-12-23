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
        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            // No foreign key: the cascade would delete tenant.deleted before it is published.
            $table->uuid('tenant_id')->index();
            $table->string('type');
            $table->jsonb('payload');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('published_at')->nullable();
        });

        DB::statement('CREATE INDEX outbox_unpublished_index ON outbox (id) WHERE published_at IS NULL');

        RowLevelSecurity::enable('outbox');

        // The app only adds events. The relay publishes and prunes them, for every tenant.
        DB::statement('REVOKE UPDATE, DELETE ON outbox FROM keystone_app');
        DB::statement('GRANT SELECT, DELETE, UPDATE (published_at) ON outbox TO keystone_relay');
        DB::statement('CREATE POLICY relay ON outbox TO keystone_relay USING (true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
