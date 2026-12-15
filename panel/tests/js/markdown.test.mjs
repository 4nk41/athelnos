import assert from 'node:assert/strict';
import test from 'node:test';
import {
    allowed,
    forbiddenAttributes,
} from '../../resources/js/lib/markdown.ts';

function at(href) {
    const url = new URL(href);
    globalThis.window = {
        location: {
            href: url.href,
            origin: url.origin,
            hostname: url.hostname,
            host: url.host,
        },
    };
}

await test('untrusted markdown strips page-styling attributes', () => {
    const trusted = forbiddenAttributes();
    assert.ok(!trusted.includes('class'));
    assert.ok(!trusted.includes('id'));
    assert.ok(!trusted.includes('name'));

    const untrusted = forbiddenAttributes(true);
    for (const attribute of [
        'style',
        'srcset',
        'background',
        'poster',
        'class',
        'id',
        'name',
    ]) {
        assert.ok(untrusted.includes(attribute), attribute);
    }
});

await test('link policy allows the exact current origin and explicit ports', () => {
    at('https://panel.example.com:8443/app');
    assert.equal(allowed('/machines/1'), true);
    assert.equal(allowed('https://panel.example.com:8443/settings'), true);
    assert.equal(allowed('https://panel.example.com/settings'), false);
    assert.equal(allowed('https://panel.example.com:9443/settings'), false);
});

await test('link policy allows intended docs and status hosts, not other subdomains', () => {
    at('https://panel.example.com/app');
    assert.equal(allowed('https://docs.example.com/guides'), true);
    assert.equal(allowed('https://status.example.com/guides'), true);
    assert.equal(allowed('https://docs.panel.example.com/guides'), true);
    assert.equal(allowed('https://evil.example.com/guides'), false);
    assert.equal(allowed('https://docs.example.com.evil.test/guides'), false);
    assert.equal(allowed('https://docs.other.test/guides'), false);
    assert.equal(allowed('http://docs.example.com/guides'), false);

    at('https://app.example.co.uk/app');
    assert.equal(allowed('https://docs.example.co.uk/guides'), true);
    assert.equal(allowed('https://docs.co.uk/guides'), false);
    assert.equal(allowed('https://evil.co.uk/guides'), false);
});

await test('link policy allows HTTP loopback development hosts', () => {
    at('https://panel.example.com/app');
    assert.equal(allowed('http://localhost:5173/'), true);
    assert.equal(allowed('http://127.0.0.1:8000/'), true);
    assert.equal(allowed('http://[::1]:8000/'), true);
    assert.equal(allowed('http://localhost.evil.test/'), false);
    assert.equal(allowed('http://127.evil.test/'), false);
    assert.equal(allowed('http://128.0.0.1/'), false);

    at('http://localhost:8000/app');
    assert.equal(allowed('/settings'), true);
    assert.equal(allowed('http://localhost:5173/other'), true);
});

await test('link policy handles IP hosts without treating other IPs or ports as local', () => {
    at('http://192.168.1.20:8000/dashboard');
    assert.equal(allowed('/machines/1'), true);
    assert.equal(allowed('http://192.168.1.20:8000/settings'), true);
    assert.equal(allowed('http://192.168.1.20:9000/settings'), false);
    assert.equal(allowed('https://192.168.1.20/dashboard'), false);
    assert.equal(allowed('https://192.168.1.21/dashboard'), false);
});

await test('link policy treats cross-origin links and unsafe schemes as external', () => {
    at('https://panel.example.com/app');
    assert.equal(allowed('https://example.com/'), false);
    assert.equal(allowed('https://panel.example.com.evil.test/'), false);
    assert.equal(allowed('//evil.test/'), false);
    assert.equal(allowed('javascript:alert(1)'), false);
    assert.equal(allowed('mailto:support@example.com'), true);
});
