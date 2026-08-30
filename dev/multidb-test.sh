#!/bin/bash
#
# Runs BookStack's database checks against one, or all, of the database systems
# we support. For each system this will:
#
#   1. Wipe the database
#   2. Migrate it from scratch
#   3. Roll every migration back
#   4. Migrate from scratch again
#   5. Seed it with dummy content
#   6. Run the PHPUnit test suite against it
#
# Steps 2-4 are what the test-migrations CI workflow runs, and exist to catch
# migrations which only work against MySQL. Step 6 catches application queries
# which do the same.
#
# Usage:
#   dev/multidb-test.sh [mysql|pgsql|sqlite|all] [--migrations-only]
#
# The MYSQL_TEST_DATABASE_URL & PGSQL_TEST_DATABASE_URL environment variables
# point at the databases to use. Both are set for you when running this via
# dev/docker/multidb/docker-compose.yml:
#
#   docker compose -f dev/docker/multidb/docker-compose.yml run --rm runner dev/multidb-test.sh all

set -u

cd "$(dirname "$0")/.." || exit 1

TARGET="${1:-all}"
MODE="${2:-}"

SQLITE_FILE="${TEST_SQLITE_DATABASE:-$(pwd)/storage/bookstack-test.sqlite}"

failures=()

run_php() {
    php artisan "$@"
}

prepare_connection() {
    case "$1" in
        mysql)
            export TEST_DATABASE_URL="${MYSQL_TEST_DATABASE_URL:-}"
            if [ -z "$TEST_DATABASE_URL" ]; then
                echo "MYSQL_TEST_DATABASE_URL is not set" >&2
                return 1
            fi
            run_php db:wipe --force -n --database=mysql_testing > /dev/null || return 1
            ;;
        pgsql)
            export TEST_DATABASE_URL="${PGSQL_TEST_DATABASE_URL:-}"
            if [ -z "$TEST_DATABASE_URL" ]; then
                echo "PGSQL_TEST_DATABASE_URL is not set" >&2
                return 1
            fi
            run_php db:wipe --force -n --database=pgsql_testing > /dev/null || return 1
            ;;
        sqlite)
            unset TEST_DATABASE_URL
            export TEST_SQLITE_DATABASE="$SQLITE_FILE"
            rm -f "$SQLITE_FILE" && touch "$SQLITE_FILE" || return 1
            ;;
    esac
}

test_database() {
    local driver="$1"
    local connection="${driver}_testing"

    echo ""
    echo "=================================================="
    echo " ${driver}"
    echo "=================================================="

    prepare_connection "$driver" || { failures+=("$driver: could not prepare database"); return 1; }

    echo "--- migrating from scratch"
    run_php migrate --force -n --database="$connection" || { failures+=("$driver: initial migration"); return 1; }

    echo "--- rolling all migrations back"
    run_php migrate:reset --force -n --database="$connection" || { failures+=("$driver: rollback"); return 1; }

    echo "--- migrating from scratch again"
    run_php migrate --force -n --database="$connection" || { failures+=("$driver: re-migration"); return 1; }

    if [ "$MODE" = "--migrations-only" ]; then
        return 0
    fi

    echo "--- seeding dummy content"
    run_php db:seed --force -n --class=DummyContentSeeder --database="$connection" \
        || { failures+=("$driver: seeding"); return 1; }

    echo "--- running test suite"
    DB_CONNECTION="$connection" ./vendor/bin/phpunit || { failures+=("$driver: test suite"); return 1; }
}

case "$TARGET" in
    all) drivers=(mysql pgsql sqlite) ;;
    mysql|pgsql|sqlite) drivers=("$TARGET") ;;
    *) echo "Unknown target '$TARGET'. Use one of: mysql, pgsql, sqlite, all" >&2; exit 1 ;;
esac

for driver in "${drivers[@]}"; do
    test_database "$driver"
done

echo ""
echo "=================================================="
if [ ${#failures[@]} -eq 0 ]; then
    echo " All checks passed for: ${drivers[*]}"
    exit 0
fi

echo " Failures:"
for failure in "${failures[@]}"; do
    echo "  - $failure"
done
exit 1
