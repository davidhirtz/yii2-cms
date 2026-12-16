<?php

declare(strict_types=1);

namespace Hirtz\Cms\Tests\Models\Queries;

use Hirtz\Cms\Test\Fixtures\Traits\CmsFixtureTrait;
use Hirtz\Cms\Test\Models\TestSection;
use Hirtz\Cms\Test\TestCase;

class SectionQueryTest extends TestCase
{
    use CmsFixtureTrait;

    public function testFindReturnsTheSubclass(): void
    {
        $section = $this->getSectionFromFixture('section-headline');
        $section->subtitle = 'Untertitel';
        self::assertSame(1, $section->update());

        $found = TestSection::find()->andWhere(['id' => $section->id])->one();

        self::assertSame('Untertitel', $found?->subtitle);
    }
}
