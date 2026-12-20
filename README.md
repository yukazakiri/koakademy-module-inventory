# KoAkademy Inventory Module

Property and inventory management for products, suppliers, stock, and
borrowings.

## Requirements

- KoAkademy 1.29 or newer with the extension SDK from core PR #486
- PHP 8.5.12 or newer in the 8.5 series
- Laravel 13, Filament 5, and nwidart/laravel-modules 13
- A host application that uses the KoAkademy module loader

Public releases are intended for [Packagist](https://packagist.org/). The
Marketplace catalog is reviewed separately and does not install PHP code into
a running container; Composer and the application image do that.

## Installation

After `v1.1.0` is tagged and the package is published on Packagist, run the
following commands from the host application's repository root:

    composer require koakademy/inventory:^1.1
    php artisan migrate --force
    php artisan optimize:clear

Commit composer.json and composer.lock; do not install the package only inside
one running replica. The command requires the version to be published first.

### Docker, Swarm, Dokploy, and Kubernetes

Install the package during the application image build, then build the normal
frontend assets:

    composer install --no-dev --prefer-dist --optimize-autoloader
    npm ci
    npm run build

Run the migration once as a release job or one-off task, clear the application
cache, and restart or roll every application worker. For Docker Compose this
is normally docker compose build followed by the platform's migration task.
For Swarm or Dokploy, push the new image to the configured registry and
redeploy the service with that image. For Kubernetes, run the migration as a
release Job and roll the Deployment. All replicas must use the same
composer.lock and image.

### Enable the module

1. Sign in as a super administrator.
2. Open **Administrators → System → Extensions & licenses**, or visit
   /administrators/module-marketplace.
3. Enable **Inventory**.
4. Restart/redeploy the application so every worker reads the new module
   status.

Fresh installations initialize optional modules disabled. Upgrades preserve
the existing modules_statuses.json choices, so an already-enabled Inventory
module stays enabled.

## Using the admin panel

For the custom inventory workspace, open
/administrators/inventory. It includes the inventory overview, equipment and
device items, borrowing, and ledger views. It appears in the administrator
navigation under **Inventory**.

The Filament admin panel at /admin also provides the **Inventory** group:

- Categories
- Products
- Suppliers
- Stock Movements
- Borrowings
- Stock Adjustments

Use the custom workspace for day-to-day stock and borrowing operations. Use
the Filament resources for detailed record management. Policy and permission
checks remain active in both interfaces.

## Upgrading

After releasing a newer module tag, update the package in the host repository,
rebuild the image, run migrations, and redeploy. Refreshing Marketplace alone
only refreshes catalog metadata.

## License

AGPL-3.0-or-later


## Repository ownership and the 1.1 migration

This repository owns the extension source. The application installs a reviewed
Composer version into `vendor/`; do not maintain a second copy under the host's
`Modules/` directory or rename its `Modules\Inventory` PHP namespace.

The 1.1.0 proposal carries forward the tested bundled implementation from core
commit ff3cae91. It preserves routes, tables, migration filenames, policies,
and existing module status. It also resolves provider paths from this package
rather than depending on the runtime vendor-scan flag during application boot.

For the first migration, remove `Modules/Inventory` from the application in the
same dependency change that installs `koakademy/inventory`. Keep the database and
module-installation rows. Never run `migrate:fresh` or delete school data during
an upgrade. Run `php artisan migrate --force`, `modules:sync-permissions`, and
`modules:validate --all` in the release container, then rebuild assets/caches and
roll workers. Keep `MODULE_SCAN_VENDOR=true`.

Package CI runs standalone contract checks and installs this contribution into
an isolated checkout of the real host, removing its bundled duplicate first.
It exercises package discovery and relevant host workflows, then builds browser
and SSR assets. Pin/update the tested host revision deliberately. Additional
frontend dependencies require a reviewed host npm lockfile change.

After review, merge and tag `v1.1.0` with a matching `module.json` version.
Submit the public repository to Packagist and verify that version is visible.
The registry proposes a separately reviewed, signed catalog update. A catalog entry
does not update a running school image: the application must commit its Composer
lockfile and deploy a new build. Tags have not been published by this proposal.


## MCP & AI Agent Support

When installed inside a KoAkademy host with `laravel/mcp` enabled, this module dynamically registers school-scoped Admin/IT MCP primitives with strict network-credential redaction:

- **Tools (prefix `inventory-`):**
  - `inventory-search-catalog-tool` (`#[IsReadOnly]`) — search products/equipment by SKU, barcode, item type, location, low-stock, or borrowable status.
  - `inventory-alerts-and-ledger-tool` (`#[IsReadOnly]`) — low-stock alerts, pending stock amendments, and ledger history.
  - `inventory-manage-stock-tool` (`#[ReadOnlyActions(['preview_adjustment'])]`) — preview and apply good/defective stock deltas (`confirm=true`).
  - `inventory-manage-borrowings-tool` (`#[ReadOnlyActions(['list', 'overdue'])]`) — inspect active/overdue borrowings, issue equipment, and record returns (`confirm=true`).
- **Resource:** `module://inventory/status`.
- **Prompt:** `inventory-audit-prompt`.
- **Skill:** `resources/mcp/skills/inventory-management/SKILL.md`.
- **Security Guarantee:** `wifi_ssid`, `wifi_password`, `login_username`, `login_password`, and `ip_address` are permanently omitted from MCP responses and registered in `mcp.redact_keys`.
