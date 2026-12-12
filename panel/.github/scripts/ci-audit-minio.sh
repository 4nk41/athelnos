#!/usr/bin/env bash
# Exercises audit:archive and audit:verify-archive against a disposable,
# private MinIO container on the CI runner. Nothing here reaches the network
# except the runner pulling the pinned image and the loopback S3 endpoint.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$repo_root"

if [[ "${GITHUB_ACTIONS:-}" != true || -z "${RUNNER_TEMP:-}" ]]; then
    echo '::error::Run this only inside a disposable GitHub Actions runner.'
    exit 1
fi
minio_image='docker.io/pgsty/minio@sha256:b6bfe7239bfc83fb90d31612d9704d86039dd714f7904b3f1ad68f211e602372'
minio_user='ci-athelnos'
minio_password='ci-athelnos-secret'
bucket='ci-audit-archive'
work_dir="$(mktemp -d "$RUNNER_TEMP/athelnos-audit-minio.XXXXXX")"
container="${work_dir##*/}"
database="${work_dir}/audit.sqlite"

log() {
    printf '%s\n' "$*"
}

fail() {
    echo "::error::$*"
    exit 1
}

cleanup() {
    local status=$?
    docker rm -f "$container" >/dev/null 2>&1 || true
    rm -rf "$work_dir"
    exit "$status"
}
trap cleanup EXIT

log "Starting MinIO ${minio_image} as ${container} on a loopback port."
network=(-p '127.0.0.1::9000')
server=(server /data)
if [[ ${ATHELNOS_RUNNER_LOOPBACK:-} == 1 ]]; then
    network=(--network container:athelnos-runner)
    minio_address=127.0.0.1:19000
    server+=(--address "$minio_address" --console-address 127.0.0.1:19001)
fi
docker run --rm -d \
    --name "$container" "${network[@]}" \
    -e "MINIO_ROOT_USER=${minio_user}" \
    -e "MINIO_ROOT_PASSWORD=${minio_password}" \
    "$minio_image" "${server[@]}" >/dev/null
if [[ ${ATHELNOS_RUNNER_LOOPBACK:-} != 1 ]]; then
    minio_address="$(docker port "$container" 9000/tcp)"
fi
[[ "$minio_address" =~ ^127\.0\.0\.1:[0-9]+$ ]] || fail 'MinIO must publish only on a runner-local loopback port.'

ready=0
for attempt in $(seq 1 60); do
    status="$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' --max-time 2 "http://${minio_address}/minio/health/ready" || true)"
    if [[ "$status" == '200' ]]; then
        ready=1
        break
    fi

    log "Waiting for MinIO health (attempt ${attempt}/60, status ${status:-none})."
    sleep 1
done

if [[ "$ready" -ne 1 ]]; then
    docker logs "$container" || true
    fail 'MinIO did not become ready on its loopback health endpoint.'
fi

export DB_CONNECTION=sqlite
export DB_DATABASE="$database"
export DB_URL=''
export DB_FOREIGN_KEYS=true
export AWS_ACCESS_KEY_ID="$minio_user"
export AWS_SECRET_ACCESS_KEY="$minio_password"
export AWS_DEFAULT_REGION=us-east-1
export AWS_BUCKET="$bucket"
export AWS_ENDPOINT="http://${minio_address}"
export AWS_EC2_METADATA_DISABLED=true
export NO_PROXY=127.0.0.1 no_proxy=127.0.0.1
export AWS_USE_PATH_STYLE_ENDPOINT=true
export ATHELNOS_AUDIT_ARCHIVE_DISK=s3
export ATHELNOS_AUDIT_ARCHIVE_PREFIX=audit
export ATHELNOS_AUDIT_ARCHIVE_AFTER_DAYS=0
export ATHELNOS_AUDIT_ARCHIVE_BATCH=10

touch "$database"
php artisan config:clear --no-ansi >/dev/null
log 'Migrating the throwaway SQLite database.'
php artisan migrate --force --no-interaction

log 'Creating a deterministic old activity to archive.'
php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$old = now()->subDays(30)->toDateTimeString();

$userId = DB::table('users')->insertGetId([
    'name' => 'CI Audit Fixture',
    'email' => 'ci-audit-fixture@example.test',
    'password' => password_hash('not-a-real-password', PASSWORD_BCRYPT),
    'created_at' => $old,
    'updated_at' => $old,
]);

$workspaceId = DB::table('workspaces')->insertGetId([
    'owner_id' => $userId,
    'name' => 'CI Audit Workspace',
    'slug' => 'ci-audit-fixture',
    'created_at' => $old,
    'updated_at' => $old,
]);

DB::table('activities')->insert([
    'workspace_id' => $workspaceId,
    'action' => 'ci.audit_fixture',
    'subject' => 'deterministic old activity',
    'created_at' => $old,
]);

fwrite(STDOUT, "Created CI audit fixture for workspace {$workspaceId}.\n");
PHP

log 'Creating a private bucket with versioning enabled.'
php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';

use Aws\S3\S3Client;

try {
    $client = new S3Client([
        'version' => 'latest',
        'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
        'endpoint' => getenv('AWS_ENDPOINT'),
        'use_path_style_endpoint' => true,
        'credentials' => [
            'key' => getenv('AWS_ACCESS_KEY_ID'),
            'secret' => getenv('AWS_SECRET_ACCESS_KEY'),
        ],
    ]);

    $bucket = (string) getenv('AWS_BUCKET');
    $client->createBucket(['Bucket' => $bucket]);
    $client->putBucketVersioning([
        'Bucket' => $bucket,
        'VersioningConfiguration' => ['Status' => 'Enabled'],
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "Could not prepare the MinIO bucket: {$e->getMessage()}\n");

    exit(1);
}

fwrite(STDOUT, "Bucket {$bucket} is private and versioned.\n");
PHP

archive_snapshot() {
    php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Aws\S3\S3Client;
use Illuminate\Support\Facades\DB;

$archive = DB::table('audit_archives')->orderBy('id')->first();

if ($archive === null) {
    fwrite(STDERR, "No audit archive row exists.\n");

    exit(1);
}

try {
    $client = new S3Client([
        'version' => 'latest',
        'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
        'endpoint' => getenv('AWS_ENDPOINT'),
        'use_path_style_endpoint' => true,
        'credentials' => [
            'key' => getenv('AWS_ACCESS_KEY_ID'),
            'secret' => getenv('AWS_SECRET_ACCESS_KEY'),
        ],
    ]);

    $bucket = (string) getenv('AWS_BUCKET');
    $head = $client->headObject(['Bucket' => $bucket, 'Key' => $archive->path]);
    $versions = $client->listObjectVersions(['Bucket' => $bucket]);
    $objects = $client->listObjectsV2(['Bucket' => $bucket]);
    $versioning = $client->getBucketVersioning(['Bucket' => $bucket]);
} catch (Throwable $e) {
    fwrite(STDERR, "Could not inspect the MinIO object: {$e->getMessage()}\n");

    exit(1);
}

$snapshot = [
    'archive_count' => (int) DB::table('audit_archives')->count(),
    'id' => (int) $archive->id,
    'from_id' => (int) $archive->from_id,
    'through_id' => (int) $archive->through_id,
    'path' => (string) $archive->path,
    'sha256' => (string) $archive->sha256,
    'bytes' => (int) $archive->bytes,
    'etag' => (string) $head->get('ETag'),
    'content_length' => (int) $head->get('ContentLength'),
    'objects' => count($objects->get('Contents') ?? []),
    'versions' => count($versions->get('Versions') ?? []),
    'delete_markers' => count($versions->get('DeleteMarkers') ?? []),
    'versioning' => (string) ($versioning->get('Status') ?? ''),
];

fwrite(STDOUT, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
PHP
}

log 'Archiving the fixture.'
first_output="$(php artisan audit:archive --no-interaction)"
printf '%s\n' "$first_output"

if ! grep -Fq 'Archived 1 entries' <<< "$first_output"; then
    fail 'The first audit:archive run did not upload exactly one entry.'
fi

before="$(archive_snapshot)"

object_path="$(jq -er '.path' <<< "$before")" || fail 'Could not read the archived object path.'
unsigned_status="$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' --head --max-time 5 "$AWS_ENDPOINT/${bucket}/${object_path}" || true)"

if [[ "$unsigned_status" != '403' ]]; then
    fail "An unsigned HEAD for the private object returned ${unsigned_status:-no response}, expected 403."
fi

log 'Verifying the archive JSON.'
verify_json="$(php artisan audit:verify-archive --json --no-interaction)"
printf '%s\n' "$verify_json"

if ! printf '%s\n' "$verify_json" | jq -e '
    .ok == true and
    .checked == 1 and
    .passed == 1 and
    .failed == 0 and
    (.archives | length) == 1 and
    .archives[0].ok == true
' >/dev/null; then
    fail 'audit:verify-archive did not report exactly one checked and one passed archive.'
fi

log 'Running audit:archive a second time.'
second_output="$(php artisan audit:archive --no-interaction)"
printf '%s\n' "$second_output"

if ! grep -Fq 'Nothing to archive' <<< "$second_output"; then
    fail 'The second audit:archive run did not report "Nothing to archive".'
fi

after="$(archive_snapshot)"

if ! jq -e --slurp '
    length == 2 and
    .[0] == .[1] and
    .[1].archive_count == 1 and
    .[1].objects == 1 and
    .[1].versions == 1 and
    .[1].delete_markers == 0 and
    .[1].versioning == "Enabled"
' <(printf '%s\n' "$before") <(printf '%s\n' "$after") >/dev/null; then
    printf 'Before: %s\nAfter: %s\n' "$before" "$after" >&2
    fail 'The archive object or cursor changed on the second run.'
fi

log 'Checking the source activity still exists.'
php <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$activity = DB::table('activities')->where('action', 'ci.audit_fixture')->first();
$archive = DB::table('audit_archives')->orderBy('id')->first();

if ($activity === null || $archive === null) {
    fwrite(STDERR, "The fixture activity or archive row is missing.\n");

    exit(1);
}

if ((int) $activity->id !== (int) $archive->from_id || (int) $activity->id !== (int) $archive->through_id) {
    fwrite(STDERR, "The archived range does not match the fixture activity.\n");

    exit(1);
}

fwrite(STDOUT, "OK: source activity #{$activity->id} still exists.\n");
PHP

log 'MinIO audit archive gate passed.'
