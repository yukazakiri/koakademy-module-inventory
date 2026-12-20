<?php

declare(strict_types=1);

namespace Modules\Inventory\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('inventory-audit-prompt')]
#[Description('Audit low-stock alerts, overdue equipment borrowings, and recent ledger changes in the active school.')]
final class InventoryAuditPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:InventoryProduct', 'ViewAny:InventoryBorrowing']);
    }

    /** @return list<Argument> */
    public function arguments(): array
    {
        return [
            new Argument('focus', 'Optional audit focus (low_stock, overdue, adjustments).', required: false),
        ];
    }

    /** @return list<Response> */
    public function handle(Request $request): array
    {
        $this->requireAdmin($request);
        $focus = is_scalar($request->get('focus')) ? mb_trim((string) $request->get('focus')) : 'all';

        return [
            Response::text(
                "Perform a school-scoped inventory audit (focus: {$focus}):\n"
                ."1. Read `module://inventory/status` and call `inventory-alerts-and-ledger-tool`.\n"
                ."2. Call `inventory-manage-borrowings-tool` (`action: \"overdue\"`) to flag overdue equipment.\n"
                ."3. Before applying any stock adjustment or equipment checkout/return, present a preview and require explicit `confirm: true`.\n"
                .'4. Never ask for or expose device Wi-Fi/login credentials or IP addresses.'
            )->asAssistant(),
        ];
    }
}
