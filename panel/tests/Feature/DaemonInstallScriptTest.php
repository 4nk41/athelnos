<?php

test('the installer points at this panel and its release feed', function () {
    config()->set('daemon.install_url', 'https://panel.example.com/install.sh');
    config()->set('daemon.panel_url', 'https://panel.example.com/');
    config()->set('daemon.releases_url', 'https://releases.example.com');

    $script = $this->get('/install.sh')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    expect($script)->toStartWith("#!/usr/bin/env bash\n")
        ->toContain('curl -fsSL https://panel.example.com/install.sh | sudo bash -s -- --token=ENROL_TOKEN')
        ->toContain('PANEL="${ATHELNOS_PANEL:-https://panel.example.com}"')
        ->toContain('RELEASES="${ATHELNOS_RELEASES:-https://releases.example.com}"')
        ->not->toContain('__ATHELNOS_')
        ->not->toContain('athelnos.com');
});

test('the installer trusts the panel CA for releases served by that panel', function () {
    $script = $this->get('/install.sh')->assertOk()->getContent();

    expect($script)
        ->toContain('RELEASE_CURL+=(--cacert "$PANEL_CA")')
        ->toContain('"${RELEASE_CURL[@]}" -o "$TMP/$ASSET" "$URL"')
        ->toContain('"${RELEASE_CURL[@]}" -o "$TMP/SHA256SUMS"');
});

test('non-https installer addresses are left out and refused by the script', function () {
    config()->set('daemon.install_url', 'http://panel.example.com/install.sh');
    config()->set('daemon.panel_url', 'http://panel.example.com');
    config()->set('daemon.releases_url', 'http://releases.example.com');

    $script = $this->get('/install.sh')->assertOk()->getContent();

    expect($script)
        ->toContain('PANEL="${ATHELNOS_PANEL:-}"')
        ->toContain('RELEASES="${ATHELNOS_RELEASES:-}"')
        ->toContain('the panel address must use https://')
        ->toContain('the release feed must use https://')
        ->not->toContain('http://panel.example.com')
        ->not->toContain('http://releases.example.com');
});

test('an address that could break out of the script is left out, so it asks for --panel', function () {
    config()->set('daemon.panel_url', 'https://x.example.com/"; rm -rf / #');

    expect($this->get('/install.sh')->assertOk()->getContent())
        ->toContain('PANEL="${ATHELNOS_PANEL:-}"')
        ->toContain('[ -n "$PANEL" ] || fail "no panel address.');
});

test('a package can serve its own installer', function () {
    $own = tempnam(sys_get_temp_dir(), 'install');
    file_put_contents($own, "#!/bin/sh\necho ours\n");
    config()->set('daemon.install_script', $own);

    expect($this->get('/install.sh')->assertOk()->getContent())->toBe("#!/bin/sh\necho ours\n");
});

test('the installer checks the release signature with this panel’s key before installing', function () {
    config()->set('daemon.release_pubkey', str_repeat('AB', 32));

    $script = $this->get('/install.sh')->assertOk()->getContent();

    expect($script)->toContain('RELEASE_KEY="'.str_repeat('ab', 32).'"')
        ->and(strpos($script, 'openssl pkeyutl -verify'))->toBeLessThan(strpos($script, 'install -m 0755'));
});

test('a release key that isn’t one is left out of the installer', function () {
    config()->set('daemon.release_pubkey', 'ab"; rm -rf / #');

    expect($this->get('/install.sh')->assertOk()->getContent())->toContain('RELEASE_KEY=""');
});
