<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\Docs\DocsLibrary;
use Inertia\Testing\AssertableInertia as Assert;

test('account security is personal and workspace security policies have their own page', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('workspace.settings.security', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/Security')
            ->where('workspace.slug', $workspace->slug)
            ->has('passwordRules')
            ->has('connectedAccounts')
            ->has('securityEvents')
            ->missing('requireTwoFactor')
            ->missing('emailDomains')
            ->missing('googleSignIn'));

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('workspace.settings.workspace-security', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/WorkspaceSecurity')
            ->where('workspace.slug', $workspace->slug)
            ->where('canManageSettings', true)
            ->where('requireTwoFactor', false)
            ->has('withoutTwoFactor')
            ->missing('passwordRules')
            ->missing('connectedAccounts'));

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('workspace.settings.access', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/WorkspaceSecurity'));
});

test('members who cannot manage settings get no workspace policy controls', function () {
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('workspace.settings.workspace-security', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/WorkspaceSecurity')
            ->where('canManageSettings', false)
            ->where('emailDomains', null)
            ->where('googleSignIn', null)
            ->where('withoutTwoFactor', []));
});

test('profile uses shared props in both layouts and saving stays in the workspace', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Profile')
            ->where('workspace', null)
            ->where('notifications', null)
            ->has('deleteAccount.email')
            ->has('deleteAccount.goes')
            ->has('deleteAccount.blocking'));

    $this->actingAs($owner)
        ->get(route('workspace.settings.profile', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/Profile')
            ->where('workspace.slug', $workspace->slug)
            ->has('notifications.alertEmails')
            ->has('notifications.weeklySummary')
            ->has('deleteAccount.email'));

    $this->actingAs($owner)
        ->from(route('workspace.settings.profile', $workspace->slug))
        ->patch(route('profile.update'), [
            'name' => 'Workspace Name',
            'email' => $owner->email,
            'current_password' => 'password',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('workspace.settings.profile', $workspace->slug));

    expect($owner->fresh()->name)->toBe('Workspace Name');
});

test('people can change their notification choices and theming from the canonical pages', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)
        ->put(route('workspace.settings.notifications', $workspace->slug), [
            'alert_emails' => 'problems',
            'weekly_summary' => false,
        ])
        ->assertSessionHasNoErrors();

    $pivot = $workspace->members()->withPivot(['alert_emails', 'weekly_summary'])->whereKey($owner->id)->first()?->pivot;
    expect($pivot?->alert_emails)->toBe('problems')
        ->and((bool) $pivot?->weekly_summary)->toBeFalse();

    $this->actingAs($owner)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('settings/Appearance'));

    $this->actingAs($owner)
        ->get(route('workspace.settings.appearance', $workspace->slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('workspace/settings/Appearance'));

    $this->actingAs($owner)
        ->from(route('workspace.settings.appearance', $workspace->slug))
        ->put(route('nav-layout.update'), ['layout' => 'top'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('workspace.settings.appearance', $workspace->slug));

    expect($owner->fresh()->nav_layout)->toBe('top');
});

test('account and workspace settings pages share canonical components instead of copied templates', function () {
    $root = resource_path('js');

    $wrappers = [
        'pages/settings/Profile.vue' => 'ProfileSettings',
        'pages/workspace/settings/Profile.vue' => 'ProfileSettings',
        'pages/settings/Appearance.vue' => 'AppearanceSettings',
        'pages/workspace/settings/Appearance.vue' => 'AppearanceSettings',
        'pages/settings/Security.vue' => 'SecuritySettings',
        'pages/workspace/settings/Security.vue' => 'SecuritySettings',
    ];

    foreach ($wrappers as $wrapper => $component) {
        $contents = (string) file_get_contents($root.'/'.$wrapper);

        expect($contents)
            ->toContain("@/components/settings/{$component}.vue")
            ->not->toContain("trans('Your emails from this workspace')")
            ->not->toContain('<Form')
            ->not->toContain('<ManageTwoFactor');
    }

    foreach ([
        'components/settings/ProfileSettings.vue',
        'components/settings/AppearanceSettings.vue',
        'components/settings/SecuritySettings.vue',
        'components/settings/types.ts',
        'pages/workspace/settings/WorkspaceSecurity.vue',
    ] as $file) {
        expect($root.'/'.$file)->toBeFile();
    }

    expect(file_exists($root.'/components/AppearanceTabs.vue'))->toBeFalse()
        ->and(file_exists($root.'/components/NavLayoutTabs.vue'))->toBeFalse();

    $appearance = (string) file_get_contents($root.'/components/settings/AppearanceSettings.vue');
    expect($appearance)
        ->toContain("\$t('Color mode')")
        ->toContain("\$t('Navigation layout')")
        ->toContain("['light', 'Light']")
        ->toContain("['dark', 'Dark']")
        ->toContain("['system', 'System']")
        ->toContain("['sidebar', 'Sidebar']")
        ->toContain("['top', 'Top']")
        ->not->toContain("\$t('Theme')");

    $security = (string) file_get_contents($root.'/components/settings/SecuritySettings.vue');
    expect($security)
        ->toContain('<ManageTwoFactor')
        ->toContain('<ManagePasskeys')
        ->toContain('<ConnectedAccounts')
        ->not->toContain('Require two-factor sign-in');

    $workspaceSecurity = (string) file_get_contents($root.'/pages/workspace/settings/WorkspaceSecurity.vue');
    expect($workspaceSecurity)
        ->toContain('Require two-factor sign-in')
        ->toContain('<VerifiedDomains')
        ->toContain('<SingleSignOn')
        ->not->toContain('<ManageTwoFactor')
        ->not->toContain('<ManagePasskeys');

    $legacySecurity = (string) file_get_contents($root.'/pages/workspace/settings/Security.vue');
    expect($legacySecurity)
        ->toContain('legacyWorkspaceSections')
        ->toContain("'workspace-security'")
        ->toContain("'verified-domains'")
        ->toContain('settings.workspaceSecurity')
        ->toContain('replace: true');
});

test('settings navigation is route-aware, permanently visible and unambiguous', function () {
    $root = resource_path('js');
    $nav = (string) file_get_contents($root.'/components/workspace/settingsNav.ts');
    $sidebar = (string) file_get_contents($root.'/components/workspace/settings/SettingsSidebar.vue');
    $mobile = (string) file_get_contents($root.'/components/workspace/settings/SettingsMobileNav.vue');

    expect($nav)
        ->toContain('routePath(page.url)')
        ->toContain('isCurrent(href, currentPath)')
        ->toContain('key: `route:${name}:${routePath(href)}`')
        ->not->toContain('component ===')
        ->not->toContain('inSidebar: group.items.some')
        ->toContain("trans('Your account')")
        ->toContain("trans('Custom theme')")
        ->toContain("trans('Workspace security')")
        ->toContain("anchor: 'color-mode'")
        ->toContain("anchor: 'navigation-layout'")
        ->toContain("anchor: 'workspace-security'")
        ->not->toContain('`workspace/settings/${name}`');

    expect($sidebar)
        ->toContain(':key="link.key"')
        ->not->toContain(':key="link.href"');

    expect($mobile)
        ->toContain(':key="link.key"')
        ->not->toContain(':key="link.href"');

    $accountGroup = substr($nav, (int) strpos($nav, "key: 'account'"));
    expect($accountGroup)
        ->toContain("trans('Profile')")
        ->toContain("trans('Appearance')")
        ->toContain("trans('Security')")
        ->not->toContain("anchor: 'workspace-security'");
});

test('the account popup links straight to Security below Account settings', function () {
    $menu = (string) file_get_contents(resource_path('js/components/workspace/AccountMenu.vue'));
    $account = strpos($menu, '$t(\'Account settings\')');
    $security = strpos($menu, 'data-test="account-security-link"');

    expect($account)->not->toBeFalse()
        ->and($security)->not->toBeFalse()
        ->and($security)->toBeGreaterThan($account)
        ->and(substr($menu, (int) $security, 700))
        ->toContain('$t(\'Security\')')
        ->toContain('lock-fill')
        ->and($menu)->not->toContain("\$t('Theme')")
        ->and($menu)->toContain("\$t('Color mode')");
});

test('every docs link used by the panel resolves to a local docs page', function () {
    $docs = app(DocsLibrary::class);
    $references = [];
    $directories = [resource_path('js'), app_path(), resource_path('views'), base_path('routes')];

    foreach ($directories as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['js', 'ts', 'vue', 'php'], true)) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            preg_match_all("~['\"](/(?:guides|reference|daemon)/[a-z0-9-]+)~", $contents, $urls);
            preg_match_all("~DocsUrl::page\\(\\s*'([^']+)'\\s*,\\s*'([^']+)'~", $contents, $pages, PREG_SET_ORDER);

            foreach ($urls[1] as $url) {
                $references[$url] = $file->getPathname();
            }

            foreach ($pages as $match) {
                $references['/'.$match[1].'/'.$match[2]] = $file->getPathname();
            }
        }
    }

    expect($references)->not->toBeEmpty();

    foreach (array_keys($references) as $url) {
        [$section, $page] = array_pad(explode('/', ltrim($url, '/')), 2, '');

        expect($docs->find($section, $page))
            ->not->toBeNull("The panel links to {$url}, which has no local docs page.");
    }
});
