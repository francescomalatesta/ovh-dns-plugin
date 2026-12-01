<?php

use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\DNSProviders\OVH;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('booting the plugin registers the OVH DNS provider', function () {
    (new Plugin)->boot();

    $config = config('dns-provider.providers.ovh');

    expect($config['label'])->toBe('OVHcloud')
        ->and($config['handler'])->toBe(OVH::class)
        ->and($config['proxy_types'])->toBe([])
        ->and($config['supports_created_at'])->toBeFalse()
        ->and(collect($config['form'])->pluck('name')->all())
        ->toBe(['endpoint', 'application_key', 'application_secret', 'consumer_key'])
        ->and(collect($config['edit_form'])->pluck('name')->all())
        ->toBe(['endpoint', 'application_key', 'application_secret', 'consumer_key']);
});

test('the region select offers the three OVH regions with EU as default', function () {
    (new Plugin)->boot();

    $endpoint = collect(config('dns-provider.providers.ovh.form'))->firstWhere('name', 'endpoint');

    expect($endpoint['default'])->toBe('ovh-eu')
        ->and($endpoint['options'])->toBe(['ovh-eu', 'ovh-ca', 'ovh-us']);
});

test('the plugin has a name and a description', function () {
    $plugin = new Plugin;

    expect($plugin->getName())->not->toBeEmpty()
        ->and($plugin->getDescription())->not->toBeEmpty();
});
