<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** PostgreSQL builds an index concurrently only outside a transaction. */
    public $withinTransaction = false;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Waits for older transactions, but nothing waits for it.
        DB::statement('SET lock_timeout = 0');
        // An interrupted build leaves an index that is never used.
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS outbox_published_at_index');
        DB::statement('CREATE INDEX CONCURRENTLY outbox_published_at_index ON outbox (published_at) WHERE published_at IS NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS outbox_published_at_index');
    }
};
