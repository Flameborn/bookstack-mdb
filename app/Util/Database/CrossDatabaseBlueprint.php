<?php

namespace BookStack\Util\Database;

use Illuminate\Database\Schema\Blueprint;

/**
 * A schema blueprint which smooths over differences between the database
 * systems BookStack supports (MySQL/MariaDB, PostgreSQL & SQLite) so that
 * our migrations can be written once and run everywhere.
 *
 * This is registered as the blueprint resolver in the AppServiceProvider so
 * that it applies to every schema change, including those in migrations
 * pulled in from upstream which are only written with MySQL in mind.
 */
class CrossDatabaseBlueprint extends Blueprint
{
    /**
     * MySQL's implicit column defaults, by column type, as applied when running
     * without strict mode (which is how BookStack configures its MySQL connection).
     */
    protected const IMPLICIT_DEFAULTS = [
        'boolean'       => false,
        'tinyInteger'   => 0,
        'smallInteger'  => 0,
        'mediumInteger' => 0,
        'integer'       => 0,
        'bigInteger'    => 0,
        'float'         => 0,
        'double'        => 0,
        'decimal'       => 0,
        'char'          => '',
        'string'        => '',
        'tinyText'      => '',
        'text'          => '',
        'mediumText'    => '',
        'longText'      => '',
    ];

    /**
     * The column types which hold text, and therefore need a collation applying
     * to match how MySQL compares such values.
     */
    protected const TEXT_TYPES = ['char', 'string', 'tinyText', 'text', 'mediumText', 'longText'];

    /**
     * MySQL collations which compare values byte-for-byte, as opposed to the
     * case-insensitive comparison MySQL performs by default.
     */
    protected const BINARY_COLLATIONS = ['binary', 'utf8_bin', 'utf8mb3_bin', 'utf8mb4_bin'];

    /**
     * Connection names for which the citext extension has been enabled.
     *
     * @var array<string, true>
     */
    protected static array $citextEnabled = [];

    /**
     * Whether our adjustments have already been applied to this blueprint.
     */
    protected bool $adjusted = false;

    /**
     * @inheritdoc
     */
    public function toSql()
    {
        $driver = $this->connection->getDriverName();

        if (!$this->adjusted && $driver !== 'mysql') {
            $this->adjusted = true;
            $this->applyImplicitColumnDefaults();
            $this->applyTextComparisonBehaviour($driver);

            if ($driver === 'sqlite') {
                $this->dropIndexesCoveringDroppedColumns();
            }
        }

        return parent::toSql();
    }

    /**
     * Make text columns compare case-insensitively, as they do under the
     * utf8mb4_unicode_ci collation BookStack uses on MySQL.
     *
     * A lot of BookStack's behaviour leans on this: role and permission lookups by
     * name, email address matching, tag searches and so on all expect "Editor" and
     * "editor" to be one and the same. PostgreSQL and SQLite are both case-sensitive
     * by default, so without this they quietly diverge from MySQL rather than fail
     * outright, which is the worst way for them to differ.
     *
     * SQLite gets its built-in NOCASE collation, while PostgreSQL gets the citext
     * type, whose extension is enabled on demand. Columns explicitly asking for a
     * binary MySQL collation are mapped to the case-sensitive equivalent rather
     * than being made insensitive.
     */
    protected function applyTextComparisonBehaviour(string $driver): void
    {
        foreach ($this->columns as $column) {
            $type = $column['type'];
            if (!in_array($type, static::TEXT_TYPES, true) && $type !== 'citext') {
                continue;
            }

            $binary = in_array(strtolower((string) $column['collation']), static::BINARY_COLLATIONS, true);

            if ($driver === 'sqlite') {
                $column['collation'] = $binary ? 'binary' : 'nocase';
            } else if ($driver === 'pgsql') {
                // PostgreSQL has no equivalent of MySQL's collation names, and citext
                // carries the case-insensitivity in the type itself.
                $column['collation'] = null;
                $column['type'] = $binary ? 'string' : 'citext';

                if (!$binary) {
                    $this->ensureCitextIsAvailable();
                }
            }
        }
    }

    /**
     * Give any non-nullable column without a default an explicit default matching
     * the one MySQL would apply for us implicitly.
     *
     * BookStack runs MySQL without strict mode, where a NOT NULL column with no
     * default falls back to an empty string or zero, both when adding the column to
     * an existing table and when inserting a row that omits it. SQLite outright
     * refuses to add a NOT NULL column without a default, PostgreSQL refuses to do so
     * once a table holds rows, and both reject inserts which omit such a column.
     *
     * Our migrations, models and seeders are all written against MySQL's behaviour,
     * so we reproduce it here rather than needing every one of them (including those
     * merged in from upstream) to spell it out.
     */
    protected function applyImplicitColumnDefaults(): void
    {
        foreach ($this->columns as $column) {
            if ($column['nullable'] || $column['autoIncrement']) {
                continue;
            }

            if (!is_null($column['default']) || $column['virtualAs'] || $column['storedAs']) {
                continue;
            }

            $type = $column['type'];
            if (array_key_exists($type, static::IMPLICIT_DEFAULTS)) {
                $column['default'] = static::IMPLICIT_DEFAULTS[$type];
            }
        }
    }

    /**
     * SQLite refuses to drop a column while an index still references it,
     * whereas MySQL will drop (or narrow) such indexes for us. Here we look
     * up the indexes which cover any column about to be dropped, and queue
     * up drops for them ahead of the column drops themselves.
     */
    protected function dropIndexesCoveringDroppedColumns(): void
    {
        $droppedColumns = [];
        foreach ($this->commands as $command) {
            if ($command['name'] === 'dropColumn') {
                foreach ($command['columns'] as $column) {
                    $droppedColumns[strtolower($column)] = true;
                }
            }
        }

        if (empty($droppedColumns)) {
            return;
        }

        $indexNames = [];
        foreach ($this->connection->getSchemaBuilder()->getIndexes($this->table) as $index) {
            // Primary keys are part of the table definition rather than a separate
            // index, and SQLite's own auto-indexes cannot be dropped directly.
            if ($index['primary'] || str_starts_with($index['name'], 'sqlite_')) {
                continue;
            }

            foreach ($index['columns'] as $column) {
                if (isset($droppedColumns[strtolower($column)])) {
                    $indexNames[$index['name']] = true;
                    break;
                }
            }
        }

        if (empty($indexNames)) {
            return;
        }

        // Existing commands are set aside so that the index drops can be added
        // via the normal command methods and then placed ahead of them.
        $existingCommands = $this->commands;
        $this->commands = [];

        foreach (array_keys($indexNames) as $indexName) {
            $this->dropIndex($indexName);
        }

        $this->commands = array_merge($this->commands, $existingCommands);
    }

    /**
     * Enable the PostgreSQL extension providing the citext type, once per connection.
     *
     * citext is a "trusted" extension as of PostgreSQL 13, so the database owner is
     * able to enable it without needing superuser rights.
     */
    protected function ensureCitextIsAvailable(): void
    {
        $connectionName = (string) $this->connection->getName();
        if (isset(static::$citextEnabled[$connectionName])) {
            return;
        }

        $this->connection->statement('create extension if not exists citext');
        static::$citextEnabled[$connectionName] = true;
    }
}
