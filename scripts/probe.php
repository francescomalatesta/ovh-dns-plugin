<?php

/**
 * Probes how the OVH API stores DNS records, to settle the details the API schema does not
 * document (minimum TTL, TXT quoting, relative targets, batch reads).
 *
 * It only touches records whose subdomain starts with "_vito-probe-" and deletes them at the end.
 * Requires PHP 8.1+ with the curl extension; no Composer dependencies.
 *
 * Usage:
 *   OVH_ENDPOINT=ovh-eu OVH_APPLICATION_KEY=... OVH_APPLICATION_SECRET=... OVH_CONSUMER_KEY=... \
 *   OVH_ZONE=example.it php scripts/probe.php
 */
const ENDPOINTS = [
    'ovh-eu' => 'https://eu.api.ovh.com/1.0',
    'ovh-ca' => 'https://ca.api.ovh.com/1.0',
    'ovh-us' => 'https://api.us.ovhcloud.com/1.0',
];

function env(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        fwrite(STDERR, "Missing environment variable {$name}\n");
        exit(1);
    }

    return $value;
}

$base = ENDPOINTS[getenv('OVH_ENDPOINT') ?: 'ovh-eu'] ?? null;
if ($base === null) {
    fwrite(STDERR, "Unknown OVH_ENDPOINT\n");
    exit(1);
}
$ak = env('OVH_APPLICATION_KEY');
$as = env('OVH_APPLICATION_SECRET');
$ck = env('OVH_CONSUMER_KEY');
$zone = env('OVH_ZONE');

$ch = curl_init($base.'/auth/time');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
$serverTime = curl_exec($ch);
if (! is_string($serverTime) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200 || ! ctype_digit(trim($serverTime))) {
    fwrite(STDERR, "Could not read the OVH clock from {$base}/auth/time\n");
    exit(1);
}
curl_close($ch);
$delta = (int) trim($serverTime) - time();

/**
 * @return array{0: int, 1: mixed, 2: string}
 */
function ovh(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
{
    global $base, $ak, $as, $ck, $delta;

    $url = $base.$path;
    $json = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ts = time() + $delta;
    $headers = array_merge([
        'X-Ovh-Application: '.$ak,
        'X-Ovh-Consumer: '.$ck,
        'X-Ovh-Timestamp: '.$ts,
        'X-Ovh-Signature: $1$'.sha1(implode('+', [$as, $ck, $method, $url, $json, $ts])),
        'Accept: application/json',
    ], $json === '' ? [] : ['Content-Type: application/json'], $extraHeaders);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($json !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return [$status, json_decode($raw, true), $raw];
}

function line(string $text): void
{
    echo $text, PHP_EOL;
}

$prefix = '_vito-probe-'.bin2hex(random_bytes(3));
$created = [];

$cases = [
    'ttl-0' => ['A', '192.0.2.1', 0],
    'ttl-1' => ['A', '192.0.2.1', 1],
    'ttl-30' => ['A', '192.0.2.1', 30],
    'ttl-59' => ['A', '192.0.2.1', 59],
    'ttl-60' => ['A', '192.0.2.1', 60],
    'ttl-120' => ['A', '192.0.2.1', 120],
    'txt-plain' => ['TXT', 'probe value', 120],
    'txt-quoted' => ['TXT', '"probe value"', 120],
    'txt-long' => ['TXT', str_repeat('a', 300), 120],
    'cname-nodot' => ['CNAME', 'example.com', 120],
    'cname-dot' => ['CNAME', 'example.com.', 120],
    'mx-nodot' => ['MX', '10 mail.example.com', 120],
    'mx-dot' => ['MX', '10 mail.example.com.', 120],
];

line("Zone: {$zone}  prefix: {$prefix}  clock delta: {$delta}s");
line(str_repeat('-', 80));

try {
    foreach ($cases as $label => [$type, $target, $ttl]) {
        $sub = "{$prefix}-{$label}";
        [$status, $data, $raw] = ovh('POST', "/domain/zone/{$zone}/record", [
            'fieldType' => $type,
            'subDomain' => $sub,
            'target' => $target,
            'ttl' => $ttl,
        ]);

        if ($status >= 300) {
            line(sprintf('%-12s sent ttl=%-4s target=%-24s -> REFUSED (%d) %s', $label, $ttl, json_encode(substr($target, 0, 24)), $status, $data['message'] ?? $raw));

            continue;
        }

        $created[$label] = $data['id'];
        [, $stored] = ovh('GET', "/domain/zone/{$zone}/record/{$data['id']}");
        line(sprintf(
            '%-12s sent ttl=%-4s target=%-24s -> stored ttl=%s target=%s',
            $label, $ttl, json_encode(substr($target, 0, 24)), json_encode($stored['ttl'] ?? null), json_encode(strlen($stored['target'] ?? '') > 60 ? substr($stored['target'], 0, 60).'...('.strlen($stored['target']).' chars)' : ($stored['target'] ?? null)),
        ));
    }

    line(str_repeat('-', 80));
    [$status] = ovh('POST', "/domain/zone/{$zone}/refresh");
    line("refresh -> {$status}");

    [$status, $export, $raw] = ovh('GET', "/domain/zone/{$zone}/export");
    line("export -> {$status}; probe lines in the zone file:");
    foreach (preg_split('/\R/', is_string($export) ? $export : $raw) as $row) {
        if (str_contains($row, $prefix)) {
            line('  '.(strlen($row) > 140 ? substr($row, 0, 140).'...' : $row));
        }
        if (preg_match('/^\$TTL\s+\d+/', $row)) {
            line('  zone default: '.$row);
        }
    }

    line(str_repeat('-', 80));
    $ids = array_slice(array_values($created), 0, 3);
    if (count($ids) >= 2) {
        [$status, $data, $raw] = ovh('GET', "/domain/zone/{$zone}/record/".implode(',', $ids), null, ['X-Ovh-Batch: ,']);
        line('batch GET of '.count($ids)." records -> {$status}: ".substr($raw, 0, 400));
    }
} finally {
    line(str_repeat('-', 80));
    foreach ($created as $label => $id) {
        [$status] = ovh('DELETE', "/domain/zone/{$zone}/record/{$id}");
        line("cleanup {$label} ({$id}) -> {$status}");
    }
    [$status] = ovh('POST', "/domain/zone/{$zone}/refresh");
    line("final refresh -> {$status}");
}
