<?php

namespace App\Services\Cms;

use App\Enums\ActorType;
use App\Enums\SectionType;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\Product;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\HtmlSanitizer;
use Illuminate\Support\Facades\DB;

/**
 * Admin homepage-section management (13-homepage-cms §13.4, §13.6, §13.12; spec 17). Every mutation runs in one
 * transaction with its audit row (§5.15 rule 10), and clears the cached homepage so the change shows on the
 * next request with no deployment (§13.8).
 */
final class HomepageSectionService
{
    /** Hard cap, so the full-set reorder request is always buildable from one list page (spec 17 contract). */
    public const MAX_SECTIONS = 100;

    /** Columns an admin edits, and what the audit row records. */
    private const EDITABLE = [
        'title', 'subtitle', 'status', 'cta_label', 'cta_url', 'secondary_cta_label', 'secondary_cta_url',
        'desktop_image_url', 'mobile_image_url', 'starts_at', 'ends_at', 'campaign_id', 'content_config',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function find(string $id): HomepageSection
    {
        return HomepageSection::query()->with('campaign')->find($id) ?? throw new NotFound('Section not found.');
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): HomepageSection
    {
        $type = SectionType::from($data['section_type']);
        $data['content_config'] = $this->cleanConfig($type, (array) ($data['content_config'] ?? []));
        $this->assertConsistent($type, $data['content_config'], $data['campaign_id'] ?? null);

        $section = DB::transaction(function () use ($actor, $data, $type) {
            // Lock the set so two simultaneous creates cannot both slip past the cap or share an order.
            $existing = HomepageSection::query()->lockForUpdate()->get(['id', 'display_order']);
            if ($existing->count() >= self::MAX_SECTIONS) {
                throw Conflict::withCode('SECTION_LIMIT_REACHED', 'You can have at most '.self::MAX_SECTIONS.' homepage sections.');
            }

            $section = new HomepageSection;
            $section->forceFill(array_intersect_key($data, array_flip(self::EDITABLE)) + [
                'section_type' => $type,
                'display_order' => $existing->isEmpty() ? 0 : ((int) $existing->max('display_order')) + 1,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $section->status ??= \App\Enums\CmsStatus::DRAFT;
            $section->save();

            $this->record($actor, $section->id, 'homepage_section_created', null, ['section_type' => $type->value, 'status' => $section->status->value]);

            return $section;
        });

        HomepageService::forget();

        return $this->find($section->id);
    }

    /** @param array<string, mixed> $data only the fields to change */
    public function update(User $actor, string $id, array $data): HomepageSection
    {
        DB::transaction(function () use ($actor, $id, $data) {
            $section = HomepageSection::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Section not found.');

            if (array_key_exists('content_config', $data)) {
                $data['content_config'] = $this->cleanConfig($section->section_type, (array) $data['content_config']);
            }
            $effective = array_merge($section->only(self::EDITABLE), $data);
            $this->assertConsistent($section->section_type, (array) $effective['content_config'], $effective['campaign_id']);

            $before = $this->snapshot($section);
            $section->forceFill(array_intersect_key($data, array_flip(self::EDITABLE)) + ['updated_by' => $actor->id]);
            $dirty = array_keys($section->getDirty());
            $section->save();

            $after = $this->snapshot($section->refresh());
            $changed = array_values(array_filter($dirty, fn ($k) => array_key_exists($k, $after)));
            if ($changed !== []) {
                $action = $changed === ['status'] ? 'homepage_section_status_changed' : 'homepage_section_updated';
                $this->record($actor, $id, $action, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }
        });

        HomepageService::forget();

        return $this->find($id);
    }

    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $section = HomepageSection::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Section not found.');
            $this->record($actor, $id, 'homepage_section_deleted', ['section_type' => $section->section_type->value, 'title' => $section->title], null);
            $section->delete(); // the four join rows go with it (ON DELETE CASCADE)
        });

        HomepageService::forget();
    }

    /**
     * Reorder takes the COMPLETE ordered id list and applies it in one transaction (§13.12). A list that is not
     * exactly the current set is refused, so a stale client cannot silently drop or invent a section.
     *
     * @param  list<string>  $ids
     */
    public function reorder(User $actor, array $ids): void
    {
        DB::transaction(function () use ($actor, $ids) {
            $current = HomepageSection::query()->lockForUpdate()->orderBy('display_order')->orderBy('id')->get(['id', 'display_order']);

            if (count($ids) !== count(array_unique($ids)) || $current->pluck('id')->sort()->values()->all() !== collect($ids)->sort()->values()->all()) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', 'The list must contain every homepage section exactly once.', [
                    ['field' => 'section_ids', 'message' => 'The list must contain every homepage section exactly once.'],
                ]);
            }

            $before = $current->pluck('id')->all();
            foreach (array_values($ids) as $position => $sectionId) {
                HomepageSection::query()->whereKey($sectionId)->update(['display_order' => $position, 'updated_by' => $actor->id]);
            }
            if ($before !== array_values($ids)) {
                $this->record($actor, null, 'homepage_sections_reordered', ['order' => $before], ['order' => array_values($ids)]);
            }
        });

        HomepageService::forget();
    }

    /**
     * Replace a carousel's manual product list (full ordered set, so a repeat converges).
     *
     * @param  list<string>  $productIds
     */
    public function syncProducts(User $actor, string $id, array $productIds): void
    {
        $this->sync($actor, $id, 'homepage_section_products', 'product_id', $productIds, Product::class, SectionType::PRODUCT_CAROUSEL, 'products');
    }

    /** @param list<string> $categoryIds */
    public function syncCategories(User $actor, string $id, array $categoryIds): void
    {
        $this->sync($actor, $id, 'homepage_section_categories', 'category_id', $categoryIds, Category::class, SectionType::CATEGORY_GRID, 'categories');
    }

    // ---- internals -------------------------------------------------------------------------

    /** @param list<string> $ids */
    private function sync(User $actor, string $id, string $table, string $column, array $ids, string $model, SectionType $allowed, string $label): void
    {
        $ids = array_values(array_unique($ids));

        DB::transaction(function () use ($actor, $id, $table, $column, $ids, $model, $allowed, $label) {
            $section = HomepageSection::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Section not found.');
            if ($section->section_type !== $allowed) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', "This section type does not take {$label}.", [['field' => $label, 'message' => "This section type does not take {$label}."]]);
            }
            if ($ids !== [] && $model::query()->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', "One of the chosen {$label} does not exist.", [['field' => $label, 'message' => "One of the chosen {$label} does not exist."]]);
            }

            $before = DB::table($table)->where('section_id', $id)->orderBy('display_order')->pluck($column)->all();
            DB::table($table)->where('section_id', $id)->delete();
            foreach ($ids as $position => $itemId) {
                DB::table($table)->insert(['section_id' => $id, $column => $itemId, 'display_order' => $position]);
            }
            if ($before !== $ids) {
                $this->record($actor, $id, "homepage_section_{$label}_set", [$label => $before], [$label => $ids]);
            }
        });

        HomepageService::forget();
    }

    /** §13.13: rich text is cleaned BEFORE storage; every other value is escaped at render. */
    private function cleanConfig(SectionType $type, array $config): array
    {
        if ($type === SectionType::CUSTOM_CONTENT) {
            $config['body'] = HtmlSanitizer::clean((string) ($config['body'] ?? ''));
        }

        return array_filter($config, fn ($v) => $v !== null);
    }

    /** @throws ValidationFailed */
    private function assertConsistent(SectionType $type, array $config, ?string $campaignId): void
    {
        $errors = ContentConfigRules::crossChecks($type, $config, $campaignId);
        if ($errors !== []) {
            throw ValidationFailed::withCode('VALIDATION_ERROR', 'The section settings are not valid.',
                array_map(fn ($field, $message) => ['field' => $field, 'message' => $message], array_keys($errors), $errors));
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(HomepageSection $s): array
    {
        $out = [];
        foreach (self::EDITABLE as $field) {
            $v = $s->{$field};
            $out[$field] = $v instanceof \BackedEnum ? $v->value : ($v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v);
        }

        return $out;
    }

    private function record(User $actor, ?string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'homepage_section',
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
