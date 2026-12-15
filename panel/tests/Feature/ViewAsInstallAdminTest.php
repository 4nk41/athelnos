<?php

use App\Http\Controllers\GitHubAppSetupController;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Edition;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function installAdminForViewAs(): void
{
    config(['athelnos.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

test('viewing as the install owner cannot reach install administration or its props', function () {
    installAdminForViewAs();
    config()->set('athelnos.install.docker', true);

    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;
    $owner->forceFill(['is_admin' => true])->save();
    $boss = User::factory()->admin()->create();

    expect(Edition::installAdmin($owner, $workspace))->toBeTrue()
        ->and(GitHubAppSetupController::canManage($owner, $workspace))->toBeTrue();

    $this->actingAs($boss)->post(viewAsUrl($owner), ['reason' => 'Checking the install']);

    expect(Edition::installAdmin($owner, $workspace))->toBeFalse()
        ->and(GitHubAppSetupController::canManage($owner, $workspace))->toBeFalse();

    $base = $workspace->url();
    $this->getJson($base.'/settings/panel-update')->assertNotFound();
    $this->post($base.'/settings/panel-update')->assertNotFound();
    $this->post($base.'/settings/panel-update/check')->assertNotFound();
    $this->get($base.'/settings/support-bundle')->assertNotFound();
    $this->putJson($base.'/settings/panel-backups', ['frequency' => 'daily', 'time' => '01:00', 'keep' => 3])->assertNotFound();
    $this->post($base.'/settings/mail/test')->assertNotFound();
    $this->get($base.'/settings/github/app')->assertNotFound();
    $this->putJson($base.'/settings/github/app', ['app_id' => '1'])->assertNotFound();
    $this->deleteJson($base.'/settings/github/app')->assertNotFound();

    $this->get($base.'/settings/general')->assertInertia(fn (Assert $page) => $page
        ->where('panelUpdate', null)
        ->where('mailHealth', null)
        ->where('panelBackups', null)
        ->where('panelHealth', null)
        ->where('githubSetup.canSetUp', false)
        ->where('githubAppSetup', false)
        ->where('workspace.billing.machineLimit', null));

    $this->get($base)->assertInertia(fn (Assert $page) => $page
        ->where('panelUpdate', null)
        ->where('licenseMachines', null)
        ->where('workspace.billing.machineLimit', null));
});
