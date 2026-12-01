<?php

require_once __DIR__.'/../Support/FakeOvh.php';

use App\Actions\Domain\CreateDNSRecord;
use App\Actions\Domain\DeleteDNSRecord;
use App\Actions\Domain\UpdateDNSRecord;
use App\Models\DNSProvider as DNSProviderModel;
use App\Models\Domain;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\DNSProviders\OVH;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Plugin;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Tests\Support\FakeOvh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Sleep::fake();
    (new Plugin)->boot();

    $this->ovh = FakeOvh::install()->zone('example.it')->zone('other.com');

    $this->dnsProvider = DNSProviderModel::factory()->create([
        'user_id' => $this->user->id,
        'provider' => 'ovh',
        'credentials' => [
            'endpoint' => 'ovh-eu',
            'application_key' => 'ak',
            'application_secret' => 'as',
            'consumer_key' => 'ck',
        ],
    ]);

    $this->provider = new OVH($this->dnsProvider);
});

function ovhSentWrites(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->reject(fn (Request $request) => $request->method() === 'GET')
        ->map(fn (Request $request) => $request->method().' '.parse_url($request->url(), PHP_URL_PATH))
        ->values()
        ->all();
}

describe('credentials', function () {
    test('id is ovh', function () {
        expect(OVH::id())->toBe('ovh');
    });

    test('all four credentials are required and the region must be known', function () {
        $rules = $this->provider->validationRules([]);

        expect(Validator::make([], $rules)->errors()->keys())
            ->toEqualCanonicalizing(['endpoint', 'application_key', 'application_secret', 'consumer_key'])
            ->and(Validator::make(['endpoint' => 'ovh-mars'], $rules)->errors()->has('endpoint'))->toBeTrue();
    });

    test('only the credential fields are stored', function () {
        expect($this->provider->credentialData([
            'endpoint' => 'ovh-ca',
            'application_key' => 'a',
            'application_secret' => 'b',
            'consumer_key' => 'c',
            'name' => 'ignored',
        ]))->toBe([
            'endpoint' => 'ovh-ca',
            'application_key' => 'a',
            'application_secret' => 'b',
            'consumer_key' => 'c',
        ]);
    });

    test('secrets are never exposed as editable data', function () {
        expect($this->provider->editableData())->toBe([
            'endpoint' => 'ovh-eu',
            'application_key' => 'ak',
        ]);
    });

    test('empty edit fields keep the stored credentials', function () {
        [$credentials, $reconnect] = $this->provider->mergeEditData([
            'endpoint' => 'ovh-eu',
            'application_key' => 'ak',
            'application_secret' => '',
            'consumer_key' => null,
        ]);

        expect($credentials)->toBe($this->dnsProvider->credentials)
            ->and($reconnect)->toBeFalse();
    });

    test('a changed secret replaces the stored one and requires a reconnect', function () {
        [$credentials, $reconnect] = $this->provider->mergeEditData(['consumer_key' => 'new-ck']);

        expect($credentials['consumer_key'])->toBe('new-ck')
            ->and($credentials['application_secret'])->toBe('as')
            ->and($reconnect)->toBeTrue();
    });

    test('edit rules allow empty secrets', function () {
        expect(Validator::make(['endpoint' => 'ovh-eu'], $this->provider->editValidationRules([]))->passes())->toBeTrue();
    });

    test('connect succeeds when the zones can be listed', function () {
        expect($this->provider->connect($this->dnsProvider->credentials))->toBeTrue();
    });

    test('connect uses the credentials it is given', function () {
        $this->provider->connect([...$this->dnsProvider->credentials, 'application_key' => 'other-ak']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/domain/zone')
            && $request->header('X-Ovh-Application')[0] === 'other-ak');
    });

    test('a refused connection explains why and what to check', function (int $status, string $ovhMessage, string $hint) {
        $this->ovh->failNext('GET', '/domain/zone', status: $status, message: $ovhMessage);

        try {
            $this->provider->connect($this->dnsProvider->credentials);
            $this->fail('Expected a validation exception');
        } catch (ValidationException $e) {
            expect($e->errors()['provider'][0])
                ->toContain('ovh-eu')
                ->toContain($ovhMessage)
                ->toContain($hint);
        }
    })->with([
        'missing right' => [403, 'This call has not been granted', 'GET /domain/zone'],
        'unvalidated consumer key' => [403, 'This credential is not valid', 'consumer key'],
        'unknown consumer key' => [403, 'This credential does not exist', 'consumer key'],
        'wrong region or application key' => [403, 'This application key is invalid', 'region'],
        'wrong application secret' => [400, 'Invalid signature', 'application secret'],
    ]);

    test('an unexpected refusal still shows the OVH message', function () {
        $this->ovh->failNext('GET', '/domain/zone', status: 500, message: 'Internal server error');

        expect(fn () => $this->provider->connect($this->dnsProvider->credentials))
            ->toThrow(ValidationException::class, 'Internal server error');
    });

    test('credentials pasted with surrounding spaces are trimmed', function () {
        expect($this->provider->credentialData([
            'endpoint' => 'ovh-eu',
            'application_key' => " ak \n",
            'application_secret' => ' as',
            'consumer_key' => "ck\t",
        ]))->toBe(['endpoint' => 'ovh-eu', 'application_key' => 'ak', 'application_secret' => 'as', 'consumer_key' => 'ck']);

        [$credentials] = $this->provider->mergeEditData(['consumer_key' => ' new-ck ']);
        expect($credentials['consumer_key'])->toBe('new-ck');
    });
});

describe('zones', function () {
    test('domains are listed with a single call', function () {
        expect($this->provider->getDomains())->toBe([
            ['id' => 'example.it', 'name' => 'example.it', 'status' => 'active', 'created_on' => null, 'modified_on' => null],
            ['id' => 'other.com', 'name' => 'other.com', 'status' => 'active', 'created_on' => null, 'modified_on' => null],
        ]);

        Http::assertSentCount(2);
    });

    test('a single domain carries its last update', function () {
        expect($this->provider->getDomain('example.it'))->toBe([
            'id' => 'example.it',
            'name' => 'example.it',
            'status' => 'active',
            'created_on' => null,
            'modified_on' => '2026-11-30T10:00:00+01:00',
        ]);
    });

    test('an unknown domain returns an empty array', function () {
        expect($this->provider->getDomain('missing.it'))->toBe([]);
    });
});

describe('records', function () {
    test('records are returned with fqdn names', function () {
        $this->ovh->record('example.it', 'A', '', '203.0.113.10', 0);
        $this->ovh->record('example.it', 'MX', '', '10 mx1.mail.ovh.net.', 3600);
        $this->ovh->record('example.it', 'SPF', '', '"v=spf1 include:mx.ovh.com ~all"', 600);

        $records = collect($this->provider->getRecords('example.it'));

        expect($records->pluck('name')->all())->toBe(['example.it', 'example.it', 'example.it'])
            ->and($records->pluck('type')->all())->toBe(['A', 'MX', 'TXT'])
            ->and($records->firstWhere('type', 'MX'))->toMatchArray(['priority' => 10, 'content' => 'mx1.mail.ovh.net', 'ttl' => 3600])
            ->and($records->firstWhere('type', 'TXT')['content'])->toBe('v=spf1 include:mx.ovh.com ~all')
            ->and($records->firstWhere('type', 'A')['ttl'])->toBe(1);
    });

    test('an empty zone has no records', function () {
        expect($this->provider->getRecords('other.com'))->toBe([]);
    });

    test('a failure while reading records is raised', function () {
        $this->ovh->record('example.it', 'A', 'www', '203.0.113.10');
        $this->ovh->failNext('GET', '/record/1000');

        $this->provider->getRecords('example.it');
    })->throws(RuntimeException::class, 'Simulated OVH failure');

    test('a record is created with a relative subdomain and the zone is refreshed', function (string $name) {
        $created = $this->provider->createRecord('example.it', ['type' => 'A', 'name' => $name, 'content' => '203.0.113.10', 'ttl' => 300]);

        $stored = array_values($this->ovh->records['example.it'])[0];
        expect($stored)->toMatchArray(['fieldType' => 'A', 'subDomain' => 'app', 'target' => '203.0.113.10', 'ttl' => 300])
            ->and($created)->toMatchArray(['id' => (string) $stored['id'], 'name' => 'app.example.it', 'type' => 'A'])
            ->and($this->ovh->refreshes['example.it'])->toBe(1)
            ->and(ovhSentWrites())->toBe(['POST /1.0/domain/zone/example.it/record', 'POST /1.0/domain/zone/example.it/refresh']);
    })->with(['app.example.it', 'app']);

    test('the ACME challenge record lands on the right name', function () {
        $this->provider->createRecord('example.it', ['type' => 'TXT', 'name' => '_acme-challenge.example.it', 'content' => 'tok3n', 'ttl' => 120]);

        expect(array_values($this->ovh->records['example.it'])[0])
            ->toMatchArray(['fieldType' => 'TXT', 'subDomain' => '_acme-challenge', 'target' => 'tok3n', 'ttl' => 120]);
    });

    test('a failed refresh is retried', function () {
        $this->ovh->failNext('POST', '/refresh');

        $this->provider->createRecord('example.it', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10']);

        expect($this->ovh->refreshes['example.it'])->toBe(1);
    });

    test('a refresh that keeps failing does not lose the created record', function () {
        $this->ovh->failNext('POST', '/refresh', 5);

        $created = $this->provider->createRecord('example.it', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10']);

        expect($created['id'])->not->toBeEmpty()
            ->and($this->ovh->records['example.it'])->toHaveCount(1);
    });

    test('a failed creation is raised with the OVH message', function () {
        $this->ovh->failNext('POST', '/record');

        $this->provider->createRecord('example.it', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10']);
    })->throws(RuntimeException::class, 'Simulated OVH failure');

    test('a record is updated in place and the zone is refreshed', function () {
        $id = $this->ovh->record('example.it', 'A', 'www', '203.0.113.10', 300);

        $updated = $this->provider->updateRecord('example.it', (string) $id, ['type' => 'A', 'name' => 'www.example.it', 'content' => '203.0.113.20', 'ttl' => 1]);

        expect($this->ovh->records['example.it'][$id])->toMatchArray(['subDomain' => 'www', 'target' => '203.0.113.20', 'ttl' => 0])
            ->and($updated)->toMatchArray(['id' => (string) $id, 'content' => '203.0.113.20', 'ttl' => 1])
            ->and(ovhSentWrites())->toBe(["PUT /1.0/domain/zone/example.it/record/{$id}", 'POST /1.0/domain/zone/example.it/refresh']);
    });

    test('an SPF record can be edited as TXT', function () {
        $id = $this->ovh->record('example.it', 'SPF', '', '"v=spf1 -all"', 600);

        $this->provider->updateRecord('example.it', (string) $id, ['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 include:mx.ovh.com -all', 'ttl' => 600]);

        expect($this->ovh->records['example.it'][$id])->toMatchArray(['fieldType' => 'SPF', 'target' => 'v=spf1 include:mx.ovh.com -all']);
    });

    test('changing the type of a record is refused with a clear message', function () {
        $id = $this->ovh->record('example.it', 'A', 'www', '203.0.113.10', 300);

        try {
            $this->provider->updateRecord('example.it', (string) $id, ['type' => 'CNAME', 'name' => 'www', 'content' => 'example.com']);
            $this->fail('Expected a validation exception');
        } catch (ValidationException $e) {
            expect($e->errors()['type'][0])->toContain('OVH')->toContain('Delete this record');
        }

        expect($this->ovh->records['example.it'][$id]['fieldType'])->toBe('A')
            ->and(ovhSentWrites())->toBe([]);
    });

    test('a record is deleted and the zone is refreshed', function () {
        $id = $this->ovh->record('example.it', 'TXT', '_acme-challenge', 'tok3n', 120);

        expect($this->provider->deleteRecord('example.it', (string) $id))->toBeTrue()
            ->and($this->ovh->records['example.it'])->toBe([])
            ->and($this->ovh->refreshes['example.it'])->toBe(1);
    });

    test('deleting a record that no longer exists succeeds', function () {
        expect($this->provider->deleteRecord('example.it', '999999'))->toBeTrue();
    });

    test('a failed deletion is raised', function () {
        $id = $this->ovh->record('example.it', 'A', 'www', '203.0.113.10');
        $this->ovh->failNext('DELETE', "/record/{$id}");

        $this->provider->deleteRecord('example.it', (string) $id);
    })->throws(RuntimeException::class, 'Simulated OVH failure');
});

describe('through the Vito actions', function () {
    beforeEach(function () {
        $this->domain = Domain::factory()->create([
            'dns_provider_id' => $this->dnsProvider->id,
            'user_id' => $this->user->id,
            'project_id' => $this->user->currentProject->id,
            'domain' => 'example.it',
            'provider_domain_id' => 'example.it',
        ]);
    });

    test('create, sync, update and delete keep Vito and OVH aligned', function () {
        $record = app(CreateDNSRecord::class)->create($this->domain, ['type' => 'A', 'name' => 'app.example.it', 'content' => '203.0.113.10', 'ttl' => 300, 'proxied' => false]);
        $id = (int) $record->provider_record_id;

        expect($this->ovh->records['example.it'][$id]['subDomain'])->toBe('app');

        $this->domain->syncDnsRecords();
        $synced = $this->domain->records()->sole();
        expect($synced->name)->toBe('app.example.it')
            ->and($synced->provider_record_id)->toBe((string) $id);

        app(UpdateDNSRecord::class)->update($synced, ['type' => 'A', 'name' => 'app.example.it', 'content' => '203.0.113.20', 'ttl' => 600]);
        expect($this->ovh->records['example.it'][$id]['target'])->toBe('203.0.113.20');

        app(DeleteDNSRecord::class)->delete($synced->fresh());
        expect($this->ovh->records['example.it'])->toBe([])
            ->and($this->domain->records()->count())->toBe(0);
    });

    test('a type change from the Vito form surfaces the message', function () {
        $record = app(CreateDNSRecord::class)->create($this->domain, ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10']);

        app(UpdateDNSRecord::class)->update($record, ['type' => 'AAAA', 'name' => 'www', 'content' => '2001:db8::1']);
    })->throws(ValidationException::class, 'Delete this record');
});
