<?php

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Services\ArpManager;
use ZillEAli\MikrotikLaravel\Services\BridgeManager;
use ZillEAli\MikrotikLaravel\Services\DhcpManager;
use ZillEAli\MikrotikLaravel\Services\DnsManager;
use ZillEAli\MikrotikLaravel\Services\HotspotManager;
use ZillEAli\MikrotikLaravel\Services\InterfaceManager;
use ZillEAli\MikrotikLaravel\Services\IpAddressManager;
use ZillEAli\MikrotikLaravel\Services\IpPoolManager;
use ZillEAli\MikrotikLaravel\Services\PppoeManager;
use ZillEAli\MikrotikLaravel\Services\QueueManager;
use ZillEAli\MikrotikLaravel\Services\RadiusManager;
use ZillEAli\MikrotikLaravel\Services\RouteManager;
use ZillEAli\MikrotikLaravel\Services\RouterUserManager;
use ZillEAli\MikrotikLaravel\Services\ScriptManager;
use ZillEAli\MikrotikLaravel\Services\SessionMonitor;
use ZillEAli\MikrotikLaravel\Services\SyslogManager;
use ZillEAli\MikrotikLaravel\Services\UsageTracker;

/*
 * v1.9.0 adds a nullable findX() for every getX() lookup that returns null.
 * In 1.x getX() keeps returning null (it delegates to findX()); from v2.0
 * getX() will throw ResourceNotFoundException instead.
 */

/** Fake router whose `print` results are filtered by `key=value` queries. */
function makeFindRouter(array $tables): RouterosClient
{
    return new class ($tables) extends RouterosClient {
        public function __construct(private array $tables)
        {
            parent::__construct(host: '127.0.0.1');
        }

        public function query(string $command, array $params = [], array $queries = []): array
        {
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
    };
}

/** A router with one matching row in every table the lookups read. */
function findTables(): array
{
    return [
        '/ip/arp/print' => [['.id' => '*1', 'address' => '10.0.0.7', 'mac-address' => 'AA:BB:CC:DD:EE:07', 'interface' => 'ether2']],
        '/interface/bridge/print' => [['.id' => '*1', 'name' => 'bridge1']],
        '/ip/dhcp-server/lease/print' => [['.id' => '*1', 'address' => '192.168.88.20', 'mac-address' => 'AA:BB:CC:DD:EE:20']],
        '/ip/dns/static/print' => [['.id' => '*1', 'name' => 'router.lan', 'address' => '10.0.0.1']],
        '/ip/hotspot/user/print' => [['.id' => '*1', 'name' => 'guest1', 'profile' => 'default']],
        '/ip/hotspot/active/print' => [['.id' => '*H', 'user' => 'guest1', 'address' => '10.5.0.11']],
        '/interface/print' => [['.id' => '*1', 'name' => 'ether1', 'type' => 'ether']],
        '/ip/address/print' => [['.id' => '*1', 'address' => '10.0.0.1/24', 'interface' => 'ether2']],
        '/ip/pool/print' => [['.id' => '*1', 'name' => 'pppoe-pool', 'ranges' => '10.1.0.2-10.1.0.254']],
        '/ppp/secret/print' => [['.id' => '*1', 'name' => 'ali-home', 'profile' => '10mbps']],
        '/ppp/active/print' => [['.id' => '*S', 'name' => 'ali-home', 'address' => '10.1.0.25', 'uptime' => '1h', 'bytes-in' => '1048576', 'bytes-out' => '2097152']],
        '/queue/simple/print' => [['.id' => '*1', 'name' => 'ali-home', 'target' => '10.1.0.25/32']],
        '/radius/print' => [['.id' => '*1', 'address' => '10.0.0.9', 'service' => 'ppp']],
        '/ip/route/print' => [
            ['.id' => '*1', 'dst-address' => '0.0.0.0/0', 'gateway' => '203.0.113.1'],
            ['.id' => '*2', 'dst-address' => '10.20.0.0/24', 'gateway' => '10.0.0.254'],
        ],
        '/user/print' => [['.id' => '*1', 'name' => 'noc', 'group' => 'read']],
        '/system/script/print' => [['.id' => '*1', 'name' => 'backup']],
        '/system/scheduler/print' => [['.id' => '*1', 'name' => 'nightly']],
        '/system/logging/action/print' => [['.id' => '*1', 'name' => 'siem', 'target' => 'remote']],
    ];
}

dataset('lookups', [
    // manager, getX, findX, args that match a row, args that match nothing
    'arp by ip' => [ArpManager::class, 'getArpByIp', 'findArpByIp', ['10.0.0.7'], ['10.0.0.99']],
    'arp by mac' => [ArpManager::class, 'getArpByMac', 'findArpByMac', ['AA:BB:CC:DD:EE:07'], ['AA:BB:CC:DD:EE:99']],
    'mac by ip' => [ArpManager::class, 'getMacByIp', 'findMacByIp', ['10.0.0.7'], ['10.0.0.99']],
    'ip by mac' => [ArpManager::class, 'getIpByMac', 'findIpByMac', ['AA:BB:CC:DD:EE:07'], ['AA:BB:CC:DD:EE:99']],
    'bridge' => [BridgeManager::class, 'getBridge', 'findBridge', ['bridge1'], ['bridge9']],
    'dhcp lease by mac' => [DhcpManager::class, 'getLeaseByMac', 'findLeaseByMac', ['AA:BB:CC:DD:EE:20'], ['AA:BB:CC:DD:EE:99']],
    'dhcp lease by ip' => [DhcpManager::class, 'getLeaseByIp', 'findLeaseByIp', ['192.168.88.20'], ['192.168.88.99']],
    'dns static entry' => [DnsManager::class, 'getStaticEntry', 'findStaticEntry', ['router.lan'], ['nas.lan']],
    'hotspot user' => [HotspotManager::class, 'getUser', 'findUser', ['guest1'], ['guest9']],
    'interface' => [InterfaceManager::class, 'getInterface', 'findInterface', ['ether1'], ['ether9']],
    'ip address' => [IpAddressManager::class, 'getAddress', 'findAddress', ['10.0.0.1/24'], ['10.0.9.1/24']],
    'ip pool' => [IpPoolManager::class, 'getPool', 'findPool', ['pppoe-pool'], ['dhcp-pool']],
    'pppoe secret' => [PppoeManager::class, 'getSecret', 'findSecret', ['ali-home'], ['ghost']],
    'pppoe session by ip' => [PppoeManager::class, 'getSecretByIp', 'findSecretByIp', ['10.1.0.25'], ['10.1.0.99']],
    'simple queue' => [QueueManager::class, 'getSimpleQueue', 'findSimpleQueue', ['ali-home'], ['ghost']],
    'radius server' => [RadiusManager::class, 'getServer', 'findServer', ['10.0.0.9'], ['10.0.0.99']],
    'route by destination' => [RouteManager::class, 'getRouteByDestination', 'findRouteByDestination', ['10.20.0.0/24'], ['10.99.0.0/24']],
    'router user' => [RouterUserManager::class, 'getUser', 'findUser', ['noc'], ['ghost']],
    'script' => [ScriptManager::class, 'getScript', 'findScript', ['backup'], ['restore']],
    'scheduler' => [ScriptManager::class, 'getScheduler', 'findScheduler', ['nightly'], ['hourly']],
    'session (pppoe)' => [SessionMonitor::class, 'getUserSession', 'findUserSession', ['ali-home'], ['ghost']],
    'session (hotspot)' => [SessionMonitor::class, 'getUserSession', 'findUserSession', ['guest1'], ['ghost']],
    'syslog target' => [SyslogManager::class, 'getTarget', 'findTarget', ['siem'], ['nope']],
    'pppoe usage' => [UsageTracker::class, 'getPppoeUserUsage', 'findPppoeUserUsage', ['ali-home'], ['ghost']],
]);

it('findX() returns the matching row', function (string $class, string $get, string $find, array $hit) {
    $manager = new $class(makeFindRouter(findTables()));

    expect($manager->{$find}(...$hit))->not->toBeNull();
})->with('lookups');

it('findX() returns null when nothing matches', function (string $class, string $get, string $find, array $hit, array $miss) {
    $manager = new $class(makeFindRouter(findTables()));

    expect($manager->{$find}(...$miss))->toBeNull();
})->with('lookups');

it('getX() still behaves exactly like findX() in 1.x', function (string $class, string $get, string $find, array $hit, array $miss) {
    $manager = new $class(makeFindRouter(findTables()));

    expect($manager->{$get}(...$hit))->toBe($manager->{$find}(...$hit))
        ->and($manager->{$get}(...$miss))->toBeNull();
})->with('lookups');

it('findDefaultRoute() returns the 0.0.0.0/0 route, or null when there is none', function () {
    $withDefault = new RouteManager(makeFindRouter(findTables()));
    $withoutDefault = new RouteManager(makeFindRouter(['/ip/route/print' => [['.id' => '*2', 'dst-address' => '10.20.0.0/24']]]));

    expect($withDefault->findDefaultRoute()['gateway'])->toBe('203.0.113.1')
        ->and($withDefault->getDefaultRoute())->toBe($withDefault->findDefaultRoute())
        ->and($withoutDefault->findDefaultRoute())->toBeNull()
        ->and($withoutDefault->getDefaultRoute())->toBeNull();
});

it('findX() types match getX() — scalar lookups return strings', function () {
    $arp = new ArpManager(makeFindRouter(findTables()));

    expect($arp->findMacByIp('10.0.0.7'))->toBe('AA:BB:CC:DD:EE:07')
        ->and($arp->findIpByMac('AA:BB:CC:DD:EE:07'))->toBe('10.0.0.7');
});

it('every nullable getX() lookup has a findX() twin', function () {
    $missing = [];

    foreach (glob(__DIR__ . '/../../../src/Services/*.php') as $file) {
        $class = 'ZillEAli\\MikrotikLaravel\\Services\\' . basename($file, '.php');

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();

            if (! str_starts_with($method->getName(), 'get') || ! $type instanceof ReflectionNamedType || ! $type->allowsNull()) {
                continue;
            }

            // getTemperature(): null means "no sensor", a valid answer — not a failed lookup.
            if ($method->getName() === 'getTemperature') {
                continue;
            }

            $find = 'find' . substr($method->getName(), 3);

            if (! method_exists($class, $find)) {
                $missing[] = basename($file, '.php') . '::' . $method->getName();
            }
        }
    }

    expect($missing)->toBe([]);
});
