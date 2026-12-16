<?php

declare(strict_types=1);

namespace Hirtz\Cms\Modules\Admin\Data;

use Hirtz\Cms\Models\Category;
use Hirtz\Cms\Models\Entry;
use Hirtz\Cms\Models\EntryCategory;
use Hirtz\Cms\Models\Queries\CategoryQuery;
use Hirtz\Cms\Modules\ModuleTrait;
use Hirtz\Skeleton\Db\ActiveQuery;
use Override;
use yii\data\ActiveDataProvider;
use yii\data\Pagination;
use yii\data\Sort;

/**
 * @property CategoryQuery<Category> $query
 * @property Category[] $models
 * @method Category[] getModels()
 */
class CategoryActiveDataProvider extends ActiveDataProvider
{
    use ModuleTrait;

    public ?Entry $entry = null;
    public ?Category $parent = null;
    public ?string $searchString = null;
    public bool $showNestedCategories = true;
    public ?int $type = null;
    public bool $unused = false;

    #[Override]
    public function init(): void
    {
        $this->query = Category::find();
        $this->initQuery();

        parent::init();
    }

    protected function initQuery(): void
    {
        if ($this->entry) {
            $this->query->selectWith(
                'entryCategory',
                'LEFT JOIN',
                fn (ActiveQuery $query) => $query->onCondition([EntryCategory::tableName() . '.[[entry_id]]' => $this->entry->id]),
            );
        }

        if ($this->unused) {
            $this->query->whereUnused();
            $this->parent = null;
        }

        if ($this->searchString) {
            $this->query->matching($this->searchString);
            $this->parent = null;
        } elseif ($this->unused) {
            return;
        } elseif ($this->entry) {
            if ($this->showNestedCategories) {
                if ($this->parent) {
                    $this->query->andWhere(['parent_id' => $this->parent->id]);
                } else {
                    $this->query->andWhere([
                        'or',
                        ['parent_id' => null],
                        EntryCategory::tableName() . '.[[entry_id]] IS NOT NULL',
                    ]);
                }
            }
        } else {
            $this->query->andWhere(['parent_id' => $this->parent?->id]);
        }

        if ($this->type) {
            $this->query->andWhere(['type' => $this->type]);
        }
    }

    #[Override]
    public function getPagination(): Pagination|false
    {
        return false;
    }

    #[Override]
    public function getSort(): Sort|false
    {
        return false;
    }
}
