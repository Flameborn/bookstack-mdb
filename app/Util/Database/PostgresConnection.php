<?php

namespace BookStack\Util\Database;

use Illuminate\Database\PostgresConnection as BasePostgresConnection;

/**
 * A PostgreSQL connection which uses our own query grammar, so that LIKE
 * comparisons stay case-insensitive as they are on MySQL.
 *
 * Registered as the resolver for the "pgsql" driver in the AppServiceProvider.
 */
class PostgresConnection extends BasePostgresConnection
{
    /**
     * @inheritdoc
     */
    protected function getDefaultQueryGrammar()
    {
        return new CaseInsensitiveLikeGrammar($this);
    }
}
