<?php

declare(strict_types=1);

namespace Modules\Inventory\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\Inventory\Models\InventoryBorrowing;
use Modules\Inventory\Models\InventoryProduct;

#[Name('inventory-status')]
#[Uri('module://inventory/status')]
#[MimeType('application/json')]
#[Description('School-scoped inventory health snapshot: active products, low-stock count, active and overdue borrowings (Admin/IT only; credentials never exposed).')]
final class InventoryStatusResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:InventoryProduct', 'ViewAny:InventoryBorrowing']);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['ViewAny:InventoryProduct', 'ViewAny:InventoryBorrowing'], 'You are not permitted to view inventory status.');
        $school = $this->school();

        $productQuery = InventoryProduct::query()->where('is_active', true);
        if (Schema::hasColumn('inventory_products', 'school_id')) {
            $productQuery->where('school_id', $school->id);
        }

        $borrowingQuery = InventoryBorrowing::query();
        if (Schema::hasColumn('inventory_borrowings', 'school_id')) {
            $borrowingQuery->where('school_id', $school->id);
        }

        return Response::text((string) json_encode([
            'school_id' => $school->id,
            'active_products' => (clone $productQuery)->count(),
            'low_stock_products' => (clone $productQuery)->lowStock()->count(),
            'active_borrowings' => (clone $borrowingQuery)->active()->count(),
            'overdue_borrowings' => (clone $borrowingQuery)->overdue()->count(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
