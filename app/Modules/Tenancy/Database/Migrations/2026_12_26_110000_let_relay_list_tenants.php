<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Commands that repair data must find every tenant. The ids say nothing about them.
        DB::statement('GRANT SELECT (id) ON tenants TO keystone_relay');
        DB::statement('CREATE POLICY relay ON tenants FOR SELECT TO keystone_relay USING (true)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP POLICY relay ON tenants');
        DB::statement('REVOKE SELECT (id) ON tenants FROM keystone_relay');
    }
};
