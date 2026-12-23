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
        Schema::create('workspaces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug', 63);
            $table->timestamps();

            $table->unique(['tenant_id', 'slug']);
            // Target for composite foreign keys: PostgreSQL checks foreign keys without row-level security.
            $table->unique(['tenant_id', 'id']);
        });

        RowLevelSecurity::enable('workspaces');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workspaces');
    }
};
