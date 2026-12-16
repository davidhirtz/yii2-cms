<?php

declare(strict_types=1);

namespace Hirtz\Cms\Tests\Models\Queries;

use Hirtz\Cms\Models\Category;
use Hirtz\Cms\Test\Fixtures\Traits\CmsFixtureTrait;
use Hirtz\Cms\Test\TestCase;

class CategoryQueryTest extends TestCase
{
    use CmsFixtureTrait;

    public function testFindReturnsTheSubclass(): void
    {
        $category = $this->getCategoryFromFixture('root-1');

        $subclass = new class () extends Category {
            public function getMarker(): string
            {
                return 'subclass';
            }
        };

        $found = $subclass::find()->andWhere(['id' => $category->id])->one();

        self::assertSame('subclass', $found?->getMarker());
    }
}
