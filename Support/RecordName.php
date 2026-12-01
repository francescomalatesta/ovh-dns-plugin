<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support;

/**
 * Vito works with fully qualified names (or "@" / relative names typed in the form),
 * while OVH stores a subDomain relative to the zone, where "" is the apex.
 */
final class RecordName
{
    public static function toSubDomain(string $name, string $zone): string
    {
        $name = strtolower(rtrim(trim($name), '.'));
        $zone = strtolower(rtrim(trim($zone), '.'));

        if ($name === '@' || $name === '' || $name === $zone) {
            return '';
        }

        if (str_ends_with($name, '.'.$zone)) {
            return substr($name, 0, -strlen($zone) - 1);
        }

        return $name;
    }

    public static function toFqdn(?string $subDomain, string $zone): string
    {
        $zone = strtolower($zone);

        return $subDomain === null || $subDomain === '' ? $zone : strtolower($subDomain).'.'.$zone;
    }
}
