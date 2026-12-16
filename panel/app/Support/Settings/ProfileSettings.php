<?php

namespace App\Support\Settings;

use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Models\User;
use App\Models\Workspace;

/**
 * Shared data for the canonical account-profile page, shown both in the
 * personal settings layout and inside a workspace's settings layout.
 */
final class ProfileSettings
{
    /**
     * @return array{hasPassword: bool, email: string, goes: list<string>, blocking: list<string>, support: string}
     */
    public static function deleteAccount(User $user): array
    {
        $goes = $user->ownedWorkspaces()
            ->whereDoesntHave('members', fn ($q) => $q->whereKeyNot($user->id))
            ->orderBy('name')
            ->get()
            ->map(fn (Workspace $workspace): string => $workspace->name)
            ->all();

        return [
            'hasPassword' => $user->password_set_at !== null,
            'email' => $user->email,
            'goes' => array_values($goes),
            'blocking' => ProfileDeleteRequest::sharedWorkspaces($user),
            'support' => (string) config('mail.support.address'),
        ];
    }
}
