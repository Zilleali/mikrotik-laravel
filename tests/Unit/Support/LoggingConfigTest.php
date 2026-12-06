<?php

use Illuminate\Support\Facades\Log;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/*
 * MikrotikLogger reads mikrotik.logging.{enabled,channel,level}. Before
 * v1.9.0 config/mikrotik.php had no `logging` block, so the documented
 * MIKROTIK_LOG_* env vars had no effect.
 */

function loadMikrotikConfig(array $env = []): array
{
    $saved = [];
    foreach ($env as $key => $value) {
        $saved[$key] = $_ENV[$key] ?? null;
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return require __DIR__ . '/../../../config/mikrotik.php';
    } finally {
        foreach ($saved as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
    }
}

it('ships a logging block with safe defaults', function () {
    expect(loadMikrotikConfig()['logging'])->toBe([
        'enabled' => true,
        'channel' => 'stack',
        'level' => 'info',
    ]);
});

it('reads the MIKROTIK_LOG_* environment variables', function () {
    $logging = loadMikrotikConfig([
        'MIKROTIK_LOG_ENABLED' => 'false',
        'MIKROTIK_LOG_CHANNEL' => 'mikrotik',
        'MIKROTIK_LOG_LEVEL' => 'debug',
    ])['logging'];

    expect($logging)->toBe([
        'enabled' => false,
        'channel' => 'mikrotik',
        'level' => 'debug',
    ]);
});

it('exposes the logging block through the merged package config', function () {
    expect(config('mikrotik.logging'))->toHaveKeys(['enabled', 'channel', 'level']);
});

it('writes to the configured channel at the configured level', function () {
    config(['mikrotik.logging' => ['enabled' => true, 'channel' => 'mikrotik', 'level' => 'debug']]);

    $channel = Mockery::mock();
    $channel->shouldReceive('debug')->once()->with('[mikrotik.pppoe] createSecret', Mockery::type('array'));
    Log::shouldReceive('channel')->once()->with('mikrotik')->andReturn($channel);

    MikrotikLogger::info('pppoe', 'createSecret', ['name' => 'ali-home']);
});
