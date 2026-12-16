<?php

declare(strict_types=1);

namespace Hirtz\Cms\Models\Queries;

use Hirtz\Cms\Models\Section;
use Hirtz\Skeleton\Db\I18nActiveQuery;

/**
 * @template T of Section
 * @extends I18nActiveQuery<T>
 */
class SectionQuery extends I18nActiveQuery
{
    public function selectSiteAttributes(): static
    {
        return $this->addSelect($this->prefixColumns(array_diff($this->getModelInstance()->getColumnAttributes(), [
            'updated_by_user_id',
            'updated_at',
            'created_at',
        ])));
    }
}
