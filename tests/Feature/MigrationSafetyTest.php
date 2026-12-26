<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\MigrationSafety;

function migration(Closure $up): Migration
{
    return new class($up) extends Migration
    {
        public function __construct(private Closure $change) {}

        public function up(): void
        {
            ($this->change)();
        }
    };
}

it('keeps the running version working', function () {
    // Before these, there was no version to keep running.
    $isNew = fn (string $path): bool => basename($path) > '2026_12_24_100000_add_trace_context_to_outbox_table.php';
    $paths = collect([database_path('migrations'), ...File::glob(app_path('Modules/*/Database/Migrations'))])
        ->flatMap(fn (string $directory) => File::glob("{$directory}/*.php"))
        ->filter($isNew);

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        // Not require_once: the migrator has loaded these already.
        expect(MigrationSafety::problems(require $path))->toBe([], basename($path));
    }
});

it('reports a change that would break it', function (string $problem, Closure $up) {
    expect(MigrationSafety::problems(migration($up)))->toHaveCount(1)
        ->and(MigrationSafety::problems(migration($up))[0])->toStartWith('workspaces: ')->toContain($problem);
})->with([
    'dropped column' => ['removes', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('name'))],
    'dropped table' => ['removes', fn () => Schema::drop('workspaces')],
    'dropped table, if it exists' => ['removes', fn () => Schema::dropIfExists('workspaces')],
    'renamed column' => ['renames', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->renameColumn('name', 'title'))],
    'renamed table' => ['renames', fn () => Schema::rename('workspaces', 'rooms')],
    'changed type' => ['type', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->text('name')->nullable()->change())],
    'required column' => ['without a default', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->string('color'))],
    'required column after an optional one' => ['without a default', fn () => Schema::table('workspaces', function (Blueprint $table) {
        $table->string('icon')->nullable();
        $table->string('color');
    })],
    'column that becomes required' => ['does not write', fn () => DB::statement('ALTER TABLE workspaces ALTER COLUMN name SET NOT NULL')],
    'index' => ['CONCURRENTLY', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->index('name'))],
    'index in SQL' => ['CONCURRENTLY', fn () => DB::statement('CREATE UNIQUE INDEX x ON public.workspaces (name)')],
    'unique constraint' => ['CONCURRENTLY', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->unique('name'))],
    'foreign key' => ['NOT VALID', fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->foreign('id')->references('id')->on('tenants'))],
    'check' => ['NOT VALID', fn () => DB::statement("ALTER TABLE workspaces ADD CONSTRAINT x CHECK (name <> '')")],
]);

it('accepts a change that the running version does not notice', function (Closure $up) {
    expect(MigrationSafety::problems(migration($up)))->toBe([]);
})->with([
    'optional column' => fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->string('color')->nullable()),
    'column with a default' => fn () => Schema::table('workspaces', fn (Blueprint $table) => $table->string('color')->default('red')),
    'index built meanwhile' => fn () => DB::statement('CREATE INDEX CONCURRENTLY x ON workspaces (name)'),
    'constraint checked later' => fn () => DB::statement("ALTER TABLE workspaces ADD CONSTRAINT x CHECK (name <> '') NOT VALID"),
    'new table' => function () {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->foreignUuid('tenant_id')->constrained();
        });
        DB::statement("ALTER TABLE rooms ADD CONSTRAINT x CHECK (name <> '')");
    },
]);

it('accepts a removal that names the release which stopped using it', function () {
    $migration = new class extends Migration
    {
        public const string UNUSED_SINCE = '9214966';

        public function up(): void
        {
            Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('name'));
        }
    };

    expect(MigrationSafety::problems($migration))->toBe([]);
});

it('gives up soon when a migration cannot lock a busy table', function () {
    $directory = storage_path('framework/testing/migrations-'.uniqid());
    File::makeDirectory($directory, recursive: true);
    File::put("{$directory}/2099_01_01_000000_add_color.php", <<<'PHP'
        <?php
        return new class extends Illuminate\Database\Migrations\Migration {
            public function up(): void
            {
                Illuminate\Support\Facades\DB::statement('ALTER TABLE workspaces ADD COLUMN color text');
            }
        };
        PHP);
    // A request that reads the table keeps this lock until its transaction ends.
    DB::select('select 1 from workspaces limit 1');
    $startedAt = microtime(true);

    try {
        expect(fn () => $this->artisan('migrate', ['--database' => 'pgsql_owner', '--path' => $directory, '--realpath' => true, '--force' => true])->run())
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        File::deleteDirectory($directory);
    }

    expect(microtime(true) - $startedAt)->toBeLessThan(10.0)
        ->and(Schema::hasColumn('workspaces', 'color'))->toBeFalse();
});

it('finds old published events through an index', function () {
    expect(DB::connection('pgsql_owner')->scalar("select indisvalid from pg_index where indexrelid = to_regclass('outbox_published_at_index')"))->toBeTrue();
});
