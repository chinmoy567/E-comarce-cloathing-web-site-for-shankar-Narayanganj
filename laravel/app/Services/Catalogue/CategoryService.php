<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Enums\ProductStatus;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Models\Category;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\HtmlSanitizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Categories and subcategories (spec 05). Two levels only: a category that has a parent cannot
 * itself be a parent. Descriptions are sanitized before storage (§11.6). Every change is audited.
 */
final class CategoryService
{
    public function __construct(
        private readonly SlugService $slugs,
        private readonly AuditLogger $audit,
    ) {}

    /** Top-level categories (paginated) with their subcategories, in display order. */
    public function paginateTree(int $pageSize, int $page): LengthAwarePaginator
    {
        return Category::query()
            ->whereNull('parent_id')
            ->with(['children' => fn ($q) => $q->orderBy('display_order')->orderBy('name')->withCount('products')])
            ->withCount(['products', 'children'])
            ->orderBy('display_order')->orderBy('name')->orderBy('id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    /** Every category for a <select>: bounded by the two-level, hand-made nature of the tree. */
    public function options(): Collection
    {
        return Category::query()->orderBy('display_order')->orderBy('name')->limit(500)->get(['id', 'parent_id', 'name', 'status']);
    }

    public function find(string $id): Category
    {
        return Category::query()->find($id) ?? throw new NotFound('Category not found.');
    }

    /** @param array{name: string, parent_id?: ?string, description?: ?string, display_order?: int, status?: string} $data */
    public function create(User $actor, array $data): Category
    {
        $this->assertValidParent($data['parent_id'] ?? null, null);
        $description = $this->cleanDescription($data['description'] ?? null);

        return $this->slugs->withUniqueSlug($data['name'], 'categories_slug_key', fn (string $slug) => DB::transaction(function () use ($actor, $data, $slug, $description) {
            $category = Category::query()->create([
                'parent_id' => $data['parent_id'] ?? null,
                'name' => $data['name'],
                'slug' => $slug,
                'description' => $description,
                'display_order' => $data['display_order'] ?? 0,
                'status' => $data['status'] ?? ProductStatus::ACTIVE->value,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->record($actor, $category->id, 'category_created', null, ['name' => $category->name, 'slug' => $category->slug]);

            return $category;
        }));
    }

    /** @param array<string, mixed> $changes only the keys present are changed; the slug never is */
    public function update(User $actor, string $id, array $changes): Category
    {
        return DB::transaction(function () use ($actor, $id, $changes) {
            $category = Category::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Category not found.');

            if (array_key_exists('parent_id', $changes)) {
                $this->assertValidParent($changes['parent_id'], $category);
            }
            if (array_key_exists('description', $changes)) {
                $changes['description'] = $this->cleanDescription($changes['description']);
            }

            $before = $category->only(array_keys($changes));
            $category->forceFill($changes + ['updated_by' => $actor->id])->save();

            $after = $category->only(array_keys($changes));
            if ($before !== $after) {
                $this->record($actor, $category->id, 'category_updated', $this->plain($before), $this->plain($after));
            }

            return $category;
        });
    }

    /** 409 CATEGORY_NOT_EMPTY while it has subcategories or products: deactivate instead. */
    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $category = Category::query()->whereKey($id)->lockForUpdate()->first() ?? throw new NotFound('Category not found.');

            if (Category::query()->where('parent_id', $id)->exists() || $category->products()->exists()) {
                throw Conflict::withCode('CATEGORY_NOT_EMPTY', 'This category still has subcategories or products and cannot be deleted. Make it inactive instead.');
            }

            $category->delete();
            $this->record($actor, $id, 'category_deleted', ['name' => $category->name, 'slug' => $category->slug], null);
        });
    }

    /** Two levels: the parent must exist, must be top-level, and a category with children cannot move under another. */
    private function assertValidParent(?string $parentId, ?Category $self): void
    {
        if ($parentId === null) {
            return;
        }
        if ($self !== null && $parentId === $self->id) {
            throw $this->invalid('parent_id', 'A category cannot be its own parent.');
        }

        $parent = Category::query()->find($parentId) ?? throw $this->invalid('parent_id', 'The parent category does not exist.');
        if ($parent->parent_id !== null) {
            throw $this->invalid('parent_id', 'Categories can only go two levels deep: choose a top-level category as the parent.');
        }
        if ($self !== null && Category::query()->where('parent_id', $self->id)->exists()) {
            throw $this->invalid('parent_id', 'This category has subcategories, so it cannot become a subcategory itself.');
        }
    }

    private function cleanDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        $clean = HtmlSanitizer::clean($description);

        return $clean === '' ? null : $clean;
    }

    private function invalid(string $field, string $message): ValidationFailed
    {
        return new ValidationFailed($message, [['field' => $field, 'message' => $message]]);
    }

    /** Audit values hold plain scalars only (enums become their value). */
    private function plain(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v, $values);
    }

    private function record(User $actor, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => 'category',
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
