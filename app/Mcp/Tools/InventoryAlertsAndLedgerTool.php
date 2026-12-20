<?php

declare(strict_types=1);

namespace Modules\Inventory\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\Models\InventoryAmendment;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\InventoryProductHistory;

#[Name('inventory-alerts-and-ledger-tool')]
#[Description('Inspect low-stock alerts, pending stock amendments, and recent inventory ledger history within the active school (Admin/IT only).')]
#[IsReadOnly]
final class InventoryAlertsAndLedgerTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:InventoryProduct', 'ViewAny:InventoryAmendment']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['ViewAny:InventoryProduct', 'ViewAny:InventoryAmendment'], 'You are not permitted to view inventory alerts and ledger history.');

        $school = $this->school();
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $limit = (int) ($validated['limit'] ?? 20);

        $hasSchoolColumn = Schema::hasColumn('inventory_products', 'school_id');

        $lowStockQuery = InventoryProduct::query()->where('is_active', true)->lowStock();
        if ($hasSchoolColumn) {
            $lowStockQuery->where('school_id', $school->id);
        }

        $lowStock = $lowStockQuery
            ->orderBy('stock_quantity')
            ->limit($limit)
            ->get(['id', 'name', 'sku', 'stock_quantity', 'min_stock_level', 'defective_quantity', 'unit'])
            ->map(static fn (InventoryProduct $p): array => [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'stock_quantity' => (int) $p->stock_quantity,
                'min_stock_level' => (int) $p->min_stock_level,
                'defective_quantity' => (int) $p->defective_quantity,
                'unit' => $p->unit,
            ])
            ->values()
            ->all();

        $pendingAmendmentsQuery = InventoryAmendment::query()->pending();
        if (Schema::hasColumn('inventory_amendments', 'school_id')) {
            $pendingAmendmentsQuery->where('school_id', $school->id);
        }

        $historyQuery = InventoryProductHistory::query()->with('product:id,name,sku')->latest('recorded_at');
        if (Schema::hasColumn('inventory_product_histories', 'school_id')) {
            $historyQuery->where('school_id', $school->id);
        }
        if (isset($validated['product_id'])) {
            $historyQuery->where('product_id', (int) $validated['product_id']);
        }

        $history = $historyQuery->limit($limit)->get()->map(static fn (InventoryProductHistory $h): array => [
            'id' => $h->id,
            'product_id' => $h->product_id,
            'product_name' => $h->product?->name,
            'event_type' => $h->event_type,
            'notes' => $h->notes,
            'recorded_at' => $h->recorded_at?->toIso8601String(),
        ])->values()->all();

        return Response::structured([
            'school_id' => $school->id,
            'low_stock_count' => count($lowStock),
            'low_stock_items' => $lowStock,
            'pending_amendments_count' => $pendingAmendmentsQuery->count(),
            'recent_ledger_count' => count($history),
            'recent_ledger' => $history,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('Optional product ID to filter ledger history.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum rows per list (1-50, default 20).'),
        ];
    }
}
