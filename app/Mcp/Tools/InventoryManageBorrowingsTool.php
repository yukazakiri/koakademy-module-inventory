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
use Modules\Inventory\Enums\InventoryBorrowingStatus;
use Modules\Inventory\Enums\InventoryHistoryEventType;
use Modules\Inventory\Models\InventoryBorrowing;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Services\InventoryLedgerService;

#[Name('inventory-manage-borrowings-tool')]
#[Description('List active or overdue equipment borrowings, issue an equipment borrowing, or record an equipment return with good/defective split in the active school (Admin/IT only).')]
#[IsDestructive]
#[ReadOnlyActions(['list', 'overdue'])]
final class InventoryManageBorrowingsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin([
            'ViewAny:InventoryBorrowing',
            'Create:InventoryBorrowing',
            'Update:InventoryBorrowing',
        ]);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'list')));
        $isReadOnly = in_array($rawAction, ['list', 'overdue'], true);

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnly);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['list', 'overdue', 'issue', 'record_return'])],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'borrowing_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'borrower_name' => ['nullable', 'string', 'max:150'],
            'department' => ['nullable', 'string', 'max:120'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'expected_return_date' => ['nullable', 'date'],
            'quantity_returned_good' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'quantity_returned_defective' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'return_notes' => ['nullable', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        if ($validated['action'] === 'list' || $validated['action'] === 'overdue') {
            $this->requireAnyPermission($user, ['ViewAny:InventoryBorrowing', 'ViewAny:InventoryProduct'], 'You are not permitted to view equipment borrowings.');

            $query = InventoryBorrowing::query()->with('product:id,name,sku');
            if (Schema::hasColumn('inventory_borrowings', 'school_id')) {
                $query->where('school_id', $school->id);
            }

            if ($validated['action'] === 'overdue') {
                $query->overdue();
            } else {
                $query->active();
            }

            $rows = $query->latest('borrowed_date')->limit((int) ($validated['limit'] ?? 25))->get()->map(static fn (InventoryBorrowing $b): array => [
                'borrowing_id' => $b->id,
                'product_id' => $b->product_id,
                'product_name' => $b->product?->name,
                'quantity_borrowed' => (int) $b->quantity_borrowed,
                'quantity_returned' => (int) $b->quantity_returned,
                'borrower_name' => $b->borrower_name,
                'department' => $b->department,
                'purpose' => $b->purpose,
                'status' => $b->status,
                'is_overdue' => $b->isOverdue(),
                'borrowed_date' => $b->borrowed_date?->toIso8601String(),
                'expected_return_date' => $b->expected_return_date?->toIso8601String(),
            ])->values()->all();

            return Response::structured([
                'school_id' => $school->id,
                'count' => count($rows),
                'borrowings' => $rows,
            ]);
        }

        if ($validated['action'] === 'issue') {
            $this->requirePermission($user, 'Create:InventoryBorrowing', 'You are not permitted to issue equipment borrowings.');
            if (! $this->parseBoolean($validated['confirm'] ?? false)) {
                throw new InvalidArgumentException('Issuing an equipment borrowing requires confirm=true.');
            }

            $productQuery = InventoryProduct::query()->whereKey((int) ($validated['product_id'] ?? 0));
            if (Schema::hasColumn('inventory_products', 'school_id')) {
                $productQuery->where('school_id', $school->id);
            }
            $product = $productQuery->first();
            if (! $product instanceof InventoryProduct) {
                throw new AuthorizationException('Target product was not found in the active school.');
            }

            $qty = (int) ($validated['quantity'] ?? 1);
            $borrowerName = mb_trim((string) ($validated['borrower_name'] ?? ''));
            if ($borrowerName === '') {
                throw new InvalidArgumentException('borrower_name is required to issue an equipment borrowing.');
            }
            if (! $product->is_borrowable || (int) $product->stock_quantity < $qty) {
                throw new InvalidArgumentException('Product is not borrowable or has insufficient available stock.');
            }

            $attributes = [
                'product_id' => $product->id,
                'quantity_borrowed' => $qty,
                'borrower_name' => $borrowerName,
                'department' => $validated['department'] ?? null,
                'purpose' => $validated['purpose'] ?? null,
                'status' => InventoryBorrowingStatus::Borrowed->value,
                'borrowed_date' => now(),
                'expected_return_date' => $validated['expected_return_date'] ?? now()->addDays(7),
                'quantity_returned' => 0,
                'quantity_returned_good' => 0,
                'quantity_returned_defective' => 0,
                'issued_by' => $user->id,
            ];
            if (Schema::hasColumn('inventory_borrowings', 'school_id')) {
                $attributes['school_id'] = $school->id;
            }

            $borrowing = InventoryBorrowing::query()->create($attributes);
            app(InventoryLedgerService::class)->applyStockDelta(
                product: $product,
                goodDelta: -$qty,
                defectiveDelta: 0,
                eventType: InventoryHistoryEventType::BorrowingCreated->value,
                notes: "Borrowed by {$borrowerName}",
                referenceType: InventoryBorrowing::class,
                referenceId: $borrowing->id,
            );

            return Response::structured([
                'issued' => true,
                'borrowing_id' => $borrowing->id,
                'product_id' => $product->id,
                'quantity_borrowed' => $qty,
            ]);
        }

        // record_return
        $this->requirePermission($user, 'Update:InventoryBorrowing', 'You are not permitted to record equipment returns.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Recording an equipment return requires confirm=true.');
        }

        $borrowingQuery = InventoryBorrowing::query()->with('product')->whereKey((int) ($validated['borrowing_id'] ?? 0));
        if (Schema::hasColumn('inventory_borrowings', 'school_id')) {
            $borrowingQuery->where('school_id', $school->id);
        }
        $borrowing = $borrowingQuery->first();
        if (! $borrowing instanceof InventoryBorrowing) {
            throw new AuthorizationException('Borrowing record was not found in the active school.');
        }

        $good = (int) ($validated['quantity_returned_good'] ?? $borrowing->quantity_borrowed);
        $defective = (int) ($validated['quantity_returned_defective'] ?? 0);
        $totalReturned = $good + $defective;

        $borrowing->update([
            'quantity_returned' => $totalReturned,
            'quantity_returned_good' => $good,
            'quantity_returned_defective' => $defective,
            'actual_return_date' => now(),
            'returned_to' => $user->id,
            'return_notes' => $validated['return_notes'] ?? null,
            'status' => $totalReturned >= (int) $borrowing->quantity_borrowed
                ? InventoryBorrowingStatus::Returned->value
                : $borrowing->status,
        ]);

        if ($borrowing->product instanceof InventoryProduct) {
            app(InventoryLedgerService::class)->applyStockDelta(
                product: $borrowing->product,
                goodDelta: $good,
                defectiveDelta: $defective,
                eventType: InventoryHistoryEventType::BorrowingUpdated->value,
                notes: $validated['return_notes'] ?? 'Returned via MCP',
                referenceType: InventoryBorrowing::class,
                referenceId: $borrowing->id,
            );
        }

        return Response::structured([
            'returned' => true,
            'borrowing_id' => $borrowing->id,
            'status' => $borrowing->status,
            'quantity_returned_good' => $good,
            'quantity_returned_defective' => $defective,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'overdue', 'issue', 'record_return'])->required(),
            'product_id' => $schema->integer()->min(1),
            'borrowing_id' => $schema->integer()->min(1),
            'quantity' => $schema->integer()->min(1)->max(1000),
            'borrower_name' => $schema->string()->max(150),
            'department' => $schema->string()->max(120),
            'purpose' => $schema->string()->max(500),
            'expected_return_date' => $schema->string(),
            'quantity_returned_good' => $schema->integer()->min(0)->max(1000),
            'quantity_returned_defective' => $schema->integer()->min(0)->max(1000),
            'return_notes' => $schema->string()->max(1000),
            'limit' => $schema->integer()->min(1)->max(50),
            'confirm' => $schema->boolean()->description('Set true after confirmation for issue or record_return.'),
        ];
    }
}
