<?php

use App\Models\Workspace;
use App\Support\Integrations\Grafana\GrafanaDashboards;

test('the Grafana dashboard gives each query target a lettered ref id', function () {
    $workspace = new Workspace(['name' => 'Acme', 'slug' => 'acme']);
    $dashboard = GrafanaDashboards::build($workspace, ['uid' => 'prom', 'name' => 'Prometheus']);

    $network = collect($dashboard['panels'])->firstWhere('title', 'Network');

    expect(collect($network['targets'])->pluck('refId')->all())->toBe(['A', 'B']);
});
