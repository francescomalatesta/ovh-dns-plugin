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
            $data[$field] = (string) ($input[$field] ?? '');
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
            $value = $input[$field] ?? null;
            if (! is_string($value) || $value === '' || $value === ($credentials[$field] ?? null)) {
                continue;
            }

            $credentials[$field] = $value;
            $needsReconnect = true;
        }

        return [$credentials, $needsReconnect];
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function connect(array $credentials): bool
    {
        try {
            OvhClient::fromCredentials($credentials)->get('/domain/zone');

            return true;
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
