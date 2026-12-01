<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support;

use InvalidArgumentException;

/**
 * Translates records between the shape Vito uses and the domain.zone.Record model of OVH.
 */
final class RecordMapper
{
    /** OVH zone default TTL; Vito shows it as "Auto" (1). */
    private const int ZONE_DEFAULT_TTL = 0;

    private const int VITO_AUTO_TTL = 1;

    private const int DEFAULT_MX_PRIORITY = 10;

    /** OVH has dedicated types for these, but on the wire they are TXT records. */
    private const array TEXT_TYPES = ['TXT', 'SPF', 'DKIM', 'DMARC'];

    /** Types whose whole target is a host name. */
    private const array HOST_TYPES = ['CNAME', 'NS', 'PTR', 'DNAME'];

    /**
     * @param  array<string, mixed>  $input
     * @return array{fieldType: string, subDomain: string, target: string, ttl: int}
     */
    public static function toOvhPayload(array $input, string $zone): array
    {
        $type = strtoupper((string) $input['type']);

        if ($type === 'SOA') {
            throw new InvalidArgumentException('OVH manages the SOA record of the zone itself: it cannot be created or edited.');
        }

        return [
            'fieldType' => $type,
            'subDomain' => RecordName::toSubDomain((string) $input['name'], $zone),
            'target' => self::toOvhTarget($type, trim((string) $input['content']), $input['priority'] ?? null),
            'ttl' => self::toOvhTtl($input['ttl'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{id: string, type: string, name: string, content: string, ttl: int, proxied: false, priority: ?int, created_on: null, modified_on: null}
     */
    public static function fromOvh(array $record, string $zone): array
    {
        $fieldType = strtoupper((string) $record['fieldType']);
        $target = (string) $record['target'];
        $priority = null;

        if ($fieldType === 'MX' && preg_match('/^(\d+)\s+(.+)$/', $target, $matches)) {
            $priority = (int) $matches[1];
            $target = $matches[2];
        }

        return [
            'id' => (string) $record['id'],
            'type' => in_array($fieldType, self::TEXT_TYPES, true) ? 'TXT' : $fieldType,
            'name' => RecordName::toFqdn($record['subDomain'] ?? null, $zone),
            'content' => self::fromOvhTarget($fieldType, $target),
            'ttl' => empty($record['ttl']) ? self::VITO_AUTO_TTL : (int) $record['ttl'],
            'proxied' => false,
            'priority' => $priority,
            'created_on' => null,
            'modified_on' => null,
        ];
    }

    public static function isSameType(string $ovhFieldType, string $vitoType): bool
    {
        $ovhFieldType = strtoupper($ovhFieldType);
        $vitoType = strtoupper($vitoType);

        if ($ovhFieldType === $vitoType) {
            return true;
        }

        return $vitoType === 'TXT' && in_array($ovhFieldType, self::TEXT_TYPES, true);
    }

    private static function toOvhTtl(mixed $ttl): int
    {
        return $ttl === null || (int) $ttl === self::VITO_AUTO_TTL ? self::ZONE_DEFAULT_TTL : (int) $ttl;
    }

    private static function toOvhTarget(string $type, string $content, mixed $priority): string
    {
        return match (true) {
            $type === 'MX' => ($priority ?? self::DEFAULT_MX_PRIORITY).' '.self::absolute($content),
            $type === 'SRV' => self::absoluteLastWord($content),
            in_array($type, self::HOST_TYPES, true) => self::absolute($content),
            default => $content,
        };
    }

    private static function fromOvhTarget(string $fieldType, string $target): string
    {
        if (in_array($fieldType, self::TEXT_TYPES, true)) {
            return preg_match('/^"([^"]*)"$/', $target, $matches) ? $matches[1] : $target;
        }

        if ($fieldType === 'MX' || in_array($fieldType, self::HOST_TYPES, true)) {
            return rtrim($target, '.');
        }

        return $target;
    }

    private static function absolute(string $host): string
    {
        return str_ends_with($host, '.') ? $host : $host.'.';
    }

    private static function absoluteLastWord(string $content): string
    {
        $parts = preg_split('/\s+/', $content) ?: [$content];
        $parts[] = self::absolute(array_pop($parts));

        return implode(' ', $parts);
    }
}
