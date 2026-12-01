<?php

use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\OvhApiException;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\OvhClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OVH_TEST_AK = 'TDPKJdwZwAQPwKX2';
const OVH_TEST_AS = '9ufkBmLaTQ9nz5yMUlg79taH0GNnzDjk';
const OVH_TEST_CK = '5mBuy6SUQcRw2ZUxg0cG68BoDKpED4KY';
const OVH_TEST_TIME = 1457018875;

function testClient(string $endpoint = 'ovh-eu'): OvhClient
{
    return new OvhClient($endpoint, OVH_TEST_AK, OVH_TEST_AS, OVH_TEST_CK);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(OVH_TEST_TIME));
});

test('signature matches the reference vectors of the official python-ovh client', function (string $method, string $body, string $expected) {
    expect(OvhClient::signature(OVH_TEST_AS, OVH_TEST_CK, $method, 'https://eu.api.ovh.com/1.0/auth', $body, OVH_TEST_TIME))->toBe($expected);
})->with([
    ['GET', '', '$1$e9556054b6309771395efa467c22e627407461ad'],
    ['POST', '{"a":"b","c":"d"}', '$1$ec2fb5c7a81f64723c77d2e5b609ae6f58a84fc1'],
    ['PUT', '{"a":"b","c":"d"}', '$1$8a75a9e7c8e7296c9dbeda6a2a735eb6bd58ec4b'],
    ['DELETE', '', '$1$a1eecd00b3b02b6cf5708b84b9ff42059a950d85'],
]);

test('a GET request is signed with the headers OVH expects', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/auth' => Http::response(['ok' => true]),
    ]);

    expect(testClient()->get('/auth'))->toBe(['ok' => true]);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://eu.api.ovh.com/1.0/auth'
        && $request->header('X-Ovh-Application')[0] === OVH_TEST_AK
        && $request->header('X-Ovh-Consumer')[0] === OVH_TEST_CK
        && $request->header('X-Ovh-Timestamp')[0] === (string) OVH_TEST_TIME
        && $request->header('X-Ovh-Signature')[0] === '$1$e9556054b6309771395efa467c22e627407461ad'
        && $request->body() === '');
});

test('the body sent is byte for byte the body that was signed', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/auth' => Http::response(['ok' => true]),
    ]);

    testClient()->post('/auth', ['a' => 'b', 'c' => 'd']);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->body() === '{"a":"b","c":"d"}'
        && $request->header('Content-Type')[0] === 'application/json'
        && $request->header('X-Ovh-Signature')[0] === '$1$ec2fb5c7a81f64723c77d2e5b609ae6f58a84fc1');
});

test('slashes and unicode are not escaped in the signed body', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/*' => Http::response(null),
    ]);

    testClient()->put('/domain/zone/example.it/record/1', ['target' => 'v=DKIM1; p=a/b+c', 'subDomain' => 'è']);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->body() === '{"target":"v=DKIM1; p=a/b+c","subDomain":"è"}'
        && $request->header('X-Ovh-Signature')[0] === OvhClient::signature(
            OVH_TEST_AS, OVH_TEST_CK, 'PUT', 'https://eu.api.ovh.com/1.0/domain/zone/example.it/record/1',
            '{"target":"v=DKIM1; p=a/b+c","subDomain":"è"}', OVH_TEST_TIME,
        ));
});

test('query strings are part of the signed url', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/*' => Http::response([1, 2]),
    ]);

    testClient()->get('/domain/zone/example.it/record', ['fieldType' => 'TXT', 'subDomain' => '_acme-challenge']);

    $url = 'https://eu.api.ovh.com/1.0/domain/zone/example.it/record?fieldType=TXT&subDomain=_acme-challenge';
    Http::assertSent(fn (Request $request) => $request->url() === $url
        && $request->header('X-Ovh-Signature')[0] === OvhClient::signature(OVH_TEST_AS, OVH_TEST_CK, 'GET', $url, '', OVH_TEST_TIME));
});

test('the timestamp uses the OVH clock and the offset is cached', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) (OVH_TEST_TIME + 42)),
        'eu.api.ovh.com/1.0/*' => Http::response([]),
    ]);

    testClient()->get('/domain/zone');
    Carbon::setTestNow(Carbon::createFromTimestamp(OVH_TEST_TIME + 100));
    testClient()->get('/domain/zone');

    $timestamps = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->reject(fn (Request $request) => str_ends_with($request->url(), '/auth/time'))
        ->map(fn (Request $request) => $request->header('X-Ovh-Timestamp')[0])
        ->values()
        ->all();

    expect($timestamps)->toBe([(string) (OVH_TEST_TIME + 42), (string) (OVH_TEST_TIME + 142)]);
    Http::assertSentCount(3);
});

test('each region uses its own base url', function (string $endpoint, string $host) {
    Http::fake([
        '*/auth/time' => Http::response((string) OVH_TEST_TIME),
        '*' => Http::response([]),
    ]);

    testClient($endpoint)->get('/domain/zone');

    Http::assertSent(fn (Request $request) => $request->url() === "https://{$host}/1.0/domain/zone");
})->with([
    ['ovh-eu', 'eu.api.ovh.com'],
    ['ovh-ca', 'ca.api.ovh.com'],
    ['ovh-us', 'api.us.ovhcloud.com'],
]);

test('an unknown region is refused', function () {
    testClient('ovh-mars');
})->throws(InvalidArgumentException::class);

test('OVH errors are raised with the OVH message and status', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/*' => Http::response(['class' => 'Client::Forbidden', 'message' => 'This call has not been granted'], 403),
    ]);

    try {
        testClient()->get('/domain/zone');
        $this->fail('Expected an exception');
    } catch (OvhApiException $e) {
        expect($e->getMessage())->toContain('This call has not been granted')
            ->and($e->status)->toBe(403);
    }
});

test('several resources are fetched in parallel and keyed by path', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/domain/zone/example.it/record/1' => Http::response(['id' => 1]),
        'eu.api.ovh.com/1.0/domain/zone/example.it/record/2' => Http::response(['id' => 2]),
    ]);

    $results = testClient()->getMany(['/domain/zone/example.it/record/1', '/domain/zone/example.it/record/2']);

    expect($results)->toBe([
        '/domain/zone/example.it/record/1' => ['id' => 1],
        '/domain/zone/example.it/record/2' => ['id' => 2],
    ]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/record/2')
        && $request->header('X-Ovh-Signature')[0] === OvhClient::signature(
            OVH_TEST_AS, OVH_TEST_CK, 'GET', 'https://eu.api.ovh.com/1.0/domain/zone/example.it/record/2', '', OVH_TEST_TIME,
        ));
});

test('a failure while fetching in parallel is raised', function () {
    Http::fake([
        'eu.api.ovh.com/1.0/auth/time' => Http::response((string) OVH_TEST_TIME),
        'eu.api.ovh.com/1.0/domain/zone/example.it/record/1' => Http::response(['id' => 1]),
        'eu.api.ovh.com/1.0/domain/zone/example.it/record/2' => Http::response(['message' => 'boom'], 500),
    ]);

    testClient()->getMany(['/domain/zone/example.it/record/1', '/domain/zone/example.it/record/2']);
})->throws(OvhApiException::class, 'boom');
