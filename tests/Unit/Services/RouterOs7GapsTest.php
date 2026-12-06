<?php

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ApiException;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Exceptions\ValidationException;
use ZillEAli\MikrotikLaravel\Facades\MikroTik;
use ZillEAli\MikrotikLaravel\Services\DhcpManager;
use ZillEAli\MikrotikLaravel\Services\IpPoolManager;
use ZillEAli\MikrotikLaravel\Services\WirelessManager;
use ZillEAli\MikrotikLaravel\Testing\MikrotikFake;

/**
 * Fake router for RouterOS 7 tests.
 *  - `print` returns the configured rows, filtered by `key=value` queries
 *  - any command under a menu listed in $missingMenus throws ApiException,
 *    like RouterOS answering "no such command prefix" for an absent package
 *  - every command is recorded in $sent as [command, params]
 */
function makeRos7Router(array $tables = [], array $missingMenus = []): RouterosClient
{
    return new class ($tables, $missingMenus) extends RouterosClient {
        /** @var list<array{0: string, 1: array<string, string>}> */
        public array $sent = [];

        public function __construct(private array $tables, private array $missingMenus)
        {
            parent::__construct(host: '127.0.0.1');
        }

        public function query(string $command, array $params = [], array $queries = []): array
        {
            $this->sent[] = [$command, $params];

            foreach ($this->missingMenus as $menu) {
                if (str_starts_with($command, $menu . '/')) {
                    throw new ApiException('no such command prefix', $command);
                }
            }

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

        /** @return list<string> commands sent, in order */
        public function commands(): array
        {
            return array_column($this->sent, 0);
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

// ─── Wireless driver detection ────────────────────────────────

it('auto-detects the legacy wireless package when /interface/wireless answers', function () {
    $router = makeRos7Router([
        '/interface/wireless/registration-table/print' => [
            ['.id' => '*1', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'interface' => 'wlan1', 'signal-strength' => '-61dBm'],
        ],
    ]);

    $manager = new WirelessManager($router);

    expect($manager->getDriver())->toBe('wireless')
        ->and($manager->isWifiPackage())->toBeFalse()
        ->and($manager->getRegistrationTable()[0]['signal-strength'])->toBe('-61dBm');
});

it('auto-detects the RouterOS 7 wifi package when the legacy menu is absent', function () {
    $router = makeRos7Router([
        '/interface/wifi/registration-table/print' => [
            ['.id' => '*1', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'interface' => 'wifi1', 'signal' => '-58'],
        ],
    ], missingMenus: ['/interface/wireless']);

    $manager = new WirelessManager($router);
    $table = $manager->getRegistrationTable();

    expect($manager->getDriver())->toBe('wifi')
        ->and($manager->isWifiPackage())->toBeTrue()
        ->and($table[0]['signal'])->toBe('-58')
        ->and($table[0]['signal-strength'])->toBe('-58')
        ->and($router->commands())->toContain('/interface/wifi/registration-table/print');
});

it('auto-detects wifiwave2 on RouterOS 7.12 and earlier', function () {
    $router = makeRos7Router(missingMenus: ['/interface/wireless', '/interface/wifi']);

    $manager = new WirelessManager($router);
    $manager->getInterfaces();

    expect($manager->getDriver())->toBe('wifiwave2')
        ->and($router->commands())->toContain('/interface/wifiwave2/print');
});

it('falls back to the legacy driver when the router has no wireless menu at all', function () {
    $router = makeRos7Router(missingMenus: ['/interface/wireless', '/interface/wifi', '/interface/wifiwave2']);

    expect((new WirelessManager($router))->getDriver())->toBe('wireless');
});

it('probes the router only once per manager', function () {
    $router = makeRos7Router(missingMenus: ['/interface/wireless']);
    $manager = new WirelessManager($router);

    $manager->getRegistrationTable();
    $manager->getAccessList();
    $manager->getConnectedClientsCount();

    $probes = array_filter($router->commands(), fn ($c) => in_array($c, ['/interface/wireless/print', '/interface/wifi/print'], true));

    expect($probes)->toHaveCount(2); // wireless (trapped) + wifi (answered), never again
});

it('does not probe when a driver is forced', function () {
    $router = makeRos7Router();
    $manager = new WirelessManager($router, 'wifi');

    $manager->getRegistrationTable();

    expect($manager->getDriver())->toBe('wifi')
        ->and($router->commands())->toBe(['/interface/wifi/registration-table/print']);
});

it('keeps an existing signal-strength value on the wifi package', function () {
    $router = makeRos7Router([
        '/interface/wifi/registration-table/print' => [['signal' => '-58', 'signal-strength' => '-57']],
    ]);

    expect((new WirelessManager($router, 'wifi'))->getRegistrationTable()[0]['signal-strength'])->toBe('-57');
});

it('rejects an unknown wireless driver', function () {
    expect(fn () => new WirelessManager(makeRos7Router(), 'wifi6'))
        ->toThrow(ValidationException::class);
});

it('manages the access list under the wifi menu', function () {
    $router = makeRos7Router([
        '/interface/wifi/access-list/print' => [['.id' => '*9', 'mac-address' => 'AA:BB:CC:DD:EE:01']],
    ]);
    $manager = new WirelessManager($router, 'wifi');

    $manager->addToAccessList('AA:BB:CC:DD:EE:02', ['action' => 'accept']);
    $manager->removeFromAccessList('AA:BB:CC:DD:EE:01');

    expect($router->sentTo('/interface/wifi/access-list/add'))->toBe([['mac-address' => 'AA:BB:CC:DD:EE:02', 'action' => 'accept']])
        ->and($router->sentTo('/interface/wifi/access-list/remove'))->toBe([['.id' => '*9']]);
});

it('passes the configured wireless driver from config to MikroTik::wireless()', function () {
    config(['mikrotik.wireless.driver' => 'wifi']);
    MikrotikFake::fake();

    expect(MikroTik::wireless()->getDriver())->toBe('wifi');
});

it('defaults MikroTik::wireless() to auto-detection', function () {
    config(['mikrotik.wireless' => null]);
    MikrotikFake::fake();

    // The fake answers every command, so auto resolves to the legacy menu.
    expect(MikroTik::wireless()->getDriver())->toBe('wireless');
});

// ─── DHCP ─────────────────────────────────────────────────────

function dhcpTables(): array
{
    return [
        '/ip/dhcp-server/lease/print' => [
            ['.id' => '*L1', 'address' => '192.168.88.20', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'dynamic' => 'true'],
        ],
        '/ip/dhcp-server/print' => [
            ['.id' => '*D1', 'name' => 'dhcp-lan', 'interface' => 'bridge', 'disabled' => 'false'],
        ],
    ];
}

it('makes a dynamic lease static with the make-static command', function () {
    $router = makeRos7Router(dhcpTables());

    (new DhcpManager($router))->makeLeaseStatic('aa:bb:cc:dd:ee:01');

    expect($router->sentTo('/ip/dhcp-server/lease/make-static'))->toBe([['.id' => '*L1']])
        ->and($router->sentTo('/ip/dhcp-server/lease/set'))->toBeEmpty();
});

it('adds a static lease with optional server and comment', function () {
    $router = makeRos7Router();
    $manager = new DhcpManager($router);

    $manager->addStaticLease('192.168.88.50', 'AA:BB:CC:DD:EE:FF', 'dhcp-lan', 'NVR camera');
    $manager->addStaticLease('192.168.88.51', 'AA:BB:CC:DD:EE:FE');

    expect($router->sentTo('/ip/dhcp-server/lease/add'))->toBe([
        ['address' => '192.168.88.50', 'mac-address' => 'AA:BB:CC:DD:EE:FF', 'server' => 'dhcp-lan', 'comment' => 'NVR camera'],
        ['address' => '192.168.88.51', 'mac-address' => 'AA:BB:CC:DD:EE:FE'],
    ]);
});

it('validates addStaticLease input', function () {
    $manager = new DhcpManager(makeRos7Router());

    expect(fn () => $manager->addStaticLease('999.1.1.1', 'AA:BB:CC:DD:EE:FF'))->toThrow(ValidationException::class)
        ->and(fn () => $manager->addStaticLease('192.168.88.50', 'not-a-mac'))->toThrow(ValidationException::class);
});

it('enables and disables a DHCP server by name', function () {
    $router = makeRos7Router(dhcpTables());
    $manager = new DhcpManager($router);

    $manager->disableServer('dhcp-lan');
    $manager->enableServer('dhcp-lan');

    expect($router->sentTo('/ip/dhcp-server/disable'))->toBe([['.id' => '*D1']])
        ->and($router->sentTo('/ip/dhcp-server/enable'))->toBe([['.id' => '*D1']]);
});

it('throws when toggling a DHCP server that does not exist', function () {
    $manager = new DhcpManager(makeRos7Router(dhcpTables()));

    expect(fn () => $manager->enableServer('dhcp-guest'))->toThrow(ResourceNotFoundException::class)
        ->and(fn () => $manager->disableServer('dhcp-guest'))->toThrow(ResourceNotFoundException::class);
});

// ─── IP Pool utilization ──────────────────────────────────────

function poolTables(): array
{
    return [
        '/ip/pool/print' => [
            ['.id' => '*1', 'name' => 'pppoe-pool', 'ranges' => '10.0.0.2-10.0.0.11'],
            ['.id' => '*2', 'name' => 'dhcp-pool', 'ranges' => '192.168.88.10-192.168.88.19,192.168.89.0/30'],
            ['.id' => '*3', 'name' => 'empty-pool', 'ranges' => ''],
        ],
        '/ip/pool/used/print' => [
            ['pool' => 'pppoe-pool', 'address' => '10.0.0.2'],
            ['pool' => 'pppoe-pool', 'address' => '10.0.0.3'],
            ['pool' => 'pppoe-pool', 'address' => '10.0.0.4'],
            ['pool' => 'dhcp-pool', 'address' => '192.168.88.10'],
        ],
    ];
}

it('counts addresses in RouterOS pool ranges', function (string $ranges, int $expected) {
    expect((new IpPoolManager(makeRos7Router()))->countRangeAddresses($ranges))->toBe($expected);
})->with([
    'single range' => ['10.0.0.2-10.0.0.254', 253],
    'single ip' => ['10.0.0.5', 1],
    'cidr /24' => ['10.0.1.0/24', 256],
    'cidr /32' => ['10.0.1.7/32', 1],
    'mixed list' => ['10.0.0.2-10.0.0.11, 10.0.1.0/30,10.0.2.1', 15],
    'reversed range ignored' => ['10.0.0.9-10.0.0.1', 0],
    'garbage and ipv6 ignored' => ['nope,2001:db8::1-2001:db8::ff', 0],
    'empty' => ['', 0],
]);

it('reports utilization of one pool', function () {
    $util = (new IpPoolManager(makeRos7Router(poolTables())))->getUtilization('pppoe-pool');

    expect($util)->toBe(['pool' => 'pppoe-pool', 'total' => 10, 'used' => 3, 'free' => 7, 'percent' => 30.0]);
});

it('reports 0 percent for a pool with no usable ranges', function () {
    $util = (new IpPoolManager(makeRos7Router(poolTables())))->getUtilization('empty-pool');

    expect($util['total'])->toBe(0)->and($util['percent'])->toBe(0.0);
});

it('throws for utilization of an unknown pool', function () {
    expect(fn () => (new IpPoolManager(makeRos7Router(poolTables())))->getUtilization('nope'))
        ->toThrow(ResourceNotFoundException::class);
});

it('reports utilization of every pool, fullest first, in two API calls', function () {
    $router = makeRos7Router(poolTables());

    $all = (new IpPoolManager($router))->getAllUtilization();

    expect(array_column($all, 'pool'))->toBe(['pppoe-pool', 'dhcp-pool', 'empty-pool'])
        ->and($all[1])->toBe(['pool' => 'dhcp-pool', 'total' => 14, 'used' => 1, 'free' => 13, 'percent' => 7.1])
        ->and($router->commands())->toHaveCount(2);
});
