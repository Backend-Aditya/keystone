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
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->timestamps();

            $table->unique(['tenant_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('api_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('oauth_client_id')->unique();
            $table->string('name');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
        });

        RowLevelSecurity::enable('tenants', 'id');
        RowLevelSecurity::enable('memberships');
        RowLevelSecurity::enable('api_clients');

        // Let a principal find its own tenants before one is chosen. Read-only.
        DB::statement(<<<'SQL'
            CREATE POLICY principal_read ON memberships FOR SELECT
            USING (user_id = NULLIF(current_setting('app.user_id', true), '')::bigint)
            SQL);

        DB::statement(<<<'SQL'
            CREATE POLICY principal_read ON api_clients FOR SELECT
            USING (oauth_client_id = NULLIF(current_setting('app.client_id', true), '')::uuid AND revoked_at IS NULL)
            SQL);

        DB::statement(<<<'SQL'
            CREATE POLICY principal_read ON tenants FOR SELECT
            USING (
                id IN (
                    SELECT tenant_id FROM memberships
                    WHERE user_id = NULLIF(current_setting('app.user_id', true), '')::bigint
                )
                OR id IN (
                    SELECT tenant_id FROM api_clients
                    WHERE oauth_client_id = NULLIF(current_setting('app.client_id', true), '')::uuid AND revoked_at IS NULL
                )
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('api_clients');
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('tenants');
    }
};
