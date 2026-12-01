<?php

use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\RecordMapper;

function vitoRecord(array $overrides = []): array
{
    return array_merge([
        'type' => 'A',
        'name' => 'app.example.it',
        'content' => '203.0.113.10',
        'ttl' => 300,
        'proxied' => false,
        'priority' => null,
    ], $overrides);
}

function ovhRecord(array $overrides = []): array
{
    return array_merge([
        'id' => 5123456789,
        'zone' => 'example.it',
        'fieldType' => 'A',
        'subDomain' => 'app',
        'target' => '203.0.113.10',
        'ttl' => 300,
    ], $overrides);
}

describe('payload sent to OVH', function () {
    test('an A record uses a relative subdomain', function () {
        expect(RecordMapper::toOvhPayload(vitoRecord(), 'example.it'))->toBe([
            'fieldType' => 'A',
            'subDomain' => 'app',
            'target' => '203.0.113.10',
            'ttl' => 300,
        ]);
    });

    test('the apex uses an empty subdomain', function () {
        expect(RecordMapper::toOvhPayload(vitoRecord(['name' => '@']), 'example.it')['subDomain'])->toBe('');
    });

    test('Vito automatic ttl becomes the zone default', function (?int $ttl) {
        $input = vitoRecord(['ttl' => $ttl]);
        if ($ttl === null) {
            unset($input['ttl']);
        }

        expect(RecordMapper::toOvhPayload($input, 'example.it')['ttl'])->toBe(0);
    })->with([1, null]);

    test('the MX priority goes inside the target', function () {
        $payload = RecordMapper::toOvhPayload(vitoRecord([
            'type' => 'MX',
            'name' => 'example.it',
            'content' => 'mx1.mail.ovh.net',
            'priority' => 5,
        ]), 'example.it');

        expect($payload['target'])->toBe('5 mx1.mail.ovh.net.');
    });

    test('an MX without priority defaults to 10', function () {
        $payload = RecordMapper::toOvhPayload(vitoRecord(['type' => 'MX', 'content' => 'mx.example.com.']), 'example.it');

        expect($payload['target'])->toBe('10 mx.example.com.');
    });

    test('hostname targets get a trailing dot', function (string $type, string $content, string $expected) {
        expect(RecordMapper::toOvhPayload(vitoRecord(['type' => $type, 'content' => $content]), 'example.it')['target'])->toBe($expected);
    })->with([
        ['CNAME', 'target.example.com', 'target.example.com.'],
        ['CNAME', 'target.example.com.', 'target.example.com.'],
        ['NS', 'dns1.example.net', 'dns1.example.net.'],
        ['PTR', 'host.example.com', 'host.example.com.'],
        ['SRV', '10 5 5060 sip.example.com', '10 5 5060 sip.example.com.'],
    ]);

    test('TXT and A contents are sent unchanged', function (string $type, string $content) {
        expect(RecordMapper::toOvhPayload(vitoRecord(['type' => $type, 'content' => $content]), 'example.it')['target'])->toBe($content);
    })->with([
        ['TXT', 'v=spf1 include:mx.ovh.com ~all'],
        ['TXT', 'aBcD-acme_token'],
        ['A', '203.0.113.10'],
        ['AAAA', '2001:db8::1'],
        ['CAA', '0 issue "letsencrypt.org"'],
    ]);

    test('SOA records are refused', function () {
        RecordMapper::toOvhPayload(vitoRecord(['type' => 'SOA']), 'example.it');
    })->throws(InvalidArgumentException::class, 'SOA');
});

describe('record returned to Vito', function () {
    test('an A record is returned with a fqdn name', function () {
        expect(RecordMapper::fromOvh(ovhRecord(), 'example.it'))->toBe([
            'id' => '5123456789',
            'type' => 'A',
            'name' => 'app.example.it',
            'content' => '203.0.113.10',
            'ttl' => 300,
            'proxied' => false,
            'priority' => null,
            'created_on' => null,
            'modified_on' => null,
        ]);
    });

    test('the apex is returned as the zone name', function (?string $subDomain) {
        expect(RecordMapper::fromOvh(ovhRecord(['subDomain' => $subDomain]), 'example.it')['name'])->toBe('example.it');
    })->with(['', null]);

    test('the zone default ttl is returned as automatic', function (?int $ttl) {
        expect(RecordMapper::fromOvh(ovhRecord(['ttl' => $ttl]), 'example.it')['ttl'])->toBe(1);
    })->with([0, null]);

    test('an MX is split into priority and host', function () {
        $record = RecordMapper::fromOvh(ovhRecord(['fieldType' => 'MX', 'subDomain' => '', 'target' => '1 mx1.mail.ovh.net.']), 'example.it');

        expect($record['type'])->toBe('MX')
            ->and($record['priority'])->toBe(1)
            ->and($record['content'])->toBe('mx1.mail.ovh.net');
    });

    test('hostname targets lose the trailing dot', function () {
        $record = RecordMapper::fromOvh(ovhRecord(['fieldType' => 'CNAME', 'target' => 'target.example.com.']), 'example.it');

        expect($record['content'])->toBe('target.example.com');
    });

    test('a single quoted TXT string is unquoted', function () {
        $record = RecordMapper::fromOvh(ovhRecord(['fieldType' => 'TXT', 'target' => '"v=spf1 -all"']), 'example.it');

        expect($record['content'])->toBe('v=spf1 -all');
    });

    test('a TXT split into several strings is left as it is', function () {
        $record = RecordMapper::fromOvh(ovhRecord(['fieldType' => 'TXT', 'target' => '"part one" "part two"']), 'example.it');

        expect($record['content'])->toBe('"part one" "part two"');
    });

    test('OVH specific text types are shown as TXT', function (string $fieldType) {
        expect(RecordMapper::fromOvh(ovhRecord(['fieldType' => $fieldType, 'target' => 'v=x']), 'example.it')['type'])->toBe('TXT');
    })->with(['SPF', 'DKIM', 'DMARC']);

    test('types unknown to Vito are returned unchanged', function () {
        $record = RecordMapper::fromOvh(ovhRecord(['fieldType' => 'TLSA', 'target' => '3 1 1 abcdef']), 'example.it');

        expect($record['type'])->toBe('TLSA')
            ->and($record['content'])->toBe('3 1 1 abcdef');
    });
});

describe('type compatibility', function () {
    test('same type or text family is compatible', function (string $ovh, string $vito) {
        expect(RecordMapper::isSameType($ovh, $vito))->toBeTrue();
    })->with([
        ['A', 'A'],
        ['TXT', 'TXT'],
        ['SPF', 'TXT'],
        ['DKIM', 'TXT'],
        ['DMARC', 'TXT'],
    ]);

    test('different types are not compatible', function (string $ovh, string $vito) {
        expect(RecordMapper::isSameType($ovh, $vito))->toBeFalse();
    })->with([
        ['A', 'AAAA'],
        ['CNAME', 'A'],
        ['TXT', 'MX'],
    ]);
});
