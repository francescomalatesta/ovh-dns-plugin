<?php

use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\RecordName;

test('apex names become an empty subdomain', function (string $name) {
    expect(RecordName::toSubDomain($name, 'example.it'))->toBe('');
})->with(['@', '', 'example.it', 'example.it.', 'EXAMPLE.it', ' example.it ']);

test('fqdn names inside the zone become relative', function (string $name, string $expected) {
    expect(RecordName::toSubDomain($name, 'example.it'))->toBe($expected);
})->with([
    ['app.example.it', 'app'],
    ['app.example.it.', 'app'],
    ['_acme-challenge.example.it', '_acme-challenge'],
    ['a.b.example.it', 'a.b'],
    ['WWW.Example.IT', 'www'],
]);

test('relative names are kept as they are', function (string $name, string $expected) {
    expect(RecordName::toSubDomain($name, 'example.it'))->toBe($expected);
})->with([
    ['www', 'www'],
    ['_acme-challenge', '_acme-challenge'],
    ['a.b', 'a.b'],
]);

test('a name that only ends with the zone string is not treated as inside the zone', function () {
    expect(RecordName::toSubDomain('notexample.it', 'example.it'))->toBe('notexample.it');
});

test('subdomains are expanded to fqdn', function (?string $subDomain, string $expected) {
    expect(RecordName::toFqdn($subDomain, 'example.it'))->toBe($expected);
})->with([
    [null, 'example.it'],
    ['', 'example.it'],
    ['www', 'www.example.it'],
    ['_acme-challenge', '_acme-challenge.example.it'],
    ['A.B', 'a.b.example.it'],
]);
