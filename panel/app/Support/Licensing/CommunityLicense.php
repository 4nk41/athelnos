<?php

namespace App\Support\Licensing;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use App\Support\Extensions\SettingsItem;

final class CommunityLicense
{
    public const string OFFICIAL_IMAGE = 'ghcr.io/4nk41/athelnos-panel';

    public static function register(Extensions $extensions): void
    {
        $extensions->addSettingsItem(new SettingsItem(
            key: 'license',
            label: 'License',
            icon: 'key',
            path: '/settings/license',
            group: 'workspace',
            component: 'workspace/settings/License',
            keywords: 'athelnos license key seats machines install uuid expiry',
            visible: fn (Workspace $workspace, ?User $user) => self::shown()
                && Edition::installAdmin($user, $workspace)
                && ! Impersonation::active(request()),
        ));
    }

    public static function shown(): bool
    {
        return Edition::selfHosted();
    }

    /** @return list<string> */
    public static function paidFeatures(): array
    {
        return [];
    }
}
