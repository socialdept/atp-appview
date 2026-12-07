<?php

namespace SocialDept\AtpAppview\Tests\Fixtures\Search;

use Illuminate\Database\Eloquent\Builder;
use SocialDept\AtpAppview\Search\Contracts\SearchConstraint;
use SocialDept\AtpAppview\Search\SearchQuery;

/**
 * An app's own rule on what search finds: only records whose rkey starts with "ok".
 */
class OkRkeysOnly implements SearchConstraint
{
    public function apply(Builder $records, SearchQuery $query): void
    {
        $records->where('rkey', 'like', 'ok%');
    }
}
