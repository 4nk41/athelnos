<?php

use App\Exceptions\MachineLimitReached;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Licensing\LicenseRepository;
use App\Support\Licensing\MachineQuota;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoMachinesSeeder;

test('demo machine seeder fills a workspace without lowering the production seat limit', function () {
    config(['athelnos.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    app()->forgetInstance(MachineQuota::class);
    app(LicenseRepository::class)->remove();

    $workspace = Workspace::factory()->create();

    $this->seed(DemoMachinesSeeder::class);

    expect($workspace->machines()->count())->toBe(18)
        ->and(app(MachineQuota::class)->used())->toBe(18)
        ->and(app(MachineQuota::class)->limit())->toBe(2);

    expect(fn () => Machine::factory()->for($workspace)->create())
        ->toThrow(MachineLimitReached::class);
});

test('database seeder never creates the development user in production', function () {
    $original = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        $this->seed(DatabaseSeeder::class);

        expect(User::where('email', 'test@example.com')->exists())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn () => $original);
    }
});

test('database seeder still creates the development user outside production', function () {
    $this->seed(DatabaseSeeder::class);

    expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
});
