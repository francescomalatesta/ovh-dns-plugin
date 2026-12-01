<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * In-memory stand-in for the OVH /domain/zone API, plugged into Http::fake().
 */
class FakeOvh
{
    /** @var array<string, array<string, mixed>> */
    public array $zones = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $records = [];

    /** @var array<string, int> */
    public array $refreshes = [];

    /** @var array<string, array{times: int, status: int, message: string}> */
    public array $failures = [];

    private int $nextId = 1000;

    public static function install(): self
    {
        $fake = new self;
        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    public function zone(string $name, ?string $lastUpdate = '2026-11-30T10:00:00+01:00'): self
    {
        $this->zones[$name] = [
            'name' => $name,
            'lastUpdate' => $lastUpdate,
            'nameServers' => ['dns1.ovh.net', 'ns1.ovh.net'],
            'dnssecSupported' => true,
            'hasDnsAnycast' => false,
        ];
        $this->records[$name] ??= [];

        return $this;
    }

    public function record(string $zone, string $fieldType, string $subDomain, string $target, int $ttl = 0): int
    {
        $id = $this->nextId++;
        $this->records[$zone][$id] = compact('id', 'zone', 'fieldType', 'subDomain', 'target', 'ttl');

        return $id;
    }

    public function failNext(string $method, string $pathSuffix, int $times = 1, int $status = 500, string $message = 'Simulated OVH failure'): self
    {
        $this->failures[$method.' '.$pathSuffix] = compact('times', 'status', 'message');

        return $this;
    }

    public function handle(Request $request): PromiseInterface
    {
        $method = $request->method();
        $path = (string) preg_replace('#^https://[^/]+/1\.0#', '', strtok($request->url(), '?'));

        foreach ($this->failures as $key => $failure) {
            [$failMethod, $suffix] = explode(' ', $key, 2);
            if ($failure['times'] > 0 && $failMethod === $method && str_ends_with($path, $suffix)) {
                $this->failures[$key]['times']--;

                return Http::response(['message' => $failure['message']], $failure['status']);
            }
        }

        if ($path === '/auth/time') {
            return Http::response((string) now()->getTimestamp());
        }

        if ($path === '/domain/zone') {
            return Http::response(array_keys($this->zones));
        }

        if (! preg_match('#^/domain/zone/([^/]+)(/.*)?$#', $path, $m)) {
            return $this->notFound();
        }

        $zone = $m[1];
        $rest = $m[2] ?? '';

        if (! isset($this->zones[$zone])) {
            return $this->notFound();
        }

        if ($rest === '' && $method === 'GET') {
            return Http::response($this->zones[$zone]);
        }

        if ($rest === '/refresh' && $method === 'POST') {
            $this->refreshes[$zone] = ($this->refreshes[$zone] ?? 0) + 1;

            return Http::response(null);
        }

        if ($rest === '/record' && $method === 'GET') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            $ids = collect($this->records[$zone])
                ->filter(fn (array $r) => ! isset($query['fieldType']) || $r['fieldType'] === $query['fieldType'])
                ->filter(fn (array $r) => ! isset($query['subDomain']) || $r['subDomain'] === $query['subDomain'])
                ->keys()
                ->values()
                ->all();

            return Http::response($ids);
        }

        if ($rest === '/record' && $method === 'POST') {
            $body = json_decode($request->body(), true);
            $id = $this->record($zone, $body['fieldType'], $body['subDomain'] ?? '', $body['target'], $body['ttl'] ?? 0);

            return Http::response($this->records[$zone][$id]);
        }

        if (preg_match('#^/record/(\d+)$#', $rest, $r)) {
            $id = (int) $r[1];
            if (! isset($this->records[$zone][$id])) {
                return $this->notFound();
            }

            if ($method === 'GET') {
                return Http::response($this->records[$zone][$id]);
            }

            if ($method === 'PUT') {
                $body = json_decode($request->body(), true);
                $this->records[$zone][$id] = array_merge($this->records[$zone][$id], array_intersect_key($body, array_flip(['subDomain', 'target', 'ttl'])));

                return Http::response(null);
            }

            if ($method === 'DELETE') {
                unset($this->records[$zone][$id]);

                return Http::response(null);
            }
        }

        return $this->notFound();
    }

    private function notFound(): PromiseInterface
    {
        return Http::response(['class' => 'Client::NotFound', 'message' => 'The requested object does not exist'], 404);
    }
}
