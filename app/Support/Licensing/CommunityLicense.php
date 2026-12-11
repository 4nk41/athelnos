<?php

namespace App\Support\Licensing;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use App\Support\Extensions\SettingsItem;

final class CommunityLicense
{
    public const string OFFICIAL_IMAGE = 'ghcr.io/4nk41/athelnos-panel';

    public static function register(Extensions $extensions): void
    {
        $extensions->addSettingsItem(new SettingsItem(
            key: 'community-license',
            label: 'License',
            icon: 'key',
            path: '/settings/license',
            group: 'workspace',
            component: 'workspace/settings/CommunityLicense',
            keywords: 'athelnos business license key community edition official image domains log storage status page',
            visible: fn (Workspace $workspace, ?User $user) => self::shown() && $user?->can('manageSettings', $workspace) === true,
        ));
    }

    public static function shown(): bool
    {
        // Self-hosted includes every Feature, so there is no paid tier to sell.
        // Restore the Edition/paidFeatures checks here if paid features return.
        return false;
    }

    /** @return list<string> */
    public static function paidFeatures(): array
    {
        return [];
    }
}
