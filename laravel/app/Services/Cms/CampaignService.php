<?php

namespace App\Services\Cms;

use App\Enums\ActorType;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Admin campaign management (13-homepage-cms §13.7, §13.7a, §13.12). A campaign is ordinary data: there is no
 * festival-specific code path. Deleting one nulls campaign_id on its sections (they are kept).
 */
final class CampaignService
{
    private const EDITABLE = ['name', 'slug', 'description', 'starts_at', 'ends_at', 'status', 'hero_content', 'visual_theme'];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return LengthAwarePaginator<int, Campaign> */
    public function paginate(int $pageSize, int $page): LengthAwarePaginator
    {
        return Campaign::query()->with('sections:id,campaign_id,title,section_type')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);
    }

    public function find(string $id): Campaign
    {
        return Campaign::query()->with('sections:id,campaign_id,title,section_type')->find($id) ?? throw new NotFound('Campaign not found.');
    }

    /** The computed label shown next to a campaign (§13.7a). */
    public static function displayStatus(Campaign $campaign, ?CarbonImmutable $now = null): string
    {
        return Visibility::compute($campaign, $now ?? CarbonImmutable::now())['displayStatus'];
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): Campaign
    {
        $campaign = DB::transaction(function () use ($actor, $data) {
            $campaign = new Campaign;
            $campaign->forceFill(array_intersect_key($data, array_flip(self::EDITABLE)) + [
                'status' => $data['status'] ?? 'ACTIVE',
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $campaign->slug = $this->uniqueSlug($data['slug'] ?? null, $data['name']);
            $campaign->save();

            $this->record($actor, $campaign->id, 'campaign_created', null, ['name' => $campaign->name, 'slug' => $campaign->slug, 'status' => $campaign->status->value]);

            return $campaign;
        });

        HomepageService::forget();

        return $this->find($campaign->id);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $id, array $data): Campaign
    {
        DB::transaction(function () use ($actor, $id, $data) {
            $campaign = Campaign::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Campaign not found.');

            $before = $this->snapshot($campaign);
            $campaign->forceFill(array_intersect_key($data, array_flip(self::EDITABLE)) + ['updated_by' => $actor->id]);
            $dirty = array_keys($campaign->getDirty());
            $campaign->save();

            $after = $this->snapshot($campaign->refresh());
            $changed = array_values(array_filter($dirty, fn ($k) => array_key_exists($k, $after)));
            if ($changed !== []) {
                $this->record($actor, $id, 'campaign_updated', array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
            }
        });

        HomepageService::forget();

        return $this->find($id);
    }

    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $campaign = Campaign::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Campaign not found.');
            $this->record($actor, $id, 'campaign_deleted', ['name' => $campaign->name, 'slug' => $campaign->slug], null);
            $campaign->delete(); // sections keep existing: campaign_id is set to NULL by the foreign key
        });

        HomepageService::forget();
    }

    /** @param list<string> $productIds */
    public function syncProducts(User $actor, string $id, array $productIds): void
    {
        $this->sync($actor, $id, 'campaign_products', 'product_id', $productIds, Product::class, 'products');
    }

    /** @param list<string> $categoryIds */
    public function syncCategories(User $actor, string $id, array $categoryIds): void
    {
        $this->sync($actor, $id, 'campaign_categories', 'category_id', $categoryIds, Category::class, 'categories');
    }

    /** @param list<string> $ids */
    private function sync(User $actor, string $id, string $table, string $column, array $ids, string $model, string $label): void
    {
        $ids = array_values(array_unique($ids));

        DB::transaction(function () use ($actor, $id, $table, $column, $ids, $model, $label) {
            Campaign::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Campaign not found.');
            if ($ids !== [] && $model::query()->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationFailed::withCode('VALIDATION_ERROR', "One of the chosen {$label} does not exist.", [['field' => $label, 'message' => "One of the chosen {$label} does not exist."]]);
            }

            $before = DB::table($table)->where('campaign_id', $id)->orderBy('display_order')->pluck($column)->all();
            DB::table($table)->where('campaign_id', $id)->delete();
            foreach ($ids as $position => $itemId) {
                DB::table($table)->insert(['campaign_id' => $id, $column => $itemId, 'display_order' => $position]);
            }
            if ($before !== $ids) {
                $this->record($actor, $id, "campaign_{$label}_set", [$label => $before], [$label => $ids]);
            }
        });

        HomepageService::forget();
    }

    private function uniqueSlug(?string $wanted, string $name): string
    {
        $base = Str::slug($wanted ?: $name) ?: 'campaign';
        $slug = $base;
        for ($n = 2; Campaign::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** @return array<string, mixed> */
    private function snapshot(Campaign $c): array
    {
        $out = [];
        foreach (self::EDITABLE as $field) {
            $v = $c->{$field};
            $out[$field] = $v instanceof \BackedEnum ? $v->value : ($v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v);
        }

        return $out;
    }

    private function record(User $actor, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'campaign',
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
