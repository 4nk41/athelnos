<?php

use App\Support\Monitors\HostResolver;

function resolverWithDns(array $answers): HostResolver
{
    return new class($answers) extends HostResolver
    {
        public function __construct(private readonly array $answers) {}

        protected function addresses(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    };
}

test('HostResolver resolves DNS answers only, IPv4 first, without applying destination policy', function () {
    expect(resolverWithDns(['mixed.example.com' => ['2606:4700::1111', '93.184.215.14', '10.0.0.5']])->resolve('mixed.example.com'))
        ->toBe(['93.184.215.14', '10.0.0.5', '2606:4700::1111']);
});

test('HostResolver returns literal IPv4 and IPv6 addresses as single answers', function () {
    expect((new HostResolver)->resolve('8.8.8.8'))->toBe(['8.8.8.8'])
        ->and((new HostResolver)->resolve('[2606:4700::1111]'))->toBe(['2606:4700::1111'])
        ->and((new HostResolver)->resolve('127.0.0.1'))->toBe(['127.0.0.1']);
});

test('HostResolver returns an empty list when a name has no answers', function () {
    expect(resolverWithDns(['missing.example.com' => []])->resolve('missing.example.com'))->toBe([]);
});
