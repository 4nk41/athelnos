<?php

// Run directly from panel/. Each contender boots a separate panel on the same
// disposable database. Do not fork a process holding an open PDO connection.
use App\Actions\Machines\CreateJoinCommand;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Licensing\MachineQuota;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$child = isset($argv[1]);
$path = $child ? $argv[2] : sys_get_temp_dir().'/athelnos-race-'.bin2hex(random_bytes(12));
if (! $child) {
    mkdir($path, 0700);
}
$server = getenv('GITHUB_ACTIONS') === 'true' && getenv('DB_HOST') === '127.0.0.1'
    && getenv('DB_DATABASE') === 'athelnos' && in_array(getenv('DB_CONNECTION'), ['pgsql', 'mysql'], true);
if (! $server && ! $child) {
    touch($path.'/db.sqlite');
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['athelnos.edition' => 'self-hosted', 'daemon.install_ready' => true,
    'cache.default' => 'array', 'queue.default' => 'sync', 'hashing.bcrypt.rounds' => 4,
    'daemon.install_url' => 'https://panel.test/install', 'daemon.panel_url' => 'https://panel.test', 'daemon.releases_url' => 'https://panel.test/releases',
]);
Http::preventStrayRequests();
if (! $server) {
    config(['database.default' => 'race', 'database.connections.race' => [
        'driver' => 'sqlite', 'database' => $path.'/db.sqlite', 'busy_timeout' => 10000,
    ]]);
}
if ($child) {
    $workspace = Workspace::query()->findOrFail((int) $argv[1]);
    touch($path.'/'.$workspace->id);
    $deadline = time() + 20;
    while (! is_file($path.'/go')) {
        if (time() >= $deadline) {
            throw new RuntimeException('Reservation barrier timed out');
        }
        usleep(10000);
    }
    $result = app(CreateJoinCommand::class)->create($workspace, $workspace->owner);
    echo $result === null ? 'full' : 'reserved';

    return;
}

$contenders = [];
try {
    if (! $server && Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Could not migrate disposable SQLite database');
    }
    $workspaces = Workspace::factory()->count(2)->create();
    Machine::factory()->for($workspaces->first())->create();
    foreach ($workspaces as $workspace) {
        $process = new Process([PHP_BINARY, __FILE__, (string) $workspace->id, $path]);
        $process->start();
        $contenders[$workspace->id] = $process;
    }
    $deadline = time() + 20;
    foreach ($contenders as $id => $process) {
        while (! is_file($path.'/'.$id)) {
            if (! $process->isRunning() || time() >= $deadline) {
                throw new RuntimeException('Contender did not start: '.$process->getErrorOutput());
            }
            usleep(10000);
        }
    }
    touch($path.'/go');
    $results = [];
    foreach ($contenders as $process) {
        if ($process->wait() !== 0) {
            throw new RuntimeException($process->getErrorOutput().$process->getOutput());
        }
        $results[] = trim($process->getOutput());
    }
    sort($results);
    if ($results !== ['full', 'reserved'] || app(MachineQuota::class)->reserved() !== 1) {
        throw new RuntimeException('Last seat must go to exactly one workspace: '.implode(', ', $results));
    }
    echo "Last seat reserved once across workspaces.\n";
} finally {
    foreach ($contenders as $process) {
        $process->stop();
    }
    File::deleteDirectory($path);
}
