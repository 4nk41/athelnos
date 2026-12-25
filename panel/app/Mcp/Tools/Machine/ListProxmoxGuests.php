<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Integrations\Proxmox\ProxmoxGuestInventory;

final class ListProxmoxGuests extends Tool
{
    public function name(): string
    {
        return 'list_proxmox_guests';
    }

    public function title(): string
    {
        return 'List Proxmox guests';
    }

    public function description(): string
    {
        return 'Lists the Proxmox VMs and LXC containers this workspace last synced from its connected Proxmox accounts, read only from stored data with no provider calls. '
            .'Each guest has its VMID, name, kind (qemu for a VM, lxc for a container), powerState as Proxmox last reported it (a running guest is only its power state, not proof its services work), readOnly (always true for LXC containers, which AthelnOS never changes) and integration. '
            .'freshness says whether the stored inventory is current, stale (an old successful scan or a failed scan since it) or unknown (no successful scan yet); checkedAt is the last attempt, lastSuccessAt the last successful scan, and failureReason a safe code, never a provider error or secret. '
            .'Guests are never linked to machines by IP here. Up to limit guests (default 100) from offset.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'limit' => Schema::integer('How many guests to return (1-200, default 100).', 1, 200),
            'offset' => Schema::integer('How many to skip, for the next page (default 0).', 0),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);

        return app(ProxmoxGuestInventory::class)->forWorkspace(
            $context->workspace,
            (int) ($data['limit'] ?? 100),
            (int) ($data['offset'] ?? 0),
        );
    }
}
