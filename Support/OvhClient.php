<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Minimal signed client for the OVHcloud API v1.
 *
 * @see https://github.com/ovh/docs/blob/develop/pages/manage_and_operate/api/first-steps/guide.en-gb.md
 */
final class OvhClient
{
    public const array ENDPOINTS = [
        'ovh-eu' => 'https://eu.api.ovh.com/1.0',
        'ovh-ca' => 'https://ca.api.ovh.com/1.0',
        'ovh-us' => 'https://api.us.ovhcloud.com/1.0',
    ];

    private const int CONCURRENCY = 10;

    private const int TIMEOUT_SECONDS = 30;

    private const int TIME_DELTA_CACHE_SECONDS = 3600;

    private readonly string $baseUrl;

    public function __construct(
        private readonly string $endpoint,
        private readonly string $applicationKey,
        #[\SensitiveParameter] private readonly string $applicationSecret,
        #[\SensitiveParameter] private readonly string $consumerKey,
    ) {
        $this->baseUrl = self::ENDPOINTS[$endpoint] ?? throw new InvalidArgumentException("Unknown OVH endpoint [{$endpoint}].");
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public static function fromCredentials(#[\SensitiveParameter] array $credentials): self
    {
        return new self(
            (string) ($credentials['endpoint'] ?? 'ovh-eu'),
            (string) ($credentials['application_key'] ?? ''),
            (string) ($credentials['application_secret'] ?? ''),
            (string) ($credentials['consumer_key'] ?? ''),
        );
    }

    public static function signature(
        #[\SensitiveParameter] string $applicationSecret,
        #[\SensitiveParameter] string $consumerKey,
        string $method,
        string $url,
        string $body,
        int $timestamp,
    ): string {
        return '$1$'.sha1(implode('+', [$applicationSecret, $consumerKey, $method, $url, $body, $timestamp]));
    }

    /**
     * @param  array<string, scalar>  $query
     */
    public function get(string $path, array $query = []): mixed
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    public function post(string $path, ?array $body = null): mixed
    {
        return $this->send('POST', $path, body: $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function put(string $path, array $body): mixed
    {
        return $this->send('PUT', $path, body: $body);
    }

    public function delete(string $path): mixed
    {
        return $this->send('DELETE', $path);
    }

    /**
     * Fetches several resources in parallel.
     *
     * @param  list<string>  $paths
     * @return array<string, mixed> decoded responses keyed by path
     */
    public function getMany(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $timestamp = $this->timestamp();

        $responses = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $path) => $this->signed($pool->as($path)->timeout(self::TIMEOUT_SECONDS), 'GET', $this->url($path), '', $timestamp)->get($this->url($path)),
            $paths,
        ), self::CONCURRENCY);

        $results = [];
        foreach ($paths as $path) {
            $results[$path] = $this->decode($responses[$path] ?? null);
        }

        return $results;
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array<string, mixed>|null  $body
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null): mixed
    {
        $url = $this->url($path, $query);
        $json = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $request = $this->signed(Http::timeout(self::TIMEOUT_SECONDS), $method, $url, $json, $this->timestamp());
        if ($json !== '') {
            $request = $request->withBody($json, 'application/json');
        }

        try {
            $response = $request->send($method, $url);
        } catch (ConnectionException $e) {
            throw new OvhApiException('Could not reach the OVH API: '.$e->getMessage(), 0, $e, 'the API could not be reached ('.$e->getMessage().')');
        }

        return $this->decode($response);
    }

    private function decode(mixed $response): mixed
    {
        if ($response instanceof Throwable) {
            throw new OvhApiException('Could not reach the OVH API: '.$response->getMessage(), 0, $response, 'the API could not be reached ('.$response->getMessage().')');
        }

        if (! $response instanceof Response) {
            throw new OvhApiException('The OVH API returned no response.');
        }

        if ($response->failed()) {
            throw OvhApiException::fromResponse($response);
        }

        return $response->json();
    }

    private function signed(PendingRequest $request, string $method, string $url, string $body, int $timestamp): PendingRequest
    {
        return $request->acceptJson()->withHeaders([
            'X-Ovh-Application' => $this->applicationKey,
            'X-Ovh-Consumer' => $this->consumerKey,
            'X-Ovh-Timestamp' => (string) $timestamp,
            'X-Ovh-Signature' => self::signature($this->applicationSecret, $this->consumerKey, $method, $url, $body, $timestamp),
        ]);
    }

    /**
     * @param  array<string, scalar>  $query
     */
    private function url(string $path, array $query = []): string
    {
        $url = $this->baseUrl.'/'.ltrim($path, '/');

        return $query === [] ? $url : $url.'?'.http_build_query($query);
    }

    /**
     * Uses the OVH clock rather than the local one, as OVH rejects skewed timestamps.
     */
    private function timestamp(): int
    {
        $delta = Cache::remember(
            "ovh-dns-plugin:time-delta:{$this->endpoint}",
            self::TIME_DELTA_CACHE_SECONDS,
            function (): int {
                $response = Http::timeout(self::TIMEOUT_SECONDS)->get($this->baseUrl.'/auth/time');
                if ($response->failed()) {
                    throw OvhApiException::fromResponse($response);
                }

                return (int) trim($response->body()) - now()->getTimestamp();
            },
        );

        return now()->getTimestamp() + (int) $delta;
    }
}
