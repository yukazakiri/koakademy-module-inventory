<?php

declare(strict_types=1);

use Modules\Inventory\Models\InventoryProduct;

it('declares valid MCP metadata, redact keys for network credentials, and suggests laravel/mcp', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string) file_get_contents($root.'/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require']['laravel/mcp'] ?? null)->toBeNull()
        ->and($composer['suggest']['laravel/mcp'] ?? null)->toBe('^1.0')
        ->and($manifest['mcp']['prefix'] ?? null)->toBe('inventory')
        ->and($manifest['mcp']['redact_keys'] ?? [])->toContain(
            'wifi_password',
            'login_password',
            'login_username',
            'wifi_ssid',
            'ip_address',
        );
});

it('hides network credentials on InventoryProduct and omits them from every MCP tool', function (): void {
    $product = new InventoryProduct;
    expect($product->getHidden())->toContain('wifi_password', 'login_password');

    $root = dirname(__DIR__, 2);
    $tools = glob($root.'/app/Mcp/Tools/*.php') ?: [];
    expect($tools)->toHaveCount(4);

    foreach ($tools as $file) {
        $src = (string) file_get_contents($file);
        expect($src)->toMatch("/#\[Name\('inventory-[a-z0-9-]+'\)\]/")
            ->and($src)->toContain('AuthorizesModuleMcpRequests')
            ->and($src)->not->toContain('wifi_password')
            ->and($src)->not->toContain('login_password')
            ->and($src)->not->toContain('wifi_ssid')
            ->and($src)->not->toContain('login_username');
    }

    expect(is_file($root.'/app/Mcp/Resources/InventoryStatusResource.php'))->toBeTrue()
        ->and(is_file($root.'/app/Mcp/Prompts/InventoryAuditPrompt.php'))->toBeTrue()
        ->and(is_file($root.'/resources/mcp/skills/inventory-management/SKILL.md'))->toBeTrue();
});
