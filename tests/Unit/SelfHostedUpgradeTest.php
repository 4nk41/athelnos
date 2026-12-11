<?php

function selfHostedUpgradeDir(): string
{
    $dir = sys_get_temp_dir().'/athelnos-upgrade-'.bin2hex(random_bytes(6));
    mkdir($dir.'/bin', 0700, true);
    file_put_contents($dir.'/compose.yaml', "services: {}\n");

    return $dir;
}

function selfHostedUpgradeFakeDocker(string $dir, bool $failDatabase, bool $failPull): void
{
    $script = <<<'BASH'
#!/usr/bin/env bash
printf '%s %s\n' "${ATHELNOS_IMAGE:-unset}" "$*" >> __LOG__
if [ "${1:-}" = "compose" ]; then
    shift
    if [ "${1:-}" = "--project-directory" ]; then shift 2; fi
    case "${1:-}" in
        exec)
            service="${3:-}"
            shift 3 || true
            if [ "$service" = "db" ]; then
                if [ __FAIL_DATABASE__ = 1 ]; then exit 1; fi
                printf 'database\n'
            elif [ "$service" = "web" ]; then
                if [ "${1:-}" = "tar" ]; then printf 'storage\n'; fi
            fi
            ;;
        pull)
            if [ __FAIL_PULL__ = 1 ]; then exit 1; fi
            ;;
    esac
    exit 0
fi
exit 0
BASH;
    $script = str_replace(
        ['__LOG__', '__FAIL_DATABASE__', '__FAIL_PULL__'],
        [escapeshellarg($dir.'/docker.log'), $failDatabase ? '1' : '0', $failPull ? '1' : '0'],
        $script
    );
    file_put_contents($dir.'/bin/docker', $script);
    chmod($dir.'/bin/docker', 0755);
}

/** @param  list<string>  $arguments */
function selfHostedUpgradeRun(string $dir, array $arguments): array
{
    $panel = dirname(__DIR__, 2).'/docker/self-hosted/athelnos-panel';
    $process = proc_open(
        array_merge(['bash', $panel], $arguments),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $dir,
        ['PATH' => $dir.'/bin:'.getenv('PATH'), 'ATHELNOS_DIR' => $dir, 'HOME' => $dir]
    );
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'output' => $output];
}

function selfHostedUpgradeRemove(string $dir): void
{
    exec('rm -rf '.escapeshellarg($dir));
}

test('a failed backup leaves .env and any earlier backup exactly as they were', function () {
    $dir = selfHostedUpgradeDir();
    $original = "APP_KEY=base64:test\nATHELNOS_IMAGE=ghcr.io/4nk41/athelnos-panel:1.0.0\n";
    file_put_contents($dir.'/.env', $original);
    mkdir($dir.'/backups/2000-01-01-000000', 0700, true);
    file_put_contents($dir.'/backups/2000-01-01-000000/env', $original);
    selfHostedUpgradeFakeDocker($dir, failDatabase: true, failPull: false);

    try {
        $result = selfHostedUpgradeRun($dir, ['upgrade', '2.0.0']);

        expect($result['output'])->toContain("couldn't dump the database")
            ->and($result['code'])->not->toBe(0)
            ->and(file_get_contents($dir.'/.env'))->toBe($original)
            ->and(file_get_contents($dir.'/backups/2000-01-01-000000/env'))->toBe($original)
            ->and(file_get_contents($dir.'/docker.log'))->not->toContain('pull');
    } finally {
        selfHostedUpgradeRemove($dir);
    }
});

test('a failed pull leaves .env and the backup on the old image', function (array $arguments, string $original, string $target) {
    $dir = selfHostedUpgradeDir();
    file_put_contents($dir.'/.env', $original);
    selfHostedUpgradeFakeDocker($dir, failDatabase: false, failPull: true);

    try {
        $result = selfHostedUpgradeRun($dir, $arguments);
        $backups = glob($dir.'/backups/*', GLOB_ONLYDIR);

        $docker = file_get_contents($dir.'/docker.log');
        expect($result['output'])->toContain("couldn't pull $target")
            ->and($result['code'])->not->toBe(0)
            ->and(file_get_contents($dir.'/.env'))->toBe($original)
            ->and($backups)->toHaveCount(1)
            ->and(file_get_contents($backups[0].'/env'))->toBe($original)
            ->and(file_get_contents($dir.'/compose.yaml'))->toBe("services: {}\n")
            ->and($docker)->toContain("unset compose --project-directory $dir exec -T db pg_dump")
            ->and($docker)->toContain("$target compose --project-directory $dir pull");
    } finally {
        selfHostedUpgradeRemove($dir);
    }
})->with([
    'manual version' => [['upgrade', '2.0.0'], "APP_KEY=base64:test\nATHELNOS_IMAGE=ghcr.io/4nk41/athelnos-panel:1.0.0\n", 'ghcr.io/4nk41/athelnos-panel:2.0.0'],
    'unversioned' => [['upgrade'], "APP_KEY=base64:test\nATHELNOS_IMAGE=ghcr.io/4nk41/athelnos-panel:1.0.0\n", 'ghcr.io/4nk41/athelnos-panel:1.0.0'],
    'image unset' => [['upgrade', '2.0.0'], "APP_KEY=base64:test\n", 'ghcr.io/4nk41/athelnos-panel:2.0.0'],
]);
