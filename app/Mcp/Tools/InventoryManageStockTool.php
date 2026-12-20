<?php

declare(strict_types=1);

namespace Modules\Inventory\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\Inventory\Enums\InventoryHistoryEventType;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Services\InventoryLedgerService;

#[Name('inventory-manage-stock-tool')]
#[Description('Preview or apply audited good/defective stock adjustments to an inventory product in the active school (Admin/IT only).')]
#[IsDestructive]
#[ReadOnlyActions(['preview_adjustment'])]
final class InventoryManageStockTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['Update:InventoryProduct', 'Create:InventoryAmendment']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'preview_adjustment')));
        $isReadOnly = $rawAction === 'preview_adjustment';

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $this->requireAnyPermission($user, ['Update:InventoryProduct', 'Create:InventoryAmendment'], 'You are not permitted to adjust inventory stock.');
        $school = $this->school(forMutation: ! $isReadOnly);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['preview_adjustment', 'apply_adjustment'])],
            'product_id' => ['required', 'integer', 'min:1'],
            'good_delta' => ['required', 'integer', 'min:-10000', 'max:10000'],
            'defective_delta' => ['nullable', 'integer', 'min:-10000', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        $query = InventoryProduct::query()->whereKey((int) $validated['product_id']);
        if (Schema::hasColumn('inventory_products', 'school_id')) {
            $query->where('school_id', $school->id);
        }

        $product = $query->first();
        if (! $product instanceof InventoryProduct) {
            throw new AuthorizationException("Inventory product #{$validated['product_id']} was not found in the active school.");
        }

        $goodDelta = (int) $validated['good_delta'];
        $defectiveDelta = (int) ($validated['defective_delta'] ?? 0);
        $projectedGood = max(0, (int) $product->stock_quantity + $goodDelta);
        $projectedDefective = max(0, (int) $product->defective_quantity + $defectiveDelta);

        if ($validated['action'] === 'preview_adjustment') {
            return Response::structured([
                'preview' => true,
                'requires_confirmation' => true,
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'before' => [
                    'stock_quantity' => (int) $product->stock_quantity,
                    'defective_quantity' => (int) $product->defective_quantity,
                ],
                'projected' => [
                    'stock_quantity' => $projectedGood,
                    'defective_quantity' => $projectedDefective,
                ],
            ]);
        }

        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Applying a stock adjustment requires confirm=true after preview_adjustment.');
        }

        app(InventoryLedgerService::class)->applyStockDelta(
            product: $product,
            goodDelta: $goodDelta,
            defectiveDelta: $defectiveDelta,
            eventType: InventoryHistoryEventType::StockRebalanced->value,
            notes: $validated['notes'] ?? 'Adjusted via MCP',
        );

        $fresh = $product->fresh();

        return Response::structured([
            'adjusted' => true,
            'product_id' => $fresh->id,
            'stock_quantity' => (int) $fresh->stock_quantity,
            'defective_quantity' => (int) $fresh->defective_quantity,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview_adjustment', 'apply_adjustment'])->required(),
            'product_id' => $schema->integer()->min(1)->required(),
            'good_delta' => $schema->integer()->min(-10000)->max(10000)->description('Signed change to good stock_quantity (e.g. +5 or -2).')->required(),
            'defective_delta' => $schema->integer()->min(-10000)->max(10000)->description('Optional signed change to defective_quantity.'),
            'notes' => $schema->string()->max(1000)->description('Reason for stock adjustment.'),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for apply_adjustment.'),
        ];
    }
}
