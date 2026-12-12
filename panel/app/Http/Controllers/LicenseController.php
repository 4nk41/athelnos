<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Edition;
use App\Support\Licensing\LicenseRepository;
use App\Support\Licensing\LicenseStatus;
use App\Support\Licensing\MachineQuota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LicenseController extends Controller
{
    public function show(Request $request, Workspace $workspace, LicenseRepository $licenses, MachineQuota $quota): Response
    {
        $this->authorizeInstallAdmin($request, $workspace);

        $status = $licenses->status();
        $used = $quota->used();
        $reserved = $quota->reserved();
        $limit = $status->seats;

        return Inertia::render('workspace/settings/License', [
            'workspace' => $workspace->toPageProps(),
            'license' => [
                'state' => $status->state,
                'seats' => $status->seats,
                'installId' => $status->installId,
                'licenseId' => $status->licenseId,
                'customer' => $status->customer,
                'expiresAt' => $status->expiresAt,
            ],
            'quota' => [
                'used' => $used,
                'reserved' => $reserved,
                'limit' => $limit,
                'canReserve' => $used + $reserved < $limit,
                'over' => $used + $reserved > $limit,
            ],
        ]);
    }

    #[Audited]
    public function replace(Request $request, Workspace $workspace, LicenseRepository $licenses): RedirectResponse
    {
        $this->authorizeInstallAdmin($request, $workspace);

        // Laravel flashes input on validation failure. Never retain the pasted token.
        $token = $request->input('token');
        $request->replace([]);
        $request->query->remove('token');
        if (! is_string($token) || $token === '' || strlen($token) > 4096) {
            throw ValidationException::withMessages(['token' => __('Paste a valid license key.')]);
        }

        try {
            $status = DB::transaction(function () use ($licenses, $token, $workspace): LicenseStatus {
                MachineQuota::lock();
                $before = $licenses->status();
                $licenses->replace($token);
                $status = $licenses->status();
                Activity::record($workspace, 'workspace.license_add', $status->customer ?? $status->licenseId, meta: [
                    'previous_seats' => $before->seats,
                    'seats' => $status->seats,
                    'expires_at' => $status->expiresAt,
                ]);

                return $status;
            });
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([
                'token' => __('That license key is not valid for this install, or it has expired.'),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('License added. This install allows :count machines.', ['count' => $status->seats]),
        ]);

        return back();
    }

    #[Audited]
    public function remove(Request $request, Workspace $workspace, LicenseRepository $licenses): RedirectResponse
    {
        $this->authorizeInstallAdmin($request, $workspace);

        $before = DB::transaction(function () use ($licenses, $workspace): LicenseStatus {
            MachineQuota::lock();
            $before = $licenses->status();
            if ($before->state !== LicenseStatus::FREE) {
                $licenses->remove();
                Activity::record($workspace, 'workspace.license_remove', $before->customer ?? $before->licenseId, meta: [
                    'previous_seats' => $before->seats, 'seats' => LicenseStatus::FREE_SEATS,
                ]);
            }

            return $before;
        });

        if ($before->state === 'free') {
            AuditContext::nothingChanged();
            Inertia::flash('toast', [
                'type' => 'info',
                'message' => __('There was no license to remove.'),
            ]);

            return back();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('License removed. Existing machines keep running.'),
        ]);

        return back();
    }

    private function authorizeInstallAdmin(Request $request, Workspace $workspace): void
    {
        abort_unless(
            Edition::installAdmin($request->user(), $workspace)
            && ! Impersonation::active($request),
            404,
        );
    }
}
