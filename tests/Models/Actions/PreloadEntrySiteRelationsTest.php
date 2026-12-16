<?php

declare(strict_types=1);

namespace Hirtz\Cms\Tests\Models\Actions;

use Hirtz\Cms\Models\Actions\PreloadEntrySiteRelations;
use Hirtz\Cms\Models\Entry;
use Hirtz\Cms\Models\Queries\EntryQuery;
use Hirtz\Cms\Models\Section;
use Hirtz\Cms\Modules\ModuleTrait;
use Hirtz\Cms\Test\Fixtures\Traits\CmsFixtureTrait;
use Hirtz\Cms\Test\Models\TestEntry;
use Hirtz\Cms\Test\Models\TestSection;
use Hirtz\Cms\Test\TestCase;
use Hirtz\Skeleton\Db\ActiveQuery;
use Hirtz\Tenant\Models\Collections\TenantCollection;
use Hirtz\Tenant\Models\Tenant;
use Override;
use Yii;

class PreloadEntrySiteRelationsTest extends TestCase
{
    use CmsFixtureTrait;
    use ModuleTrait;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        self::getModule()->enableNestedEntries = true;
        self::getModule()->enableSectionEntries = true;
    }

    public function testEnabledEntry(): void
    {
        $entry = $this->getEntryFromFixture('page-enabled');
        ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

        $preload = new PreloadEntrySiteRelations(['entry' => $entry]);

        self::assertTrue($entry->isRelationPopulated('sections'));
        self::assertTrue($entry->isRelationPopulated('assets'));
        self::assertCount(3, $entry->sections);
        self::assertCount(2, $entry->assets);

        $asset = current($entry->assets);
        self::assertNotFalse($asset);

        self::assertTrue($asset->isRelationPopulated('model'));
        self::assertTrue($asset->isRelationPopulated('file'));
        self::assertSame($entry->id, $asset->model->id);

        $section = current($entry->sections);
        self::assertNotFalse($section);

        self::assertTrue($section->isRelationPopulated('entry'));
        self::assertTrue($section->isRelationPopulated('assets'));
        self::assertCount(2, $section->assets);

        $asset = current($section->assets);
        self::assertNotFalse($asset);

        self::assertTrue($asset->isRelationPopulated('model'));
        self::assertTrue($asset->isRelationPopulated('file'));
        self::assertSame($section->id, $asset->model->id);

        self::assertCount(4, $preload->assets);
        self::assertCount(4, $preload->files);
        self::assertCount(1, $preload->entries);
    }

    public function testDraftEntry(): void
    {
        ActiveQuery::setStatus(TestEntry::STATUS_DRAFT);

        $entry = $this->getEntryFromFixture('page-enabled');

        $preload = new PreloadEntrySiteRelations(['entry' => $entry]);

        self::assertCount(4, $entry->sections);
        self::assertCount(2, $entry->assets);

        $section = current($entry->sections);
        self::assertNotFalse($section);

        self::assertCount(3, $section->assets);

        self::assertCount(6, $preload->assets);
        self::assertCount(6, $preload->files);
        self::assertCount(2, $preload->entries);

        $section = $this->getSectionFromFixture('section-blog-draft');
        $blog = $entry->sections[$section->id];

        self::assertTrue($blog->isRelationPopulated('entries'));
        self::assertCount(2, $blog->entries);

        $fixture = $this->getEntryFromFixture('post-3');
        $post = current($blog->entries);
        self::assertNotFalse($post);

        self::assertEquals($fixture->id, $post->id);
        self::assertTrue($post->isRelationPopulated('assets'));
        self::assertFalse($post->isRelationPopulated('sections'));
    }

    public function testALinkedEntryUnderADraftParentIsLeftOut(): void
    {
        $section = $this->getSectionFromFixture('section-blog-draft');
        $section->updateAttributes(['status' => TestSection::STATUS_ENABLED]);

        ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

        $entry = $this->getEntryFromFixture('page-enabled');
        $preload = new PreloadEntrySiteRelations(['entry' => $entry]);

        $id = $this->getEntryFromFixture('post-3')->id;
        $visible = array_map(fn (Entry $entry): int => $entry->id, $entry->sections[$section->id]->getVisibleEntries());

        self::assertArrayNotHasKey($id, $preload->entries);
        self::assertNotContains($id, $visible);
    }

    /**
     * The rows name the class the relation declares, while a project re-points `Section` in the container.
     */
    public function testLinkedEntriesOfAProjectSection(): void
    {
        Yii::$container->set(Section::class, TestSection::class);

        try {
            ActiveQuery::setStatus(TestEntry::STATUS_DRAFT);

            $entry = $this->getEntryFromFixture('page-enabled');
            new PreloadEntrySiteRelations(['entry' => $entry]);

            $section = $this->getSectionFromFixture('section-blog-draft');
            $blog = $entry->sections[$section->id];

            self::assertInstanceOf(TestSection::class, $blog);
            self::assertCount(2, $blog->entries);
        } finally {
            Yii::$container->clear(Section::class);
        }
    }

    public function testDescendantEntry(): void
    {
        $entry = $this->getEntryFromFixture('post-1');
        ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

        $preload = new PreloadEntrySiteRelations(['entry' => $entry]);

        self::assertTrue($entry->isRelationPopulated('parent'));
        self::assertCount(2, $preload->entries);
    }

    public function testDescendantEntryWithoutLoadingAncestors(): void
    {
        $entry = $this->getEntryFromFixture('post-1');
        ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

        $preload = new PreloadEntrySiteRelations([
            'autoloadEntryAncestors' => false,
            'entry' => $entry,
        ]);

        self::assertNull($entry->parent);
        self::assertCount(1, $preload->entries);
    }

    public function testTranslationsLoadInTheLanguagesOfTheEntrysTenant(): void
    {
        Yii::$app->getI18n()->setLanguages(['en-US', 'de', 'fr']);
        Yii::$container->set(TestSection::class, ['i18nAttributes' => ['name']]);
        TestSection::instance(true);

        try {
            $tenant = Tenant::create();
            $tenant->loadDefaultValues();
            $tenant->name = 'Deutsch';
            $tenant->url = 'https://www.deutsch.localhost';
            $tenant->language = 'de';
            $tenant->languages = [];
            self::assertTrue($tenant->save(), implode(' ', $tenant->getErrorSummary(true)));
            TenantCollection::invalidateCache();

            $entry = $this->getEntryFromFixture('page-enabled');
            $entry->populateTenantRelation($tenant);
            ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

            $preload = fn () => new PreloadEntrySiteRelations(['entry' => $entry]);

            self::assertGreaterThan(0, $this->countQueries($preload, "/FROM `translation`.*'de'/"));
            self::assertSame(0, $this->countQueries($preload, "/FROM `translation`.*'fr'/"));
        } finally {
            Yii::$container->clear(TestSection::class);
            TestSection::instance(true);
        }
    }

    public function testSubclassNarrowsEntryQueryToItsEntryClass(): void
    {
        Yii::$container->set(Entry::class, TestEntry::class);

        try {
            $entry = $this->getEntryFromFixture('post-1');
            ActiveQuery::setStatus(TestEntry::STATUS_ENABLED);

            $preload = new /** @extends PreloadEntrySiteRelations<TestEntry> */ class (['entry' => $entry]) extends PreloadEntrySiteRelations {
                /**
                 * @return EntryQuery<TestEntry>
                 */
                #[Override]
                public function getEntryQuery(): EntryQuery
                {
                    return parent::getEntryQuery();
                }
            };

            $parent = $preload->getEntryQuery()->andWhere(['id' => $entry->parent_id])->one();

            self::assertInstanceOf(TestEntry::class, $parent);
            self::assertInstanceOf(TestEntry::class, $entry->parent);
        } finally {
            Yii::$container->clear(Entry::class);
        }
    }
}
