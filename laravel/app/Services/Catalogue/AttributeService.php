<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Exceptions\Conflict;
use App\Exceptions\NotFound;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeValue;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Size, colour, age-group and other attributes and their values (05-admin-operations §5.1).
 * The set is data, not columns, so a new kind of product needs no migration.
 */
final class AttributeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function paginate(int $pageSize, int $page): LengthAwarePaginator
    {
        return ProductAttribute::query()
            ->with(['values' => fn ($q) => $q->orderBy('display_order')->orderBy('value')])
            ->orderBy('display_order')->orderBy('name')->orderBy('id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    /** All attributes and values for the variant picker of the product editor. */
    public function allWithValues(): Collection
    {
        return ProductAttribute::query()
            ->with(['values' => fn ($q) => $q->orderBy('display_order')->orderBy('value')])
            ->orderBy('display_order')->orderBy('name')->limit(200)->get();
    }

    /** @param array{type: string, name: string, display_order?: int} $data */
    public function createAttribute(User $actor, array $data): ProductAttribute
    {
        return DB::transaction(function () use ($actor, $data) {
            $attribute = ProductAttribute::query()->create([
                'type' => $data['type'],
                'name' => $data['name'],
                'display_order' => $data['display_order'] ?? 0,
            ]);
            $this->record($actor, 'product_attribute', $attribute->id, 'attribute_created', null, ['type' => $data['type'], 'name' => $data['name']]);

            return $attribute;
        });
    }

    public function addValue(User $actor, string $attributeId, string $value, int $displayOrder = 0): ProductAttributeValue
    {
        return DB::transaction(function () use ($actor, $attributeId, $value, $displayOrder) {
            ProductAttribute::query()->whereKey($attributeId)->lockForUpdate()->first() ?? throw new NotFound('Attribute not found.');

            try {
                $created = ProductAttributeValue::query()->create([
                    'attribute_id' => $attributeId,
                    'value' => $value,
                    'display_order' => $displayOrder,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw Conflict::withCode('ATTRIBUTE_VALUE_EXISTS', 'This attribute already has that value.');
            }

            $this->record($actor, 'product_attribute', $attributeId, 'attribute_value_added', null, ['value' => $value]);

            return $created;
        });
    }

    /** 409 ATTRIBUTE_VALUE_IN_USE while a variant uses the value (the FK is RESTRICT). */
    public function removeValue(User $actor, string $attributeId, string $valueId): void
    {
        DB::transaction(function () use ($actor, $attributeId, $valueId) {
            $value = ProductAttributeValue::query()->where('attribute_id', $attributeId)->whereKey($valueId)->lockForUpdate()->first()
                ?? throw new NotFound('Attribute value not found.');

            if (DB::table('product_variant_values')->where('attribute_value_id', $valueId)->exists()) {
                throw Conflict::withCode('ATTRIBUTE_VALUE_IN_USE', 'A product variant uses this value, so it cannot be removed.');
            }

            try {
                $value->delete();
            } catch (QueryException $e) { // a variant took it between the check and the delete
                throw Conflict::withCode('ATTRIBUTE_VALUE_IN_USE', 'A product variant uses this value, so it cannot be removed.');
            }
            $this->record($actor, 'product_attribute', $attributeId, 'attribute_value_removed', ['value' => $value->value], null);
        });
    }

    private function record(User $actor, string $type, string $id, string $action, ?array $previous, ?array $new): void
    {
        $this->audit->append([
            'entity_type' => $type,
            'entity_id' => $id,
            'action' => $action,
            'previous_value' => $previous,
            'new_value' => $new,
            'actor_user_id' => $actor->id,
            'actor_type' => ActorType::USER,
        ]);
    }
}
