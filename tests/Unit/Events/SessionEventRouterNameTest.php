<?php

use Illuminate\Support\Facades\Event;
use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Events\SessionDisconnected;
use ZillEAli\MikrotikLaravel\Facades\MikroTik;
use ZillEAli\MikrotikLaravel\Services\PppoeManager;
use ZillEAli\MikrotikLaravel\Testing\MikrotikFake;

/*
 * SessionDisconnected fired by PppoeManager (kickSession, suspend,
 * changeProfile) must name the router the session was dropped on — not
 * 'default' — however the router was selected.
 */

beforeEach(function () {
    config([
        'mikrotik.routers' => [
            'branch' => ['host' => '10.20.0.1', 'username' => 'api', 'password' => 'x'],
        ],
        'mikrotik.fleet.include_default' => true,
    ]);

    Event::fake([SessionDisconnected::class]);

    MikrotikFake::fake([
        '/ppp/secret/print' => [['.id' => '*A', 'name' => 'ali-home', 'profile' => '10mbps']],
        '/ppp/profile/print' => [['.id' => '*P', 'name' => '20mbps']],
        '/ppp/active/print' => [['.id' => '*S', 'name' => 'ali-home', 'address' => '10.1.0.25', 'uptime' => '2h']],
    ]);
});

it('carries the pinned router name when kicking via on()', function () {
    MikroTik::on('branch')->pppoe()->kickSession('ali-home');

    Event::assertDispatched(
        SessionDisconnected::class,
        fn ($e) => $e->router === 'branch' && $e->service === 'pppoe' && $e->reason === 'manual'
    );
});

it('carries the router name for a one-shot router() call, then resets to default', function () {
    MikroTik::router('branch')->pppoe()->kickSession('ali-home');
    MikroTik::pppoe()->kickSession('ali-home');

    $routers = [];
    Event::assertDispatched(SessionDisconnected::class, function ($e) use (&$routers) {
        $routers[] = $e->router;

        return true;
    });

    expect($routers)->toBe(['branch', 'default']);
});

it('carries the router name for suspend() and changeProfile()', function () {
    MikroTik::on('branch')->pppoe()->suspend('ali-home');
    MikroTik::on('branch')->pppoe()->changeProfile('ali-home', '20mbps');

    Event::assertDispatched(SessionDisconnected::class, fn ($e) => $e->router === 'branch' && $e->reason === 'suspended');
    Event::assertDispatched(SessionDisconnected::class, fn ($e) => $e->router === 'branch' && $e->reason === 'profile-changed');
});

it('names each router when the fleet kicks a subscriber everywhere', function () {
    MikroTik::fleet()->kickPppoeEverywhere('ali-home');

    $routers = [];
    Event::assertDispatched(SessionDisconnected::class, function ($e) use (&$routers) {
        $routers[] = $e->router;

        return true;
    });

    sort($routers);
    expect($routers)->toBe(['branch', 'default']);
});

it('still defaults to "default" when PppoeManager is constructed directly', function () {
    $client = new class () extends RouterosClient {
        public function __construct()
        {
            parent::__construct(host: '127.0.0.1');
        }

        public function query(string $command, array $params = [], array $queries = []): array
        {
            return $command === '/ppp/active/print' ? [['.id' => '*S', 'name' => 'ali-home']] : [];
        }

        public function send(array $words): array
        {
            return [];
        }

        public function isConnected(): bool
        {
            return true;
        }
    };

    (new PppoeManager($client))->kickSession('ali-home');

    Event::assertDispatched(SessionDisconnected::class, fn ($e) => $e->router === 'default');
});
