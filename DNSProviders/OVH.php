<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\DNSProviders;

use App\DNSProviders\AbstractDNSProvider;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\OvhApiException;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\OvhClient;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\RecordMapper;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class OVH extends AbstractDNSProvider
{
    private const array CREDENTIAL_FIELDS = ['endpoint', 'application_key', 'application_secret', 'consumer_key'];

    /** What to check, keyed by a fragment of the error OVH returns when it refuses the credentials. */
    private const array CONNECTION_HINTS = [
        'not been granted' => 'Give the consumer key the GET /domain/zone right, plus GET, POST, PUT and DELETE on /domain/zone/*.',
        'credential is not valid' => 'The consumer key has not been validated yet, or has expired: open its validation link, or create a new one.',
        'credential does not exist' => 'Check the consumer key: OVHcloud does not know it.',
        'application key is invalid' => 'Check the application key and the API region: keys only work in the region where they were created.',
        'invalid signature' => 'Check the application secret.',
        'out of time' => 'The clock of the Vito server is too far from the OVHcloud one.',
    ];

    private const int REFRESH_ATTEMPTS = 2;

    private const int REFRESH_RETRY_MILLISECONDS = 500;

    private ?OvhClient $client = null;

    public static function id(): string
    {
        return 'ovh';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validationRules(array $input): array
    {
        return [
            'endpoint' => ['required', Rule::in(array_keys(OvhClient::ENDPOINTS))],
            'application_key' => ['required', 'string'],
            'application_secret' => ['required', 'string'],
            'consumer_key' => ['required', 'string'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function credentialData(array $input): array
    {
        $data = [];
        foreach (self::CREDENTIAL_FIELDS as $field) {
            $data[$field] = trim((string) ($input[$field] ?? ''));
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function editableData(): array
    {
        return [
            'endpoint' => $this->dnsProvider->credentials['endpoint'] ?? 'ovh-eu',
            'application_key' => $this->dnsProvider->credentials['application_key'] ?? '',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string|array<int, mixed>>
     */
    public function editValidationRules(array $input): array
    {
        return [
            'endpoint' => ['nullable', Rule::in(array_keys(OvhClient::ENDPOINTS))],
            'application_key' => ['nullable', 'string'],
            'application_secret' => ['nullable', 'string'],
            'consumer_key' => ['nullable', 'string'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function mergeEditData(array $input): array
    {
        $credentials = $this->dnsProvider->credentials;
        $needsReconnect = false;

        foreach (self::CREDENTIAL_FIELDS as $field) {
            $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
            if ($value === '' || $value === ($credentials[$field] ?? null)) {
                continue;
            }

            $credentials[$field] = $value;
            $needsReconnect = true;
        }

        return [$credentials, $needsReconnect];
    }

    /**
     * When OVH refuses the credentials, a validation error says why and what to check,
     * instead of Vito's generic "Couldn't connect" message.
     *
     * @param  array<string, mixed>  $credentials
     *
     * @throws ValidationException
     */
    public function connect(array $credentials): bool
    {
        try {
            OvhClient::fromCredentials($credentials)->get('/domain/zone');

            return true;
        } catch (OvhApiException $e) {
            Log::warning('OVH DNS connection failed', ['error' => $e->getMessage()]);

            throw ValidationException::withMessages([
                'provider' => [$this->connectionError((string) ($credentials['endpoint'] ?? ''), $e)],
            ]);
        } catch (Throwable $e) {
            Log::warning('OVH DNS connection failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getDomains(): array
    {
        $zones = (array) $this->client()->get('/domain/zone');

        return collect($zones)->values()->map(fn (string $zone): array => $this->domainData($zone))->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function getDomain(string $domainId): array
    {
        try {
            $zone = (array) $this->client()->get($this->zonePath($domainId));
        } catch (OvhApiException $e) {
            if ($e->status === 404) {
                return [];
            }

            throw $e;
        }

        return $this->domainData((string) $zone['name'], $zone['lastUpdate'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecords(string $domainId): array
    {
        $ids = (array) $this->client()->get($this->zonePath($domainId).'/record');
        $paths = array_map(fn (int|string $id): string => $this->recordPath($domainId, (string) $id), array_values($ids));

        return array_values(array_map(
            fn (mixed $record): array => RecordMapper::fromOvh((array) $record, $domainId),
            $this->client()->getMany($paths),
        ));
    }

    /**
     * @param  array<string, mixed>  $recordData
     * @return array<string, mixed>
     */
    public function createRecord(string $domainId, array $recordData): array
    {
        $record = (array) $this->client()->post($this->zonePath($domainId).'/record', RecordMapper::toOvhPayload($recordData, $domainId));

        $this->refresh($domainId);

        return RecordMapper::fromOvh($record, $domainId);
    }

    /**
     * OVH cannot change the type of an existing record, and Vito keeps the original provider
     * record id after an update, so a type change is refused rather than emulated.
     *
     * @param  array<string, mixed>  $recordData
     * @return array<string, mixed>
     */
    public function updateRecord(string $domainId, string $recordId, array $recordData): array
    {
        $current = (array) $this->client()->get($this->recordPath($domainId, $recordId));

        if (! RecordMapper::isSameType((string) $current['fieldType'], (string) $recordData['type'])) {
            throw ValidationException::withMessages([
                'type' => "OVH does not allow changing the type of a DNS record (from {$current['fieldType']} to {$recordData['type']}). Delete this record and create a new {$recordData['type']} record instead.",
            ]);
        }

        $payload = RecordMapper::toOvhPayload($recordData, $domainId);
        unset($payload['fieldType']);

        $this->client()->put($this->recordPath($domainId, $recordId), $payload);

        $this->refresh($domainId);

        return RecordMapper::fromOvh(array_merge($current, $payload), $domainId);
    }

    public function deleteRecord(string $domainId, string $recordId): bool
    {
        try {
            $this->client()->delete($this->recordPath($domainId, $recordId));
        } catch (OvhApiException $e) {
            if ($e->status === 404) {
                return true;
            }

            throw $e;
        }

        $this->refresh($domainId);

        return true;
    }

    /**
     * Applies pending changes to the zone. The record change itself already succeeded,
     * so a refresh that keeps failing is reported instead of failing the whole operation.
     */
    private function refresh(string $domainId): void
    {
        try {
            retry(
                self::REFRESH_ATTEMPTS,
                fn () => $this->client()->post($this->zonePath($domainId).'/refresh'),
                self::REFRESH_RETRY_MILLISECONDS,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function connectionError(string $endpoint, OvhApiException $e): string
    {
        $reason = rtrim($e->reason !== '' ? $e->reason : $e->getMessage(), '.');
        $message = "OVHcloud ({$endpoint}) refused the connection: {$reason}.";

        foreach (self::CONNECTION_HINTS as $fragment => $hint) {
            if (str_contains(strtolower($reason), $fragment)) {
                return $message.' '.$hint;
            }
        }

        return $message;
    }

    /**
     * @return array{id: string, name: string, status: string, created_on: null, modified_on: ?string}
     */
    private function domainData(string $zone, ?string $lastUpdate = null): array
    {
        return [
            'id' => $zone,
            'name' => $zone,
            'status' => 'active',
            'created_on' => null,
            'modified_on' => $lastUpdate,
        ];
    }

    private function zonePath(string $domainId): string
    {
        return '/domain/zone/'.rawurlencode($domainId);
    }

    private function recordPath(string $domainId, string $recordId): string
    {
        return $this->zonePath($domainId).'/record/'.rawurlencode($recordId);
    }

    private function client(): OvhClient
    {
        return $this->client ??= OvhClient::fromCredentials($this->dnsProvider->credentials);
    }
}
