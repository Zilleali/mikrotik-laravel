<?php

use Illuminate\Support\Facades\Event;
use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Events\SessionDisconnected;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Exceptions\ValidationException;
use ZillEAli\MikrotikLaravel\Services\HotspotManager;
use ZillEAli\MikrotikLaravel\Services\PppoeManager;

/**
 * Fake router: `print` commands return the configured rows filtered by
 * `key=value` queries (like RouterOS `?key=value`); every command sent is
 * recorded as [command, params] so tests can assert what the manager did.
 */
function makeLifecycleRouter(array $tables): RouterosClient
{
    return new class ($tables) extends RouterosClient {
        /** @var list<array{0: string, 1: array<string, string>}> */
        public array $sent = [];

        public function __construct(private array $tables)
        {
            parent::__construct(host: '127.0.0.1');
        }

        public function query(string $command, array $params = [], array $queries = []): array
        {
            $this->sent[] = [$command, $params];

            $rows = $this->tables[$command] ?? [];

            foreach ($queries as $query) {
                [$key, $value] = explode('=', $query, 2);
                $rows = array_values(array_filter($rows, fn ($row) => ($row[$key] ?? null) === $value));
            }

            return $rows;
        }

        public function send(array $words): array
        {
            return [];
        }

        public function isConnected(): bool
        {
            return true;
        }

        /** @return list<array<string, string>> params of every call to $command */
        public function sentTo(string $command): array
        {
            return array_values(array_map(
                fn ($c) => $c[1],
                array_filter($this->sent, fn ($c) => $c[0] === $command)
            ));
        }
    };
}

function pppoeTables(bool $online = true): array
{
    return [
        '/ppp/secret/print' => [
            ['.id' => '*A', 'name' => 'ali-home', 'profile' => '10mbps', 'disabled' => 'false'],
            ['.id' => '*B', 'name' => 'sara-shop', 'profile' => '10mbps', 'disabled' => 'false'],
            ['.id' => '*C', 'name' => 'umar-flat', 'profile' => '20mbps', 'disabled' => 'false'],
        ],
        '/ppp/profile/print' => [
            ['.id' => '*P1', 'name' => '10mbps', 'rate-limit' => '10M/10M'],
            ['.id' => '*P2', 'name' => '20mbps', 'rate-limit' => '20M/20M'],
        ],
        '/ppp/active/print' => $online
            ? [['.id' => '*S1', 'name' => 'ali-home', 'address' => '10.0.0.25', 'uptime' => '3h12m']]
            : [],
    ];
}

// ─── PPPoE changeProfile ──────────────────────────────────────

it('changes the profile and kicks an online subscriber so the new plan applies', function () {
    Event::fake([SessionDisconnected::class]);
    $router = makeLifecycleRouter(pppoeTables(online: true));

    $kicked = (new PppoeManager($router))->changeProfile('ali-home', '20mbps');

    expect($kicked)->toBeTrue()
        ->and($router->sentTo('/ppp/secret/set'))->toBe([['.id' => '*A', 'profile' => '20mbps']])
        ->and($router->sentTo('/ppp/active/remove'))->toBe([['.id' => '*S1']]);

    Event::assertDispatched(
        SessionDisconnected::class,
        fn ($e) => $e->username === 'ali-home' && $e->reason === 'profile-changed' && $e->ip === '10.0.0.25'
    );
});

it('changes the profile of an offline subscriber without kicking or throwing', function () {
    Event::fake([SessionDisconnected::class]);
    $router = makeLifecycleRouter(pppoeTables(online: false));

    $kicked = (new PppoeManager($router))->changeProfile('ali-home', '20mbps');

    expect($kicked)->toBeFalse()
        ->and($router->sentTo('/ppp/secret/set'))->toHaveCount(1)
        ->and($router->sentTo('/ppp/active/remove'))->toBeEmpty();
    Event::assertNotDispatched(SessionDisconnected::class);
});

it('leaves an online subscriber connected when kick is false', function () {
    $router = makeLifecycleRouter(pppoeTables(online: true));

    $kicked = (new PppoeManager($router))->changeProfile('ali-home', '20mbps', kick: false);

    expect($kicked)->toBeFalse()
        ->and($router->sentTo('/ppp/secret/set'))->toHaveCount(1)
        ->and($router->sentTo('/ppp/active/remove'))->toBeEmpty();
});

it('refuses to move a subscriber to a profile that does not exist', function () {
    $router = makeLifecycleRouter(pppoeTables());

    expect(fn () => (new PppoeManager($router))->changeProfile('ali-home', '50mbps'))
        ->toThrow(ResourceNotFoundException::class);

    expect($router->sentTo('/ppp/secret/set'))->toBeEmpty();
});

it('throws when changing the profile of an unknown subscriber', function () {
    $router = makeLifecycleRouter(pppoeTables());

    expect(fn () => (new PppoeManager($router))->changeProfile('ghost', '20mbps'))
        ->toThrow(ResourceNotFoundException::class);
});

it('validates changeProfile input', function () {
    $manager = new PppoeManager(makeLifecycleRouter(pppoeTables()));

    expect(fn () => $manager->changeProfile('', '20mbps'))->toThrow(ValidationException::class)
        ->and(fn () => $manager->changeProfile('ali-home', ''))->toThrow(ValidationException::class);
});

// ─── PPPoE bulkChangeProfile ──────────────────────────────────

it('bulk changes profiles and reports failures without aborting the run', function () {
    $router = makeLifecycleRouter(pppoeTables(online: true));

    $result = (new PppoeManager($router))->bulkChangeProfile(['ali-home', 'ghost', 'sara-shop'], '20mbps');

    expect($result['succeeded'])->toBe(['ali-home', 'sara-shop'])
        ->and($result['failed'])->toHaveKey('ghost')
        ->and($router->sentTo('/ppp/secret/set'))->toHaveCount(2);
});

it('checks the target profile once before touching any subscriber', function () {
    $router = makeLifecycleRouter(pppoeTables());

    expect(fn () => (new PppoeManager($router))->bulkChangeProfile(['ali-home', 'sara-shop'], 'nope'))
        ->toThrow(ResourceNotFoundException::class);

    expect($router->sentTo('/ppp/secret/set'))->toBeEmpty();
});

// ─── PPPoE suspend / unsuspend ────────────────────────────────

it('suspends a subscriber: disables the secret and drops the live session', function () {
    Event::fake([SessionDisconnected::class]);
    $router = makeLifecycleRouter(pppoeTables(online: true));

    $kicked = (new PppoeManager($router))->suspend('ali-home');

    expect($kicked)->toBeTrue()
        ->and($router->sentTo('/ppp/secret/disable'))->toBe([['.id' => '*A']])
        ->and($router->sentTo('/ppp/active/remove'))->toBe([['.id' => '*S1']]);

    Event::assertDispatched(SessionDisconnected::class, fn ($e) => $e->reason === 'suspended');
});

it('suspends an offline subscriber without throwing', function () {
    $router = makeLifecycleRouter(pppoeTables(online: false));

    $kicked = (new PppoeManager($router))->suspend('ali-home');

    expect($kicked)->toBeFalse()
        ->and($router->sentTo('/ppp/secret/disable'))->toHaveCount(1)
        ->and($router->sentTo('/ppp/active/remove'))->toBeEmpty();
});

it('throws when suspending an unknown subscriber', function () {
    expect(fn () => (new PppoeManager(makeLifecycleRouter(pppoeTables())))->suspend('ghost'))
        ->toThrow(ResourceNotFoundException::class);
});

it('unsuspends a subscriber by enabling the secret', function () {
    $router = makeLifecycleRouter(pppoeTables());

    (new PppoeManager($router))->unsuspend('ali-home');

    expect($router->sentTo('/ppp/secret/enable'))->toBe([['.id' => '*A']]);
});

it('throws when unsuspending an unknown subscriber', function () {
    expect(fn () => (new PppoeManager(makeLifecycleRouter(pppoeTables())))->unsuspend('ghost'))
        ->toThrow(ResourceNotFoundException::class);
});

// ─── PPPoE getSecretsByProfile ────────────────────────────────

it('returns every secret on a profile', function () {
    $secrets = (new PppoeManager(makeLifecycleRouter(pppoeTables())))->getSecretsByProfile('10mbps');

    expect(array_column($secrets, 'name'))->toBe(['ali-home', 'sara-shop']);
});

it('returns an empty list for a profile with no subscribers', function () {
    expect((new PppoeManager(makeLifecycleRouter(pppoeTables())))->getSecretsByProfile('100mbps'))->toBe([]);
});

// ─── PPPoE kickSession still works after the refactor ─────────

it('kickSession still disconnects and fires SessionDisconnected with reason manual', function () {
    Event::fake([SessionDisconnected::class]);
    $router = makeLifecycleRouter(pppoeTables(online: true));

    (new PppoeManager($router))->kickSession('ali-home');

    expect($router->sentTo('/ppp/active/remove'))->toBe([['.id' => '*S1']]);
    Event::assertDispatched(SessionDisconnected::class, fn ($e) => $e->reason === 'manual');
});

// ─── Hotspot kickUser ─────────────────────────────────────────

function hotspotTables(): array
{
    return [
        '/ip/hotspot/active/print' => [
            ['.id' => '*H1', 'user' => 'guest1', 'address' => '10.5.0.11'],
            ['.id' => '*H2', 'user' => 'guest1', 'address' => '10.5.0.12'],
            ['.id' => '*H3', 'user' => 'guest2', 'address' => '10.5.0.13'],
        ],
        '/ip/hotspot/user/profile/print' => [
            ['.id' => '*0', 'name' => 'default'],
            ['.id' => '*7', 'name' => '2h', 'rate-limit' => '2M/2M'],
        ],
    ];
}

it('kicks every session of a hotspot user and returns the count', function () {
    $router = makeLifecycleRouter(hotspotTables());

    $count = (new HotspotManager($router))->kickUser('guest1');

    expect($count)->toBe(2)
        ->and($router->sentTo('/ip/hotspot/active/remove'))->toBe([['.id' => '*H1'], ['.id' => '*H2']]);
});

it('returns 0 instead of throwing when the hotspot user is offline', function () {
    $router = makeLifecycleRouter(hotspotTables());

    expect((new HotspotManager($router))->kickUser('nobody'))->toBe(0)
        ->and($router->sentTo('/ip/hotspot/active/remove'))->toBeEmpty();
});

it('validates kickUser input', function () {
    expect(fn () => (new HotspotManager(makeLifecycleRouter(hotspotTables())))->kickUser(''))
        ->toThrow(ValidationException::class);
});

// ─── Hotspot updateProfile / deleteProfile ────────────────────

it('updates a hotspot profile by id', function () {
    $router = makeLifecycleRouter(hotspotTables());

    (new HotspotManager($router))->updateProfile('2h', ['rate-limit' => '5M/5M']);

    expect($router->sentTo('/ip/hotspot/user/profile/set'))->toBe([['.id' => '*7', 'rate-limit' => '5M/5M']]);
});

it('throws when updating a hotspot profile that does not exist', function () {
    expect(fn () => (new HotspotManager(makeLifecycleRouter(hotspotTables())))->updateProfile('nope', ['rate-limit' => '1M/1M']))
        ->toThrow(ResourceNotFoundException::class);
});

it('deletes a hotspot profile by id', function () {
    $router = makeLifecycleRouter(hotspotTables());

    (new HotspotManager($router))->deleteProfile('2h');

    expect($router->sentTo('/ip/hotspot/user/profile/remove'))->toBe([['.id' => '*7']]);
});

it('refuses to delete the built-in default hotspot profile', function () {
    $router = makeLifecycleRouter(hotspotTables());

    expect(fn () => (new HotspotManager($router))->deleteProfile('default'))
        ->toThrow(ValidationException::class);

    expect($router->sentTo('/ip/hotspot/user/profile/remove'))->toBeEmpty();
});

it('throws when deleting a hotspot profile that does not exist', function () {
    expect(fn () => (new HotspotManager(makeLifecycleRouter(hotspotTables())))->deleteProfile('nope'))
        ->toThrow(ResourceNotFoundException::class);
});
