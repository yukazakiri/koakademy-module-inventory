---
name: inventory-management
description: Admin/IT workflow for school-scoped inventory search, low-stock alerts, stock ledger adjustments, and equipment borrowings with strict network credential redaction.
---

# Inventory MCP Workflow

1. Read `module://inventory/status` or call `inventory-alerts-and-ledger-tool` to inspect low-stock items, pending amendments, and ledger history.
2. Call `inventory-search-catalog-tool` to search products and equipment.
3. Always run `inventory-manage-stock-tool` with `action: "preview_adjustment"` before `apply_adjustment` (`confirm: true`).
4. Use `inventory-manage-borrowings-tool` (`list`, `overdue`, `issue`, `record_return`) for equipment checkout/return.
5. **Security rule:** Network device credentials (`wifi_ssid`, `wifi_password`, `login_username`, `login_password`) and `ip_address` are permanently omitted and redacted.
