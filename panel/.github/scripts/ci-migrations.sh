#!/usr/bin/env bash
# Runs the migration gate against a throwaway CI database. The workflow passes
# explicit DB_* values for a PostgreSQL or MySQL service container; the script
# never falls back to a developer's local database.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$repo_root"

if [[ "${GITHUB_ACTIONS:-}" != true || "${DB_HOST:-}" != 127.0.0.1 || "${DB_DATABASE:-}" != athelnos ]]; then
    echo '::error::Run this only against the disposable GitHub Actions loopback database.'
    exit 1
fi
export DB_URL='' DB_SOCKET=''

required=(DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD)
for name in "${required[@]}"; do
    if [[ -z "${!name+x}" ]]; then
        echo "::error::${name} must be set explicitly for the CI migration gate."
        exit 1
    fi
done

case "$DB_CONNECTION" in
    pgsql|mysql) ;;
    *)
        echo "::error::ci-migrations.sh expects DB_CONNECTION pgsql or mysql, got '${DB_CONNECTION}'."
        exit 1
        ;;
esac

if [[ ! "$DB_PORT" =~ ^[0-9]+$ || -z "$DB_USERNAME" || -z "$DB_PASSWORD" ]]; then
    echo '::error::The throwaway database port and credentials must be nonempty.'
    exit 1
fi
php artisan config:clear --no-ansi

drill_migration='2026_12_10_000000_add_drill_columns_to_backups'
drill_file="database/migrations/${drill_migration}.php"
drill_columns=(drill_job_id drill_state drill_error drill_report drilled_at drilled_by)

log() {
    printf '%s\n' "$*"
}

fail() {
    echo "::error::$*"
    exit 1
}

wait_for_database() {
    local attempts="${DB_WAIT_ATTEMPTS:-60}"
    local delay="${DB_WAIT_DELAY:-2}"
    local attempt

    for ((attempt = 1; attempt <= attempts; attempt++)); do
        if php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

try {
    Illuminate\Support\Facades\DB::connection()->getPdo();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
PHP
        then
            log "Connected to ${DB_CONNECTION} at ${DB_HOST}:${DB_PORT}/${DB_DATABASE}."
            return 0
        fi

        log "Waiting for ${DB_CONNECTION} at ${DB_HOST}:${DB_PORT} (attempt ${attempt}/${attempts})."
        sleep "$delay"
    done

    fail "Could not connect to ${DB_CONNECTION} at ${DB_HOST}:${DB_PORT}/${DB_DATABASE} with the app credentials."
}

assert_schema() {
    local expectation="$1"

    CI_EXPECT="$expectation" \
    CI_DRILL_MIGRATION="$drill_migration" \
    CI_DRILL_COLUMNS="${drill_columns[*]}" \
    php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$expectation = (string) getenv('CI_EXPECT');
$drill = (string) getenv('CI_DRILL_MIGRATION');
$columns = preg_split('/\s+/', trim((string) getenv('CI_DRILL_COLUMNS')));
$failures = [];

$assert = function (bool $ok, string $message) use (&$failures): void {
    if ($ok) {
        fwrite(STDOUT, "OK: {$message}\n");

        return;
    }

    $failures[] = $message;
};

switch ($expectation) {
    case 'empty':
        $assert(
            ! Schema::hasTable('migrations') || DB::table('migrations')->count() === 0,
            'no migrations are applied before the gate'
        );
        $assert(! Schema::hasTable('backups'), 'backups table is absent before the gate');
        break;

    case 'migrated':
        $assert(Schema::hasTable('migrations'), 'migrations table exists');
        $assert(DB::table('migrations')->where('migration', $drill)->exists(), "{$drill} is recorded");
        $assert(Schema::hasTable('backups'), 'backups table exists');
        foreach ($columns as $column) {
            $assert(Schema::hasColumn('backups', $column), "backups.{$column} exists");
        }
        break;

    case 'full-rollback':
        $assert(Schema::hasTable('migrations'), 'migrations table exists');
        $assert(DB::table('migrations')->count() === 0, 'zero migrations remain after the full rollback');
        $assert(! Schema::hasTable('backups'), 'backups table is absent after the full rollback');
        break;

    case 'drill-rolled-back':
        $assert(Schema::hasTable('migrations'), 'migrations table exists');
        $assert(
            ! DB::table('migrations')->where('migration', $drill)->exists(),
            "{$drill} is not recorded after its rollback"
        );
        $assert(Schema::hasTable('backups'), 'backups table still exists');
        foreach ($columns as $column) {
            $assert(! Schema::hasColumn('backups', $column), "backups.{$column} is absent after the rollback");
        }
        break;

    default:
        $failures[] = "unknown schema expectation [{$expectation}]";
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "ASSERT FAILED: {$failure}\n");
    }

    exit(1);
}
PHP
}

drill_migration_batch() {
    CI_DRILL_MIGRATION="$drill_migration" php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$drill = (string) getenv('CI_DRILL_MIGRATION');
$batch = (int) DB::table('migrations')->where('migration', $drill)->value('batch');
if ($batch < 1 || DB::table('migrations')->where('batch', $batch)->count() !== 1) {
    fwrite(STDERR, "{$drill} is not in its own batch.\n");

    exit(1);
}

fwrite(STDOUT, (string) $batch);
PHP
}

wait_for_database
assert_schema empty

log "Running the initial migration on ${DB_CONNECTION}."
php artisan migrate --force --no-interaction

log "Migration status on ${DB_CONNECTION}:"
status_output="$(php artisan migrate:status --no-interaction --no-ansi)"
printf '%s\n' "$status_output"

if ! grep -Fq "$drill_migration" <<< "$status_output"; then
    fail "migrate:status does not list ${drill_migration}."
fi

if grep -Fq 'Pending' <<< "$status_output"; then
    fail 'migrate:status still lists pending migrations after the initial migrate.'
fi

assert_schema migrated

log "Rolling back the full migration batch on ${DB_CONNECTION}."
php artisan migrate:rollback --force --no-interaction
assert_schema full-rollback

log "Re-migrating on ${DB_CONNECTION}."
php artisan migrate --force --step --no-interaction
assert_schema migrated

# --step on migrate put each migration in its own batch. Select the drill
# batch without rewriting Laravel's migration ledger or guessing its order.
drill_batch="$(drill_migration_batch)"
log "Rolling back ${drill_migration} alone (batch ${drill_batch}) on ${DB_CONNECTION}."
php artisan migrate:rollback --force --no-interaction --batch="$drill_batch" --path="$drill_file"
assert_schema drill-rolled-back

log "Re-applying ${drill_migration} on ${DB_CONNECTION}."
php artisan migrate --force --no-interaction
assert_schema migrated

log "Migration gate passed on ${DB_CONNECTION}."
APP_ENV=testing ATHELNOS_EDITION=self-hosted php tests/Support/quota-race.php
