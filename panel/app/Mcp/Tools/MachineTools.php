<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Machine\AddMachine;
use App\Mcp\Tools\Machine\CheckUpdates;
use App\Mcp\Tools\Machine\ClearMachineData;
use App\Mcp\Tools\Machine\ClosePort;
use App\Mcp\Tools\Machine\CreateMachineGroup;
use App\Mcp\Tools\Machine\CreateMachinePolicy;
use App\Mcp\Tools\Machine\CreatePackageRollout;
use App\Mcp\Tools\Machine\DeleteMachineGroup;
use App\Mcp\Tools\Machine\EndMaintenance;
use App\Mcp\Tools\Machine\GetDiskUsage;
use App\Mcp\Tools\Machine\GetFilesystemCapacity;
use App\Mcp\Tools\Machine\GetFirewall;
use App\Mcp\Tools\Machine\GetMachine;
use App\Mcp\Tools\Machine\GetMachineConnectionStatus;
use App\Mcp\Tools\Machine\GetMachineHistory;
use App\Mcp\Tools\Machine\GetMountHealth;
use App\Mcp\Tools\Machine\GetPackageRollout;
use App\Mcp\Tools\Machine\GetUpdatesResult;
use App\Mcp\Tools\Machine\InstallPackages;
use App\Mcp\Tools\Machine\InstallUpdates;
use App\Mcp\Tools\Machine\ListDiscoveredSystemdServices;
use App\Mcp\Tools\Machine\ListExpectedMounts;
use App\Mcp\Tools\Machine\ListKernelEvents;
use App\Mcp\Tools\Machine\ListMachineGroups;
use App\Mcp\Tools\Machine\ListMachinePolicies;
use App\Mcp\Tools\Machine\ListMachines;
use App\Mcp\Tools\Machine\ListPackageUpdates;
use App\Mcp\Tools\Machine\ListProxmoxGuests;
use App\Mcp\Tools\Machine\ListVulnerabilities;
use App\Mcp\Tools\Machine\OpenPort;
use App\Mcp\Tools\Machine\RebootMachine;
use App\Mcp\Tools\Machine\RemoveExpectedMount;
use App\Mcp\Tools\Machine\RemoveMachine;
use App\Mcp\Tools\Machine\RemoveMachineIcon;
use App\Mcp\Tools\Machine\RescanMachine;
use App\Mcp\Tools\Machine\SaveExpectedMount;
use App\Mcp\Tools\Machine\SetMachineIcon;
use App\Mcp\Tools\Machine\StartMaintenance;
use App\Mcp\Tools\Machine\UpdateMachine;
use App\Mcp\Tools\Machine\UpdateMachineGroup;
use App\Mcp\Tools\Machine\UpdateMachinePolicy;

final class MachineTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ListMachines::class,
            ListDiscoveredSystemdServices::class,
            ListKernelEvents::class,
            GetMachine::class,
            GetMachineHistory::class,
            UpdateMachine::class,
            SetMachineIcon::class,
            RemoveMachineIcon::class,
            ListMachineGroups::class,
            CreateMachineGroup::class,
            UpdateMachineGroup::class,
            DeleteMachineGroup::class,
            ListMachinePolicies::class,
            CreateMachinePolicy::class,
            UpdateMachinePolicy::class,
            StartMaintenance::class,
            EndMaintenance::class,
            RescanMachine::class,
            CheckUpdates::class,
            GetUpdatesResult::class,
            InstallUpdates::class,
            InstallPackages::class,
            ListPackageUpdates::class,
            ListVulnerabilities::class,
            ListProxmoxGuests::class,
            CreatePackageRollout::class,
            GetPackageRollout::class,
            RebootMachine::class,
            GetDiskUsage::class,
            GetFilesystemCapacity::class,
            GetMountHealth::class,
            ListExpectedMounts::class,
            SaveExpectedMount::class,
            RemoveExpectedMount::class,
            GetFirewall::class,
            OpenPort::class,
            ClosePort::class,
            AddMachine::class,
            GetMachineConnectionStatus::class,
            ClearMachineData::class,
            RemoveMachine::class,
        ];
    }
}
