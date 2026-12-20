<?php

declare(strict_types=1);

namespace Modules\Inventory\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\Enums\InventoryItemType;
use Modules\Inventory\Models\InventoryProduct;

#[Name('inventory-search-catalog-tool')]
#[Description('Search school-scoped inventory products and equipment by name, SKU, barcode, item type, location, low-stock, or borrowable status. Network credentials and IP addresses are strictly excluded (Admin/IT only).')]
#[IsReadOnly]
final class InventorySearchCatalogTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:InventoryProduct', 'View:InventoryProduct']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['ViewAny:InventoryProduct', 'View:InventoryProduct'], 'You are not permitted to view inventory products.');

        $school = $this->school();

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:150'],
            'item_type' => ['nullable', 'string', Rule::in(array_map(static fn (InventoryItemType $t): string => $t->value, InventoryItemType::cases()))],
            'low_stock_only' => ['nullable', 'boolean'],
            'borrowable_only' => ['nullable', 'boolean'],
            'active_only' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = InventoryProduct::query()->with('category');
        if (Schema::hasColumn('inventory_products', 'school_id')) {
            $query->where('school_id', $school->id);
        }

        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where(function (Builder $b) use ($like): void {
                $b->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('location_building', 'like', $like)
                    ->orWhere('location_area', 'like', $like);
            });
        }

        if (isset($validated['item_type'])) {
            $query->where('item_type', $validated['item_type']);
        }

        if ($this->parseBoolean($validated['low_stock_only'] ?? false)) {
            $query->lowStock();
        }

        if ($this->parseBoolean($validated['borrowable_only'] ?? false)) {
            $query->borrowable();
        }

        if (! array_key_exists('active_only', $validated) || $this->parseBoolean($validated['active_only'])) {
            $query->where('is_active', true);
        }

        $products = $query
            ->orderBy('name')
            ->limit((int) ($validated['limit'] ?? 25))
            ->get([
                'id', 'name', 'sku', 'item_type', 'category_id', 'stock_quantity',
                'defective_quantity', 'min_stock_level', 'max_stock_level', 'unit',
                'barcode', 'is_borrowable', 'is_consumable', 'is_active',
                'location_building', 'location_floor', 'location_area',
            ])
            ->map(static fn (InventoryProduct $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'item_type' => $product->item_type instanceof InventoryItemType ? $product->item_type->value : (string) $product->item_type,
                'category' => $product->category?->name,
                'stock_quantity' => (int) $product->stock_quantity,
                'defective_quantity' => (int) $product->defective_quantity,
                'min_stock_level' => (int) $product->min_stock_level,
                'is_low_stock' => $product->isLowStock(),
                'unit' => $product->unit,
                'barcode' => $product->barcode,
                'is_borrowable' => (bool) $product->is_borrowable,
                'is_consumable' => (bool) $product->is_consumable,
                'is_active' => (bool) $product->is_active,
                'location' => $product->locationLabel(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'school_id' => $school->id,
            'count' => count($products),
            'products' => $products,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(150)->description('Search name, SKU, barcode, or location.'),
            'item_type' => $schema->string()->enum(['Tool', 'Router', 'NVR', 'CCTV'])->description('Optional equipment type filter.'),
            'low_stock_only' => $schema->boolean()->description('Return only products at or below min_stock_level.'),
            'borrowable_only' => $schema->boolean()->description('Return only borrowable equipment.'),
            'active_only' => $schema->boolean()->description('Return only active items (defaults to true).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum items to return (1-50, default 25).'),
        ];
    }
}
