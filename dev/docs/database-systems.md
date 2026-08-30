# Database Systems

BookStack supports MySQL/MariaDB, PostgreSQL and SQLite. MySQL is the primary
target and what the project has historically been written against, so most of the
cross-database work is about making the other two behave the way MySQL does.

## Choosing a system

The `DB_CONNECTION` option in `.env` selects the system to use, and defaults to
`mysql`:

```bash
# MySQL / MariaDB (the default)
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=bookstack
DB_USERNAME=bookstack
DB_PASSWORD=secret

# PostgreSQL
DB_CONNECTION=pgsql
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=bookstack
DB_USERNAME=bookstack
DB_PASSWORD=secret
# Optional, defaults shown
PGSQL_SCHEMA=public
PGSQL_SSL_MODE=prefer

# SQLite
DB_CONNECTION=sqlite
# A path to the database file. Relative paths are resolved against the
# "storage" directory, so this default lands at "storage/database.sqlite".
DB_DATABASE=database.sqlite
```

The PHP driver for the chosen system has to be installed: `pdo_mysql`,
`pdo_pgsql` or `pdo_sqlite` respectively.

### PostgreSQL requirements

BookStack compares text case-insensitively throughout, which is what MySQL does
under the `utf8mb4_unicode_ci` collation it's configured with. On PostgreSQL that
comes from the `citext` type, so the `citext` extension is enabled automatically
the first time a schema change runs. `citext` ships with PostgreSQL's contrib
package and, since PostgreSQL 13, is a "trusted" extension which the database
owner can enable without superuser rights. If your database user can't create it,
enable it up-front as a superuser:

```sql
CREATE EXTENSION IF NOT EXISTS citext;
```

### SQLite notes

SQLite suits single-user or small installs. It serialises writes, so it isn't a
good fit for an instance with much concurrent editing. The database file, and the
directory holding it, must be writable by the web server user, since SQLite
creates journal files alongside it.

## How compatibility is handled

Rather than rewriting every migration and query for three systems, most of the
difference is absorbed in a few shared places, so that code (including changes
merged in from upstream) can keep being written against MySQL.

### `BookStack\Util\Database\CrossDatabaseBlueprint`

Bound in place of Laravel's own `Blueprint` in `AppServiceProvider`, so it applies
to every schema change. It handles three things for non-MySQL systems:

- **Implicit column defaults.** BookStack runs MySQL without strict mode, where a
  `NOT NULL` column with no default falls back to an empty string or zero. This
  gives such columns an explicit default so that adding them to a populated table,
  and inserting rows which omit them, both behave the same way elsewhere.
- **Case-insensitive text.** Text columns get SQLite's `NOCASE` collation, or
  PostgreSQL's `citext` type. Columns which explicitly ask for a binary MySQL
  collation (`utf8mb4_bin`) are mapped to the case-sensitive equivalent instead.
- **Dropping indexed columns on SQLite.** SQLite refuses to drop a column while an
  index still references it, so those indexes are dropped first.

### `BookStack\Util\Database\SqliteTableRebuilder`

SQLite can't drop a primary key column, or change which columns form a primary
key. Migrations which need that call this helper, which rebuilds the table with
the new shape and copies the data across, carrying over the existing column
definitions and indexes.

### `BookStack\Util\Database\CaseInsensitiveLikeGrammar`

Laravel casts a column to `text` whenever it compiles a `LIKE` comparison on
PostgreSQL, which throws away `citext`'s case-insensitivity. This grammar, swapped
in when a PostgreSQL connection is established, compiles `LIKE` as `ILIKE` to
restore it.

### `BookStack\Util\Database\SqlExpression`

Builders for the handful of raw SQL fragments with no common syntax, currently
integer casts and escaping values for use in a `LIKE` pattern.

## Writing portable queries

Most of Laravel's query builder is portable already. The things to avoid, which
have each caused a real bug here, are:

- `IF(a, b, c)` — MySQL only. Use `CASE WHEN a THEN b ELSE c END`.
- `now()` — not available on SQLite. Use `CURRENT_TIMESTAMP`.
- Backtick-quoted identifiers in raw SQL. Use `DB::getQueryGrammar()->wrap()`.
- `SELECT *` alongside a `GROUP BY`. PostgreSQL requires every non-aggregated
  column in the select list to be grouped.
- A `HAVING` clause referring to a select alias, or used without a `GROUP BY`.
  Repeat the expression, or filter with a `WHERE`/`whereHas` instead.
- Bare `?` placeholders in a select list. PostgreSQL can't infer their type.
  Inline the literal, which is generally safe since these are hard-coded values.
- `UPDATE` statements which write through a join. Only MySQL supports these.
- Comparing a non-numeric value against a numeric column. MySQL coerces, the
  others raise an error.

## Testing

See [php-testing.md](php-testing.md) for how to run the test suite against each
of the supported systems.
