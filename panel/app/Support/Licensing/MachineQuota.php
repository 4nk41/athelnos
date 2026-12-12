<?php

namespace App\Support\Licensing;

use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Support\Edition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The installation-wide managed server allowance on a self-hosted panel:
 * two free seats or the signed total. Cloud plans keep
 * their per-workspace limit in PlanEntitlements.
 *
 * Existing machines are never removed when the allowance drops: only a new
 * admission is refused, so a license running out doesn't interrupt servers
 * that are already connected.
 */
final class MachineQuota
{
    /** The managed servers a self-hosted install has before any license. */
    public const int FREE_SEATS = LicenseStatus::FREE_SEATS;

    private static ?Machine $redeeming = null;

    public function __construct(private readonly LicenseRepository $licenses) {}

    /** The managed servers that are connected, across every workspace. */
    public function used(): int
    {
        return Machine::query()->whereNull('hosted_by')->count();
    }

    /**
     * The places a join command is holding: unused, unexpired commands,
     * across every workspace. A package's own machines don't reserve one.
     */
    public function reserved(): int
    {
        return DaemonEnrolment::query()
            ->whereNull('hosted_by')
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->count();
    }

    /** The effective number of managed servers this install may have. */
    public function limit(): int
    {
        if (! Edition::selfHosted()) {
            return PHP_INT_MAX;
        }

        return max(self::FREE_SEATS, $this->licenses->status()->seats);
    }

    public function canReserve(): bool
    {
        return $this->used() + $this->reserved() < $this->limit();
    }

    /**
     * A waiting command that is becoming a machine already holds its place,
     * so only the connected machines are counted again.
     */
    public function canRedeem(): bool
    {
        return $this->used() < $this->limit();
    }

    /**
     * Whether a new machine record may be made right now. A token being
     * redeemed uses its reservation; any other path must find a free place
     * including the commands that are still waiting.
     */
    public function allowsCreation(Machine $machine): bool
    {
        if (! Edition::selfHosted()) {
            return true;
        }

        return self::$redeeming === $machine ? $this->canRedeem() : $this->canReserve();
    }

    /**
     * Find a place for a new command. Only the person's own waiting commands
     * are given up to reuse their places; another person's waiting command
     * keeps its place.
     */
    public function admit(int $workspaceId, int $userId, bool $reuseOwn, bool $replace): bool
    {
        $available = $this->limit() - $this->used() - $this->reserved();
        if (! $reuseOwn || (! $replace && $available > 0)) {
            return $available > 0;
        }
        $query = DaemonEnrolment::query()
            ->where('workspace_id', $workspaceId)
            ->where('replaceable', true)
            ->where('user_id', $userId)
            ->whereNull('hosted_by')
            ->whereNull('used_at')
            ->where('expires_at', '>', now());
        if ($available + $query->count() <= 0) {
            return false;
        }
        $query->update(['expires_at' => now()]);

        return true;
    }

    /**
     * The first write in a self-hosted quota transaction. SQLite's DEFERRED
     * transactions and MySQL's snapshot only serialize once a write has
     * happened, so touch the one install row before any workspace, token or
     * enrolment read. Every admission path uses this same first step, in the
     * same order, so redemption, reservation and a license replace can't
     * deadlock or both count the same free place.
     */
    public static function lock(): void
    {
        $updated = DB::table('install_identity')->where('id', 1)
            ->update(['install_id' => DB::raw('install_id')]);
        if ($updated > 0) {
            return;
        }

        DB::table('install_identity')->insertOrIgnore([
            'id' => 1,
            'install_id' => (string) Str::uuid(),
            'created_at' => now(),
        ]);
        DB::table('install_identity')->where('id', 1)
            ->update(['install_id' => DB::raw('install_id')]);
    }

    /**
     * Run the insert of a machine that is redeeming a token. Its own waiting
     * command still counts in reserved(), but it must not be counted twice
     * while the machine records its place.
     */
    public static function redeem(Machine $machine): void
    {
        self::$redeeming = $machine;

        try {
            $machine->save();
        } finally {
            self::$redeeming = null;
        }
    }
}
