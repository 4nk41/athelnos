import { trans } from 'laravel-vue-i18n';
import type { Tag } from '@/components/tags/tags';
export type Environment = 'production' | 'staging' | 'development';

export type FilesystemFreshness = 'fresh' | 'stale' | 'unknown';

export type FilesystemCapacityEntry = {
    mount: string;
    device: string | null;
    fsType: string | null;
    totalBytes: number;
    usedBytes: number;
    availableBytes: number;
    percent: number;
    observedAt: string;
};

export type FilesystemCapacity = {
    observedAt: string | null;
    ageSeconds: number | null;
    freshness: FilesystemFreshness;
    filesystems: FilesystemCapacityEntry[];
};

export type WatchCapabilityState =
    | 'observe_only'
    | 'command_exec_disabled'
    | 'lifecycle_disabled'
    | 'scan_only';

export type WatchOnlyView = {
    mode: 'watch_only' | 'managed';
    watchOnly: boolean;
    observeOnly: boolean;
    scanOnly: boolean;
    commandExecEnabled: boolean;
    lifecycleEnabled: boolean;
    states: WatchCapabilityState[];
    reason: string | null;
    message: string | null;
};

export type Machine = {
    id?: number;
    name: string;
    ip: string;
    environment: Environment;
    provider: string;
    providerManual?: boolean;
    region?: string | null;
    regionManual?: boolean;
    tier?: string | null;
    tags?: Tag[];
    services: number;
    memory: string;
    memoryMb?: number | null;
    cpu: number | null;
    lastBackup: string;
    lastBackupAt?: string | null;
    installing?: boolean;
    setup?: 'connecting' | 'discovering' | 'securing' | null;
    setupFindings?: number | null;
    uid?: string | null;
    iconUrl?: string | null;
    watchOnly?: boolean;
    capabilityStates?: WatchCapabilityState[];
    watch?: WatchOnlyView;
    connection?: 'demo' | 'connecting' | 'online' | 'degraded' | 'offline';
    daemonVersion?: string | null;
    lastSeen?: string | null;
    disks?: { mount: string; used: number; total: number }[];
    diskPercent?: number | null;
    filesystemCapacity?: FilesystemCapacity | null;
    maintenance?: {
        until: string;
        reason: string | null;
        public: boolean;
    } | null;
    plannedMaintenance?: PlannedMaintenance[];
    facts?: {
        os?: string;
        os_version?: string;
        kernel?: string;
        arch?: string;
        cpu_model?: string;
        cpu_cores?: number;
        memory_bytes?: number;
        boot_ts?: number;
        disks?: {
            mount: string;
            device: string;
            fs_type: string;
            total_bytes: number;
        }[];
        interfaces?: {
            name: string;
            addresses: string[];
            mac?: string | null;
        }[];
        hosting?: {
            provider?: string | null;
            region?: string | null;
            zone?: string | null;
            instance_type?: string | null;
            source?: string | null;
        };
    } | null;
    inventory?: {
        scanned_at: number;
        complete: boolean;
        services: {
            key: string;
            name: string;
            app?: string | null;
            label?: string | null;
            found?: string | null;
            icon?: string | null;
            hidden?: boolean;
            logsMuted?: boolean;
            kind: string;
            manager: string;
            status: string;
            ports: number[];
            confidence: number;
            version?: string | null;
            working_dir?: string | null;
            user?: string | null;
            exec?: string | null;
            config_paths?: string[];
            data_dir?: string | null;
            capabilities?: string[];
            origin?: 'discovered' | 'created';
            watchOnly?: boolean;
            capabilityStates?: WatchCapabilityState[];
            watch?: WatchOnlyView;
            details?: Record<string, string>;
        }[];
        listeners: {
            proto: string;
            address: string;
            port: number;
            pid: number | null;
            exe: string | null;
        }[];
        unknown: { port: number; exe: string | null; note: string }[];
        warnings: string[];
    } | null;
    firewall?: FirewallView | null;
    driveHealth?: DriveHealthView | null;
    kernelEvents?: KernelEventsView | null;
    mountHealth?: MountHealthView | null;
};

export type MountHealthState =
    | 'ok'
    | 'missing'
    | 'unreachable'
    | 'hung'
    | 'low-space'
    | 'inode-low'
    | 'unknown';

export type MountHealthSeverity = 'ok' | 'warning' | 'critical' | 'unknown';

export type MountHealthThresholds = {
    warningPercent: number;
    criticalPercent: number;
    clearPercent: number;
    inodeWarningPercent: number;
    inodeCriticalPercent: number;
    inodeClearPercent: number;
    timeoutSeconds: number;
    staleAfterSeconds: number;
};

export type MountHealthMount = {
    id: number;
    mount: string;
    fsType: 'local' | 'cifs' | 'nfs';
    source: string | null;
    scope: 'workspace' | 'machine';
    machineId: number | null;
    enabled: boolean;
    state: MountHealthState;
    severity: MountHealthSeverity;
    reason: string | null;
    since: string | null;
    observedAt: string | null;
    ageSeconds: number | null;
    staleAfterSeconds: number;
    timeoutSeconds: number;
    usedBytes: number | null;
    totalBytes: number | null;
    availableBytes: number | null;
    percent: number | null;
    inodePercent: number | null;
    inodesUsed: number | null;
    inodesFree: number | null;
    probeState: 'ok' | 'missing' | 'unreachable' | 'hung' | null;
    probeObservedAt: string | null;
    probeError: string | null;
    thresholds: MountHealthThresholds;
    overrides: Record<string, number | null>;
};

export type MountHealthView = {
    observedAt: string | null;
    ageSeconds: number | null;
    freshness: 'fresh' | 'stale' | 'unknown';
    checkMethod: string;
    usesTcp445: boolean;
    timeoutSeconds: number;
    mounts: MountHealthMount[];
    counts: {
        total: number;
        ok: number;
        problems: number;
    };
};

export type DriveHealthStatus =
    | 'supported'
    | 'unsupported'
    | 'permission_denied'
    | 'error';

export type DriveHealthState = 'ok' | 'failing' | 'unknown';

export type DriveHealthFreshness = 'current' | 'stale' | 'unknown' | 'never';

export type DriveHealthDrive = {
    name: string;
    model: string | null;
    serial: string | null;
    kind: 'sata' | 'nvme';
    health: DriveHealthState;
    status: DriveHealthStatus;
    temperatureC: number | null;
    reallocatedSectors: number | null;
    pendingSectors: number | null;
    uncorrectableSectors: number | null;
    mediaErrors: number | null;
    criticalWarning: number | null;
    detail: string | null;
    observedAt: number | null;
    errors?: {
        reallocatedSectors: number | null;
        pendingSectors: number | null;
        uncorrectableSectors: number | null;
        mediaErrors: number | null;
        criticalWarning: number | null;
    };
};

export type DriveHealthView = {
    status: string;
    overall: string;
    freshness: DriveHealthFreshness;
    observedAt: string | null;
    staleAfterSeconds: number;
    drives: DriveHealthDrive[];
};

export type KernelEvent = {
    id: number;
    machineId: number;
    machine: { id: number; name: string } | null;
    kind: string;
    severity: string;
    source: string;
    summary: string;
    detail: string | null;
    at: string;
    timestamp: number;
    maintenance: boolean;
    unexpected: boolean;
    data: Record<string, string>;
};

export type KernelEventsView = {
    enabled: boolean;
    total: number;
    events: KernelEvent[];
};

export type FirewallExposure =
    | 'open'
    | 'restricted'
    | 'blocked'
    | 'docker'
    | 'unknown';

export type FirewallView = {
    supported: boolean;
    backend: string | null;
    installed: boolean;
    active: boolean;
    defaultIncoming: 'allow' | 'limit' | 'deny' | 'reject' | null;
    unavailable: string | null;
    ports: {
        port: number;
        proto: string;
        process: string | null;
        exposure: FirewallExposure | null;
        because: string | null;
        what: string | null;
        ssh: boolean;
    }[];
    rules: {
        verdict: 'allow' | 'limit' | 'deny' | 'reject';
        ports: string;
        proto: string | null;
        source: string | null;
        ipv6: boolean;
        managed: boolean;
        opaque: boolean;
        text: string;
    }[];
    unreadable: number;
    notes: string[];
    presets: { label: string; port: number; proto: string }[];
};

export const environmentLabels: Record<Environment, string> = {
    production: trans('Production'),
    staging: trans('Staging'),
    development: trans('Development'),
};

export type MachineColumnKey =
    | 'machine'
    | 'environment'
    | 'provider'
    | 'services'
    | 'memory'
    | 'cpu'
    | 'lastBackup'
    | 'actions';

export type MachineColumns = Record<MachineColumnKey, string>;

export const columnLabels: Record<
    Exclude<MachineColumnKey, 'actions'>,
    string
> = {
    machine: trans('Machine'),
    environment: trans('Environment'),
    provider: trans('Provider'),
    services: trans('Services'),
    memory: trans('Memory'),
    cpu: 'CPU',
    lastBackup: trans('Last backup'),
};

// On a phone the table keeps the name, CPU and the row's menu; the rest is
// on the machine's page.
export const tableColumns: MachineColumns = {
    machine: 'min-w-0 flex-1 pr-3 sm:min-w-62.5 sm:pr-0',
    environment: 'w-40 shrink-0 max-sm:hidden',
    provider: 'w-35 shrink-0 max-sm:hidden',
    services: 'w-22.5 shrink-0 max-sm:hidden',
    memory: 'w-25 shrink-0 max-sm:hidden',
    cpu: 'w-24 shrink-0 sm:w-47.5',
    lastBackup: 'w-37.5 shrink-0 max-sm:hidden',
    actions: 'w-10 shrink-0 sm:w-15.5',
};

export type PlannedMaintenance = {
    id: number;
    startsAt: string;
    endsAt: string;
    reason: string | null;
    state: 'scheduled' | 'active' | 'done' | 'cancelled';
    action: 'none' | 'reboot' | 'updates';
    public: boolean;
    phase: 'updating' | 'rebooting' | 'back' | null;
    outcome: string | null;
    by: string | null;
};
