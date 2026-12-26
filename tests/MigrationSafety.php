<?php

namespace Tests;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use ReflectionClass;

/**
 * Finds statements in a migration that break the version that is still running, or block a busy table.
 */
final class MigrationSafety
{
    private const string NAME = '"?(?:public"?\."?)?([\w]+)"?';

    /** Each pattern captures the table. */
    private const array UNSAFE = [
        'renames something that the running version uses' => '/^alter table (?:only )?'.self::NAME.' rename /i',
        'changes a type, which rewrites the table' => '/^alter table (?:only )?'.self::NAME.' .*alter column "?\w+"? (?:set data )?type /is',
        'requires a value that the running version does not write' => '/^alter table (?:only )?'.self::NAME.' .*alter column "?\w+"? set not null/is',
        'adds a constraint without NOT VALID' => '/^alter table (?:only )?'.self::NAME.' (?!.*not valid).*add constraint .*(?:check|foreign key)/is',
        'builds an index while writes wait. Use CONCURRENTLY' => '/^(?:create (?:unique )?index (?!concurrently).*? on '.self::NAME.'|alter table (?:only )?"?(\w+)"? .*add (?:constraint "?\w+"? )?(?:unique|primary key) ?\()/is',
    ];

    private const string REMOVES = '/^(?:alter table (?:only )?'.self::NAME.' .*drop column|drop table (?:if exists )?'.self::NAME.')/is';

    /**
     * @return list<string> the problems, or none
     */
    public static function problems(Migration $migration): array
    {
        $statements = DB::usingConnection('pgsql_owner', fn () => array_column(
            DB::connection()->pretend(fn () => $migration->up()),
            'query',
        ));
        $created = [];
        $problems = [];

        foreach ($statements as $sql) {
            $sql = trim($sql);

            if (preg_match('/^create table (?:if not exists )?'.self::NAME.'/i', $sql, $match) === 1) {
                $created[] = $match[1];
            }

            foreach (self::check($sql, $migration) as $problem => $table) {
                if (! in_array($table, $created, true)) {
                    $problems[] = "{$table}: {$problem}";
                }
            }
        }

        return $problems;
    }

    /**
     * @return array<string, string> the table of each problem
     */
    private static function check(string $sql, Migration $migration): array
    {
        $found = [];

        foreach (self::UNSAFE as $problem => $pattern) {
            if (preg_match($pattern, $sql, $match) === 1) {
                $found[$problem] = (string) end($match);
            }
        }

        if (preg_match(self::REMOVES, $sql, $match) === 1 && ! (new ReflectionClass($migration))->hasConstant('UNUSED_SINCE')) {
            $found['removes something. Name the release that stopped using it in the constant UNUSED_SINCE'] = (string) end($match);
        }

        // An existing row gets no value, and neither does one that the running version inserts.
        if (preg_match('/^alter table (?:only )?'.self::NAME.' (.*add column .*)$/is', $sql, $match) === 1) {
            foreach (preg_split('/,\s*(?=add column)/i', $match[2]) ?: [] as $column) {
                if (preg_match('/not null/i', $column) === 1 && preg_match('/ default | generated |serial/i', $column) !== 1) {
                    $found['adds a required column without a default'] = $match[1];
                }
            }
        }

        return $found;
    }
}
