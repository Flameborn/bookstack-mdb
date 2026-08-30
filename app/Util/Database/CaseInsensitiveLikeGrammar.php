<?php

namespace BookStack\Util\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * A PostgreSQL query grammar which makes LIKE comparisons case-insensitive, as they
 * are on MySQL under the utf8mb4_unicode_ci collation BookStack uses there.
 *
 * Our text columns are of the case-insensitive "citext" type (see
 * CrossDatabaseBlueprint), which would give us this for free, but Laravel casts the
 * column to "text" whenever it compiles a LIKE comparison, which throws that away.
 * Compiling to ILIKE instead restores the behaviour regardless of the column type.
 */
class CaseInsensitiveLikeGrammar extends PostgresGrammar
{
    /**
     * @inheritdoc
     */
    protected function whereBasic(Builder $query, $where)
    {
        $where['operator'] = match (strtolower($where['operator'])) {
            'like' => 'ilike',
            'not like' => 'not ilike',
            default => $where['operator'],
        };

        return parent::whereBasic($query, $where);
    }
}
