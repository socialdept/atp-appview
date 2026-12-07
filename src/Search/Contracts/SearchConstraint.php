<?php

namespace SocialDept\AtpAppview\Search\Contracts;

use Illuminate\Database\Eloquent\Builder;
use SocialDept\AtpAppview\Models\Record;
use SocialDept\AtpAppview\Search\SearchQuery;

/**
 * An app's own condition on what a record search can find, added to the
 * query of matching records before it is counted, paged or ranked, so
 * hitsTotal and every page agree with it. Filtering results afterwards would
 * leave short pages and a total that counts records never shown.
 *
 * Listed as atp-appview.search.constraint.
 */
interface SearchConstraint
{
    /**
     * @param  Builder<Record>  $records  The matching records, across every collection searched
     */
    public function apply(Builder $records, SearchQuery $query): void;
}
