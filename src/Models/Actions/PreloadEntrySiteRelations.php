<?php

declare(strict_types=1);

namespace Hirtz\Cms\Models\Actions;

use Hirtz\Cms\Links\EntryLinks;
use Hirtz\Cms\Models\Block;
use Hirtz\Cms\Models\Section;
use Hirtz\Cms\Models\Entry;
use Hirtz\Cms\Models\Events\EntrySiteRelationsEvent;
use Hirtz\Cms\Models\Queries\EntryQuery;
use Hirtz\Cms\Models\EntryRelation;
use Hirtz\Cms\Modules\ModuleTrait;
use Hirtz\Media\Models\Actions\LoadCustomAttributeFiles;
use Hirtz\Media\Models\Asset;
use Hirtz\Media\Models\Collections\FolderCollection;
use Hirtz\Media\Models\File;
use Hirtz\Skeleton\Helpers\ArrayHelper;
use Override;
use Yii;
use yii\base\Component;
use yii\base\Event;
use yii\base\Model;

/**
 * @template T of Entry = Entry
 */
class PreloadEntrySiteRelations extends Component
{
    use ModuleTrait;

    public const string EVENT_AFTER_LOAD_ASSETS = 'afterLoadAssets';
    public const string EVENT_AFTER_LOAD_ENTRIES = 'afterLoadEntries';
    public const string EVENT_AFTER_LOAD_FILES = 'afterLoadFiles';

    /**
     * @var T
     */
    public Entry $entry;

    /**
     * @var Asset[]
     */
    public array $assets = [];

    /**
     * @var T[]
     */
    public array $entries = [];

    /**
     * @var File[]
     */
    public array $files = [];

    public bool $autoloadEntryAncestors = true;

    /**
     * @var int[]
     */
    public array $fileIds = [];

    /**
     * The targets of `entry:` links that event handlers found after the assets loaded (in hotspots, say), loaded with
     * those of the assets in one query.
     *
     * @var list<int>
     */
    public array $linkedEntryIds = [];

    /**
     * @var int[]
     */
    protected array $relatedEntryIds = [];

    /**
     * @var list<int>
     */
    protected array $linkOnlyEntryIds = [];

    /**
     * @var list<Section|Block>
     */
    protected array $modelsWithAssets = [];

    /**
     * @var array<int, Block>
     */
    protected array $blocks = [];

    /**
     * @var list<Section|Block>
     */
    protected array $modelsWithEntries = [];

    public function init(): void
    {
        $this->assets = ArrayHelper::index($this->assets, 'id');
        $this->entries = ArrayHelper::index($this->entries, 'id');
        $this->files = ArrayHelper::index($this->files, 'id');

        $this->entries[$this->entry->id] = $this->entry;

        if ($this->autoloadEntryAncestors) {
            $this->relatedEntryIds = [
                ...$this->relatedEntryIds,
                ...array_map(intval(...), $this->entry->getAncestorIds()),
            ];
        }

        $this->loadRelations();
    }

    protected function loadRelations(): void
    {
        $this->loadSections();
        $this->loadBlocks();

        $this->loadEntryRelations();
        $this->addLinkedEntryIds();
        $this->loadEntries();
        $this->registerLinkedEntries();
        $this->trigger(self::EVENT_AFTER_LOAD_ENTRIES);

        $this->populateParentRelations();
        $this->populateEntryRelationEntries();

        $this->loadAssets();
        $this->trigger(self::EVENT_AFTER_LOAD_ASSETS);
        $this->loadLinkedAssetEntries();

        $this->addCustomAttributeFileIds();

        $this->loadFiles();
        $this->trigger(self::EVENT_AFTER_LOAD_FILES);

        $this->populateAssetRelations();
    }

    #[Override]
    public function trigger($name, ?Event $event = null): void
    {
        parent::trigger($name, $event ?? new EntrySiteRelationsEvent());
    }

    protected function loadSections(): void
    {
        if (!$this->entry->section_count) {
            return;
        }

        Yii::debug('Loading related sections ...');

        $sections = $this->entry->getSections()
            ->selectSiteAttributes()
            ->withTranslations($this->getTranslationLanguages())
            ->whereStatus()
            ->indexBy('id')
            ->all();

        foreach ($sections as $section) {
            if ($section->allowsAssets() && $section->asset_count) {
                $this->modelsWithAssets[] = $section;
            }

            if ($section->allowsEntries() && $section->entry_count) {
                $this->modelsWithEntries[] = $section;
            }
        }

        $this->entry->populateSectionRelations($sections);
    }

    /**
     * A placed block renders in place of its section, so its assets and entries are loaded with the entry's own in
     * one extra query.
     */
    protected function loadBlocks(): void
    {
        $blockIds = [];

        foreach ($this->entry->sections as $section) {
            if ($section->block_id && $section->allowsBlock()) {
                $blockIds[] = $section->block_id;
            }
        }

        if (!$blockIds) {
            return;
        }

        Yii::debug('Loading related blocks ...');

        $this->blocks = Block::find()
            ->selectSiteAttributes()
            ->withTranslations($this->getTranslationLanguages())
            ->whereStatus()
            ->andWhere(['id' => array_unique($blockIds)])
            ->indexBy('id')
            ->all();

        foreach ($this->blocks as $block) {
            $block->populateEntryRelation($this->entry);

            if ($block->allowsAssets() && $block->asset_count) {
                $this->modelsWithAssets[] = $block;
            }

            if ($block->allowsEntries() && $block->entry_count) {
                $this->modelsWithEntries[] = $block;
            }
        }

        foreach ($this->entry->sections as $section) {
            if ($section->block_id) {
                $section->populateBlockRelation($this->blocks[$section->block_id] ?? null);
            }
        }
    }

    protected function loadEntryRelations(): void
    {
        if (!$this->modelsWithEntries) {
            return;
        }

        Yii::debug('Loading entry relations ...');

        $entryRelations = EntryRelation::find()
            ->whereModels($this->modelsWithEntries)
            ->orderBy(['position' => SORT_ASC])
            ->all();

        $entryRelationsByModelId = [];

        foreach ($entryRelations as $entryRelation) {
            $this->relatedEntryIds[] = $entryRelation->entry_id;
            $entryRelationsByModelId[$entryRelation->model_class][$entryRelation->model_id][] = $entryRelation;
        }

        foreach ($this->modelsWithEntries as $model) {
            $model->populateEntryRelations($entryRelationsByModelId[$model->getEntryRelationClass()::getModelClass()][$model->id] ?? []);
        }
    }

    /**
     * The targets of the links in the entry, its sections and its blocks share the related entries' query.
     */
    protected function addLinkedEntryIds(): void
    {
        $sections = $this->entry->isRelationPopulated('sections') ? array_values($this->entry->sections) : [];
        $ids = EntryLinks::findModelIds([$this->entry, ...$sections, ...array_values($this->blocks)]);

        $this->linkOnlyEntryIds = array_values(array_diff($ids, $this->relatedEntryIds, array_keys($this->entries)));
        $this->relatedEntryIds = [...$this->relatedEntryIds, ...$ids];
    }

    /**
     * A target the query did not return is unreachable, which rendering must not ask for again.
     */
    protected function registerLinkedEntries(): void
    {
        $missing = array_diff($this->linkOnlyEntryIds, array_keys($this->entries));

        EntryLinks::register($this->entries);
        EntryLinks::register(array_fill_keys($missing, null));
    }

    /**
     * Assets load after the entries, so the targets of their links need a query of their own.
     */
    protected function loadLinkedAssetEntries(): void
    {
        EntryLinks::load([
            ...EntryLinks::findModelIds(array_values($this->assets)),
            ...$this->linkedEntryIds,
        ]);
    }

    protected function loadEntries(): void
    {
        if (!$this->relatedEntryIds) {
            return;
        }

        $entryIds = array_unique($this->relatedEntryIds);
        $entryIds = array_diff($entryIds, array_keys($this->entries));

        if ($entryIds) {
            Yii::debug('Loading related entries ...');

            $this->entries += $this->getEntryQuery()
                ->andWhere(['id' => $entryIds])
                ->all();
        }

        if ($this->autoloadEntryAncestors) {
            $this->entry->setAncestors($this->entries);
        }
    }

    /**
     * The languages the entry's tenant serves; another language a page reads loads lazily.
     *
     * @return list<string>
     */
    protected function getTranslationLanguages(): array
    {
        return $this->entry->getI18nLanguages();
    }

    /**
     * @return EntryQuery<T>
     */
    protected function getEntryQuery(): EntryQuery
    {
        /** @var EntryQuery<T> $query */
        $query = Entry::find();

        return $query
            ->selectSiteAttributes()
            ->withTranslations($this->getTranslationLanguages())
            ->withPermalinks()
            ->whereStatus()
            ->andWhereParentStatus()
            ->indexBy('id');
    }

    protected function populateParentRelations(): void
    {
        if (!static::getModule()->enableNestedEntries) {
            return;
        }

        foreach ($this->entries as $entry) {
            if (!$entry->isRelationPopulated('parent') && $entry->parent_id) {
                $entry->populateParentRelation($this->entries[$entry->parent_id] ?? null);
            }
        }
    }

    protected function populateEntryRelationEntries(): void
    {
        foreach ($this->modelsWithEntries as $model) {
            $entries = [];
            $allowedTypes = $model->getEntriesTypes();

            foreach ($model->entryRelations as $entryRelation) {
                $entry = $this->entries[$entryRelation->entry_id] ?? null;

                if ($entry && (!$allowedTypes || in_array($entry->type, $allowedTypes, true))) {
                    $entries[$entry->id] = $entry;
                }
            }

            if ($order = $model->getEntriesOrderBy()) {
                $entries = $this->sortEntriesByAttributes($entries, $order);
            }

            $model->populateRelation('entries', $entries);
        }
    }

    /**
     * @param array<int, Entry> $entries
     * @param array<string, int> $order
     * @return array<int, Entry>
     */
    protected function sortEntriesByAttributes(array $entries, array $order): array
    {
        ArrayHelper::multisort($entries, array_keys($order), array_values($order));
        return $entries;
    }

    protected function loadAssets(): void
    {
        $entries = array_filter($this->entries, fn (Entry $entry): bool => $entry->asset_count
            && !in_array($entry->id, $this->linkOnlyEntryIds, true));
        $models = [...array_values($entries), ...$this->modelsWithAssets];

        if (!$models) {
            return;
        }

        Yii::debug('Loading related assets ...');

        $this->assets = Asset::find()
            ->selectSiteAttributes()
            ->whereStatus()
            ->whereModels($models)
            ->orderBy(['position' => SORT_ASC])
            ->all();

        foreach ($this->assets as $asset) {
            $this->fileIds[] = $asset->file_id;
        }
    }

    /**
     * The files the custom attributes name share the asset files' query.
     */
    protected function addCustomAttributeFileIds(): void
    {
        $this->fileIds = [...$this->fileIds, ...LoadCustomAttributeFiles::getFileIds($this->getCustomAttributeModels())];
    }

    /**
     * Every loaded section, not only those with assets.
     *
     * @return list<Model>
     */
    protected function getCustomAttributeModels(): array
    {
        $sections = $this->entry->isRelationPopulated('sections') ? array_values($this->entry->sections) : [];

        return [
            ...array_values($this->entries),
            ...$sections,
            ...array_values($this->blocks),
            ...array_values($this->assets),
        ];
    }

    protected function loadFiles(): void
    {
        $fileIds = array_unique($this->fileIds);
        $fileIds = array_diff($fileIds, array_keys($this->files));

        Yii::debug('Loading related files ...');

        if ($fileIds) {
            $this->files += File::find()
                ->selectSiteAttributes()
                ->withTranslations($this->getTranslationLanguages())
                ->where(['id' => $fileIds])
                ->indexBy('id')
                ->all();
        }

        $folders = FolderCollection::getAll();

        foreach ($this->files as $file) {
            $file->populateFolderRelation($folders[$file->folder_id] ?? null);
        }
    }

    protected function populateAssetRelations(): void
    {
        foreach ($this->assets as $asset) {
            $asset->populateFileRelation($this->files[$asset->file_id] ?? null);
        }

        foreach ($this->entries as $entry) {
            $entry->populateAssetRelations($this->assets);
        }

        foreach ($this->entry->sections as $section) {
            $section->populateAssetRelations($this->assets);
        }

        foreach ($this->blocks as $block) {
            $block->populateAssetRelations($this->assets);
        }

        LoadCustomAttributeFiles::populate($this->getCustomAttributeModels(), $this->files);
    }
}
