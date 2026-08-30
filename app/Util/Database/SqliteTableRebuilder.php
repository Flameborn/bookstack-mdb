<?php

namespace BookStack\Util\Database;

use Illuminate\Support\Facades\DB;

/**
 * Helper for migrations which need to make a schema change that SQLite cannot
 * perform in-place, such as dropping a primary key column, or changing which
 * columns make up a table's primary key.
 *
 * SQLite's own recommended approach for these is to build a new table with the
 * desired shape, copy the data across, then swap the tables over. This performs
 * that swap while carrying over the existing column definitions and indexes, so
 * that callers only need to describe what's actually changing.
 */
class SqliteTableRebuilder
{
    /**
     * Rebuild the given table so that its primary key is made up of the given
     * columns, optionally dropping columns as part of the same rebuild.
     *
     * Note that AUTOINCREMENT is not carried over, since SQLite only permits it
     * on a single-column INTEGER primary key, which is never the case for the
     * composite primary keys this is used for.
     *
     * @param string[] $primaryKeyColumns
     * @param string[] $dropColumns
     */
    public static function changePrimaryKey(string $table, array $primaryKeyColumns, array $dropColumns = []): void
    {
        static::rebuild($table, $dropColumns, function (array $definitions) use ($primaryKeyColumns) {
            $definitions[] = 'primary key (' . implode(', ', array_map(static::quote(...), $primaryKeyColumns)) . ')';
            return $definitions;
        });
    }

    /**
     * Rebuild the given table, dropping any existing primary key and replacing it
     * with a new auto-incrementing column of the given name.
     *
     * @param string[] $dropColumns
     */
    public static function addAutoIncrementPrimaryKey(string $table, string $column, array $dropColumns = []): void
    {
        static::rebuild($table, $dropColumns, function (array $definitions) use ($column) {
            array_unshift($definitions, static::quote($column) . ' integer primary key autoincrement not null');
            return $definitions;
        }, [$column]);
    }

    /**
     * Perform the table rebuild, carrying over the existing columns (minus those
     * dropped) and any indexes which don't cover a dropped column.
     *
     * @param string[]                        $dropColumns
     * @param callable(string[]): string[]    $definitionCallback
     * @param string[]                        $skipColumns Existing columns to leave out of the copy
     */
    protected static function rebuild(string $table, array $dropColumns, callable $definitionCallback, array $skipColumns = []): void
    {
        $prefix = DB::getTablePrefix();
        $tableName = $prefix . $table;
        $tempName = $tableName . '__rebuild';

        $excluded = array_map('strtolower', array_merge($dropColumns, $skipColumns));
        $columns = DB::select('select * from pragma_table_info(?)', [$tableName]);
        $indexes = static::getIndexesToCarryOver($tableName, array_map('strtolower', $dropColumns));

        $definitions = [];
        $keptColumns = [];
        foreach ($columns as $column) {
            if (in_array(strtolower($column->name), $excluded)) {
                continue;
            }

            $keptColumns[] = $column->name;
            $definition = static::quote($column->name) . ' ' . $column->type;
            if ($column->notnull) {
                $definition .= ' not null';
            }
            if (!is_null($column->dflt_value)) {
                $definition .= ' default ' . $column->dflt_value;
            }
            $definitions[] = $definition;
        }

        $definitions = $definitionCallback($definitions);
        $columnList = implode(', ', array_map(static::quote(...), $keptColumns));

        DB::statement('drop table if exists ' . static::quote($tempName));
        DB::statement('create table ' . static::quote($tempName) . ' (' . implode(', ', $definitions) . ')');
        DB::statement('insert into ' . static::quote($tempName) . " ({$columnList}) select {$columnList} from " . static::quote($tableName));
        DB::statement('drop table ' . static::quote($tableName));
        DB::statement('alter table ' . static::quote($tempName) . ' rename to ' . static::quote($tableName));

        foreach ($indexes as $indexSql) {
            DB::statement($indexSql);
        }
    }

    /**
     * Get the "create index" statements for the table's existing indexes, excluding
     * any which cover a column that's about to be dropped, and excluding SQLite's own
     * auto-indexes (which have no SQL of their own and are re-created for us).
     *
     * @param string[] $droppedColumns
     *
     * @return string[]
     */
    protected static function getIndexesToCarryOver(string $tableName, array $droppedColumns): array
    {
        $indexes = DB::select(
            "select name, sql from sqlite_master where type = 'index' and tbl_name = ? and sql is not null",
            [$tableName]
        );

        $statements = [];
        foreach ($indexes as $index) {
            $indexColumns = DB::select('select * from pragma_index_info(?)', [$index->name]);
            $coversDropped = false;
            foreach ($indexColumns as $indexColumn) {
                if (in_array(strtolower($indexColumn->name), $droppedColumns)) {
                    $coversDropped = true;
                    break;
                }
            }

            if (!$coversDropped) {
                $statements[] = $index->sql;
            }
        }

        return $statements;
    }

    protected static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
