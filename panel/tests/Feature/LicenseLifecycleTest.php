<?php

use App\Actions\Machines\CreateJoinCommand;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Licensing\LicenseKeyring;
use App\Support\Licensing\LicenseRepository;
use App\Support\Licensing\MachineQuota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

test('a signed expansion expires between reservation and redemption without blocking a gateway reconnect', function () {
    Http::preventStrayRequests();
    config(['athelnos.edition' => 'self-hosted', 'daemon.install_ready' => true, 'daemon.gateway_secret' => 'test-only-gateway']);
    app()->instance(Entitlements::class, new SelfHostedEntitlements);
    $install = DB::table('install_identity')->where('id', 1)->value('install_id');
    $expiry = now()->addMinutes(5)->timestamp;
    $signer = getenv('ATHELNOS_TEST_SIGNER');
    if ($signer !== false) {
        $directory = sys_get_temp_dir().'/athelnos-signer-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        try {
            $key = $directory.'/test.key';
            $public = trim((new Process([$signer, 'keygen', '--key', $key]))->mustRun()->getOutput());
            expect(fileperms($key) & 0777)->toBe(0600);
            $token = trim((new Process([$signer, 'issue', '--key', $key, '--install-id', $install,
                '--expires-at', (string) $expiry, '--seats', '4']))->mustRun()->getOutput());
        } finally {
            File::deleteDirectory($directory);
        }
    } else {
        $pair = sodium_crypto_sign_keypair();
        $public = bin2hex(sodium_crypto_sign_publickey($pair));
        $encode = fn (string $bytes) => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $message = 'ATHELNOS1.operator-1.'.$encode(json_encode([
            'v' => 1, 'product' => 'athelnos', 'license_id' => fake()->uuid(), 'install_id' => $install,
            'iat' => now()->timestamp, 'exp' => $expiry, 'seats' => 4,
        ], JSON_THROW_ON_ERROR));
        $token = $message.'.'.$encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($pair)));
    }
    app()->instance(LicenseKeyring::class, new LicenseKeyring(['operator-1' => $public]));
    $repository = app(LicenseRepository::class);
    $repository->replace($token);
    $quota = app(MachineQuota::class);
    expect($quota->limit())->toBe(4);
    $first = Workspace::factory()->create();
    $second = Workspace::factory()->create();
    Machine::factory()->count(2)->for($first)->create();
    $machine = Machine::factory()->for($second)->create(['uid' => fake()->uuid(), 'certificate_serial' => 'a1b2c3', 'disconnected_at' => now()]);
    $join = app(CreateJoinCommand::class)->create($second, $second->owner);
    expect($quota->reserved())->toBe(1)->and($quota->canReserve())->toBeFalse();
    $this->travelTo(now()->setTimestamp($expiry));
    expect($repository->status()->state)->toBe('expired')->and($quota->limit())->toBe(2);
    $facts = ['hostname' => 'test-host', 'interfaces' => [], 'os' => 'ubuntu'];
    $this->postJson('/api/daemon/enrol', [
        'token' => $join['token'], 'csr' => 'not signed on refusal', 'daemon_version' => '0.1.0', 'protocol_majors' => [1], 'facts' => $facts,
    ])->assertForbidden()->assertJsonPath('code', 'machine_limit');
    expect($join['enrolment']->refresh()->used_at)->toBeNull()->and($quota->used())->toBe(3);
    $this->postJson('/api/gateway/hello', [
        'serial' => $machine->certificate_serial,
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.1.0', 'supported_majors' => [1], 'facts' => $facts],
    ], ['X-Gateway-Secret' => 'test-only-gateway'])->assertOk()->assertJsonPath('ack.major', 1);
    expect($machine->refresh()->disconnected_at)->toBeNull()->and($quota->used())->toBe(3);
    $repository->remove();
    expect($quota->canReserve())->toBeFalse();
    Http::assertNothingSent();
});
