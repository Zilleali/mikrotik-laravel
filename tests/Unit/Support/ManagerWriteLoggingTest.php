<?php

use Illuminate\Support\Facades\Log;
use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ApiException;
use ZillEAli\MikrotikLaravel\Services\ArpManager;
use ZillEAli\MikrotikLaravel\Services\BridgeManager;
use ZillEAli\MikrotikLaravel\Services\DhcpManager;
use ZillEAli\MikrotikLaravel\Services\DnsManager;
use ZillEAli\MikrotikLaravel\Services\FirewallManager;
use ZillEAli\MikrotikLaravel\Services\HotspotManager;
use ZillEAli\MikrotikLaravel\Services\InterfaceManager;
use ZillEAli\MikrotikLaravel\Services\IpAddressManager;
use ZillEAli\MikrotikLaravel\Services\IpPoolManager;
use ZillEAli\MikrotikLaravel\Services\NtpManager;
use ZillEAli\MikrotikLaravel\Services\PppoeManager;
use ZillEAli\MikrotikLaravel\Services\QueueManager;
use ZillEAli\MikrotikLaravel\Services\RadiusManager;
use ZillEAli\MikrotikLaravel\Services\RouteManager;
use ZillEAli\MikrotikLaravel\Services\RouterUserManager;
use ZillEAli\MikrotikLaravel\Services\ScriptManager;
use ZillEAli\MikrotikLaravel\Services\SyslogManager;
use ZillEAli\MikrotikLaravel\Services\VpnManager;
use ZillEAli\MikrotikLaravel\Services\WirelessManager;

/*
 * Every write method on a manager logs through MikrotikLogger after the
 * router accepted the command:
 *   critical (written at warning level) — destructive: remove/delete/flush
 *   warning                             — enable/disable, security-sensitive writes
 *   info                                — other creates/updates (configured level)
 */

/**
 * Fake client: every `print` returns one row that matches the identifiers used
 * in the dataset below, so lookups by name / address / MAC find an `.id`.
 * With $fail = true every non-print command throws, like a rejected write.
 */
function makeLoggingClient(bool $fail = false): RouterosClient
{
    return new class ($fail) extends RouterosClient {
        public function __construct(private bool $fail)
        {
            parent::__construct(host: '127.0.0.1');
        }

        public function query(string $command, array $params = [], array $queries = []): array
        {
            if (str_ends_with($command, '/print')) {
                return [[
                    '.id' => '*1',
                    'name' => 'target',
                    'address' => str_starts_with($command, '/ip/address') ? '10.0.0.1/24' : '10.0.0.1',
                    'mac-address' => 'AA:BB:CC:DD:EE:01',
                    'interface' => 'ether2',
                    'dst-address' => '10.10.0.0/24',
                    'topics' => 'info',
                    'action' => 'remote',
                    'disabled' => 'false',
                    'dynamic' => 'true',
                ]];
            }

            if ($this->fail) {
                throw new ApiException("failure: {$command}");
            }

            return [];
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

/**
 * Swap the Log facade for a collector that records [level, message, context].
 *
 * @return ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>}>
 */
function captureMikrotikLogs(): ArrayObject
{
    $records = new ArrayObject();
    $channel = new class ($records) {
        public function __construct(private ArrayObject $records)
        {
        }

        public function __call(string $level, array $args): void
        {
            $this->records[] = [$level, $args[0], $args[1] ?? []];
        }
    };

    Log::shouldReceive('channel')->andReturn($channel);

    return $records;
}

dataset('write methods', [
    // manager, method, args, expected channel level, manager key
    'arp addStaticArp' => [ArpManager::class, 'addStaticArp', ['10.0.0.1', 'AA:BB:CC:DD:EE:01', 'ether2'], 'info', 'arp'],
    'arp removeArp' => [ArpManager::class, 'removeArp', ['10.0.0.1'], 'warning', 'arp'],
    'arp flushArpCache' => [ArpManager::class, 'flushArpCache', [], 'warning', 'arp'],

    'bridge addBridge' => [BridgeManager::class, 'addBridge', [['name' => 'bridge1']], 'info', 'bridge'],
    'bridge removeBridge' => [BridgeManager::class, 'removeBridge', ['target'], 'warning', 'bridge'],
    'bridge addBridgePort' => [BridgeManager::class, 'addBridgePort', [['bridge' => 'bridge1', 'interface' => 'ether3']], 'info', 'bridge'],
    'bridge removeBridgePort' => [BridgeManager::class, 'removeBridgePort', ['ether2'], 'warning', 'bridge'],
    'bridge addBridgeFilter' => [BridgeManager::class, 'addBridgeFilter', [['chain' => 'forward', 'action' => 'drop']], 'warning', 'bridge'],

    'dhcp makeLeaseStatic' => [DhcpManager::class, 'makeLeaseStatic', ['AA:BB:CC:DD:EE:01'], 'info', 'dhcp'],
    'dhcp deleteLease' => [DhcpManager::class, 'deleteLease', ['AA:BB:CC:DD:EE:01'], 'warning', 'dhcp'],
    'dhcp addStaticLease' => [DhcpManager::class, 'addStaticLease', ['10.0.0.50', 'AA:BB:CC:DD:EE:05', 'dhcp-lan'], 'info', 'dhcp'],
    'dhcp enableServer' => [DhcpManager::class, 'enableServer', ['target'], 'warning', 'dhcp'],
    'dhcp disableServer' => [DhcpManager::class, 'disableServer', ['target'], 'warning', 'dhcp'],

    'dns setServers' => [DnsManager::class, 'setServers', [['8.8.8.8', '1.1.1.1']], 'info', 'dns'],
    'dns enableRemoteRequests' => [DnsManager::class, 'enableRemoteRequests', [], 'warning', 'dns'],
    'dns disableRemoteRequests' => [DnsManager::class, 'disableRemoteRequests', [], 'warning', 'dns'],
    'dns flushCache' => [DnsManager::class, 'flushCache', [], 'warning', 'dns'],
    'dns addStaticEntry' => [DnsManager::class, 'addStaticEntry', ['router.lan', '10.0.0.1'], 'info', 'dns'],
    'dns updateStaticEntry' => [DnsManager::class, 'updateStaticEntry', ['target', ['address' => '10.0.0.2']], 'info', 'dns'],
    'dns removeStaticEntry' => [DnsManager::class, 'removeStaticEntry', ['target'], 'warning', 'dns'],

    'firewall addFilterRule' => [FirewallManager::class, 'addFilterRule', [['chain' => 'input', 'action' => 'drop']], 'warning', 'firewall'],
    'firewall addNatRule' => [FirewallManager::class, 'addNatRule', [['chain' => 'srcnat', 'action' => 'masquerade']], 'warning', 'firewall'],
    'firewall addMangleRule' => [FirewallManager::class, 'addMangleRule', [['chain' => 'prerouting', 'action' => 'mark-packet']], 'warning', 'firewall'],

    'hotspot createUser' => [HotspotManager::class, 'createUser', [['name' => 'guest1', 'password' => 'p@ss', 'profile' => 'default']], 'info', 'hotspot'],
    'hotspot updateUser' => [HotspotManager::class, 'updateUser', ['target', ['profile' => '2h']], 'info', 'hotspot'],
    'hotspot enableUser' => [HotspotManager::class, 'enableUser', ['target'], 'warning', 'hotspot'],
    'hotspot disableUser' => [HotspotManager::class, 'disableUser', ['target'], 'warning', 'hotspot'],
    'hotspot createProfile' => [HotspotManager::class, 'createProfile', [['name' => '2h']], 'info', 'hotspot'],
    'hotspot updateProfile' => [HotspotManager::class, 'updateProfile', ['target', ['rate-limit' => '5M/5M']], 'info', 'hotspot'],
    'hotspot deleteProfile' => [HotspotManager::class, 'deleteProfile', ['target'], 'warning', 'hotspot'],
    'hotspot kickUser' => [HotspotManager::class, 'kickUser', ['target'], 'warning', 'hotspot'],

    'interface enableInterface' => [InterfaceManager::class, 'enableInterface', ['target'], 'warning', 'interface'],
    'interface disableInterface' => [InterfaceManager::class, 'disableInterface', ['target'], 'warning', 'interface'],

    'ip-address addAddress' => [IpAddressManager::class, 'addAddress', [['address' => '10.0.0.5/24', 'interface' => 'ether2']], 'info', 'ip-address'],
    'ip-address updateAddress' => [IpAddressManager::class, 'updateAddress', ['10.0.0.1/24', ['comment' => 'lan']], 'info', 'ip-address'],
    'ip-address removeAddress' => [IpAddressManager::class, 'removeAddress', ['10.0.0.1/24'], 'warning', 'ip-address'],
    'ip-address enableAddress' => [IpAddressManager::class, 'enableAddress', ['10.0.0.1/24'], 'warning', 'ip-address'],
    'ip-address disableAddress' => [IpAddressManager::class, 'disableAddress', ['10.0.0.1/24'], 'warning', 'ip-address'],

    'ip-pool createPool' => [IpPoolManager::class, 'createPool', [['name' => 'pool1', 'ranges' => '10.1.0.2-10.1.0.254']], 'info', 'ip-pool'],
    'ip-pool deletePool' => [IpPoolManager::class, 'deletePool', ['target'], 'warning', 'ip-pool'],

    'ntp enable' => [NtpManager::class, 'enable', [], 'warning', 'ntp'],
    'ntp disable' => [NtpManager::class, 'disable', [], 'warning', 'ntp'],
    'ntp setServers' => [NtpManager::class, 'setServers', ['162.159.200.1', '162.159.200.123'], 'info', 'ntp'],
    'ntp setServersByDns' => [NtpManager::class, 'setServersByDns', ['pool.ntp.org'], 'info', 'ntp'],
    'ntp setTimezone' => [NtpManager::class, 'setTimezone', ['Asia/Karachi'], 'info', 'ntp'],

    'pppoe createSecret' => [PppoeManager::class, 'createSecret', [['name' => 'ali-home', 'password' => 's3cret', 'profile' => '10mbps']], 'info', 'pppoe'],
    'pppoe updateSecret' => [PppoeManager::class, 'updateSecret', ['target', ['profile' => '20mbps']], 'info', 'pppoe'],
    'pppoe createProfile' => [PppoeManager::class, 'createProfile', [['name' => '10mbps']], 'info', 'pppoe'],
    'pppoe changeProfile' => [PppoeManager::class, 'changeProfile', ['target', 'target'], 'warning', 'pppoe'],
    'pppoe suspend' => [PppoeManager::class, 'suspend', ['target'], 'warning', 'pppoe'],
    'pppoe unsuspend' => [PppoeManager::class, 'unsuspend', ['target'], 'warning', 'pppoe'],

    'queue createSimpleQueue' => [QueueManager::class, 'createSimpleQueue', [['name' => 'ali-home', 'target' => '10.0.0.25/32', 'max-limit' => '10M/10M']], 'info', 'queue'],
    'queue updateQueue' => [QueueManager::class, 'updateQueue', ['target', ['max-limit' => '20M/20M']], 'info', 'queue'],
    'queue enableQueue' => [QueueManager::class, 'enableQueue', ['target'], 'warning', 'queue'],
    'queue disableQueue' => [QueueManager::class, 'disableQueue', ['target'], 'warning', 'queue'],
    'queue createTreeQueue' => [QueueManager::class, 'createTreeQueue', [['name' => 'down', 'parent' => 'global']], 'info', 'queue'],

    'radius addServer' => [RadiusManager::class, 'addServer', [['address' => '10.0.0.9', 'secret' => 'radsecret', 'service' => 'ppp']], 'warning', 'radius'],
    'radius updateServer' => [RadiusManager::class, 'updateServer', ['10.0.0.1', ['timeout' => '3s']], 'warning', 'radius'],
    'radius removeServer' => [RadiusManager::class, 'removeServer', ['10.0.0.1'], 'warning', 'radius'],
    'radius enableServer' => [RadiusManager::class, 'enableServer', ['10.0.0.1'], 'warning', 'radius'],
    'radius disableServer' => [RadiusManager::class, 'disableServer', ['10.0.0.1'], 'warning', 'radius'],
    'radius enableIncoming' => [RadiusManager::class, 'enableIncoming', [], 'warning', 'radius'],

    'route addRoute' => [RouteManager::class, 'addRoute', ['10.20.0.0/24', '10.0.0.254'], 'warning', 'route'],
    'route updateRoute' => [RouteManager::class, 'updateRoute', ['10.10.0.0/24', ['distance' => '2']], 'warning', 'route'],
    'route removeRoute' => [RouteManager::class, 'removeRoute', ['10.10.0.0/24'], 'warning', 'route'],
    'route enableRoute' => [RouteManager::class, 'enableRoute', ['10.10.0.0/24'], 'warning', 'route'],
    'route disableRoute' => [RouteManager::class, 'disableRoute', ['10.10.0.0/24'], 'warning', 'route'],

    'system addUser' => [RouterUserManager::class, 'addUser', [['name' => 'noc', 'password' => 'n0c-pass', 'group' => 'read']], 'warning', 'system'],
    'system updateUser' => [RouterUserManager::class, 'updateUser', ['target', ['group' => 'write']], 'warning', 'system'],
    'system enableUser' => [RouterUserManager::class, 'enableUser', ['target'], 'warning', 'system'],
    'system disableUser' => [RouterUserManager::class, 'disableUser', ['target'], 'warning', 'system'],
    'system addGroup' => [RouterUserManager::class, 'addGroup', ['noc', 'read,test'], 'warning', 'system'],

    'script addScript' => [ScriptManager::class, 'addScript', ['backup', ':log info "hi"'], 'warning', 'script'],
    'script updateScript' => [ScriptManager::class, 'updateScript', ['target', ['source' => ':log info "x"']], 'warning', 'script'],
    'script addScheduler' => [ScriptManager::class, 'addScheduler', ['nightly', 'backup'], 'warning', 'script'],
    'script updateScheduler' => [ScriptManager::class, 'updateScheduler', ['target', ['interval' => '12h']], 'warning', 'script'],
    'script removeScheduler' => [ScriptManager::class, 'removeScheduler', ['target'], 'warning', 'script'],

    'syslog addRemoteTarget' => [SyslogManager::class, 'addRemoteTarget', ['siem', '10.0.0.50'], 'info', 'syslog'],
    'syslog updateTarget' => [SyslogManager::class, 'updateTarget', ['target', ['remote-port' => '5514']], 'info', 'syslog'],
    'syslog removeTarget' => [SyslogManager::class, 'removeTarget', ['target'], 'warning', 'syslog'],
    'syslog addRule' => [SyslogManager::class, 'addRule', ['error', 'siem'], 'info', 'syslog'],
    'syslog removeRule' => [SyslogManager::class, 'removeRule', ['info', 'remote'], 'warning', 'syslog'],

    'vpn addWireGuardPeer' => [VpnManager::class, 'addWireGuardPeer', [['interface' => 'wg0', 'public-key' => 'cHVia2V5', 'allowed-address' => '10.99.0.2/32']], 'warning', 'vpn'],

    'wireless addToAccessList' => [WirelessManager::class, 'addToAccessList', ['AA:BB:CC:DD:EE:02'], 'warning', 'wireless'],
    'wireless removeFromAccessList' => [WirelessManager::class, 'removeFromAccessList', ['AA:BB:CC:DD:EE:01'], 'warning', 'wireless'],
]);

it('logs the write once, after the router accepts it', function (string $class, string $method, array $args, string $level, string $key) {
    config(['mikrotik.logging.enabled' => true, 'mikrotik.logging.level' => 'info']);
    $logs = captureMikrotikLogs();

    (new $class(makeLoggingClient()))->{$method}(...$args);

    $mine = array_values(array_filter(
        $logs->getArrayCopy(),
        fn (array $r) => str_starts_with($r[1], "[mikrotik.{$key}] {$method}")
    ));

    expect($mine)->toHaveCount(1)
        ->and($mine[0][0])->toBe($level)
        ->and($mine[0][2]['manager'])->toBe($key);
})->with('write methods');

it('does not log a write the router rejected', function (string $class, string $method, array $args) {
    config(['mikrotik.logging.enabled' => true]);
    $logs = captureMikrotikLogs();

    expect(fn () => (new $class(makeLoggingClient(fail: true)))->{$method}(...$args))
        ->toThrow(ApiException::class);

    $mine = array_filter($logs->getArrayCopy(), fn (array $r) => str_contains($r[1], " {$method}"));
    expect($mine)->toBeEmpty();
})->with('write methods');

it('never writes passwords or secrets into log context', function () {
    config(['mikrotik.logging.enabled' => true]);
    $logs = captureMikrotikLogs();
    $client = makeLoggingClient();

    (new PppoeManager($client))->createSecret(['name' => 'ali-home', 'password' => 's3cret', 'profile' => '10mbps']);
    (new PppoeManager($client))->updateSecret('target', ['password' => 'n3w-s3cret']);
    (new HotspotManager($client))->createUser(['name' => 'guest1', 'password' => 'p@ss']);
    (new RouterUserManager($client))->addUser(['name' => 'noc', 'password' => 'n0c-pass', 'group' => 'read']);
    (new RouterUserManager($client))->updateUser('target', ['password' => 'other-pass']);
    (new RadiusManager($client))->addServer(['address' => '10.0.0.9', 'secret' => 'radsecret', 'service' => 'ppp']);

    $dump = json_encode($logs->getArrayCopy());

    expect($logs->count())->toBeGreaterThanOrEqual(6)
        ->and($dump)->not->toContain('s3cret')
        ->and($dump)->not->toContain('p@ss')
        ->and($dump)->not->toContain('n0c-pass')
        ->and($dump)->not->toContain('other-pass')
        ->and($dump)->not->toContain('radsecret')
        // updates record which fields changed, not their values
        ->and($dump)->toContain('"fields":["password"]');
});

it('logs nothing when logging is disabled', function () {
    config(['mikrotik.logging.enabled' => false]);
    $logs = captureMikrotikLogs();

    (new ArpManager(makeLoggingClient()))->removeArp('10.0.0.1');
    (new QueueManager(makeLoggingClient()))->createSimpleQueue(['name' => 'q', 'target' => '10.0.0.25/32']);

    expect($logs)->toHaveCount(0);
});

it('logs generateVouchers once as a summary plus one createUser per voucher', function () {
    config(['mikrotik.logging.enabled' => true, 'mikrotik.logging.level' => 'info']);
    $logs = captureMikrotikLogs();

    (new HotspotManager(makeLoggingClient()))->generateVouchers(3, '2h');

    $messages = array_column($logs->getArrayCopy(), 1);
    $summary = array_values(array_filter($logs->getArrayCopy(), fn ($r) => str_contains($r[1], 'generateVouchers')));

    expect(array_filter($messages, fn ($m) => str_contains($m, 'createUser')))->toHaveCount(3)
        ->and($summary)->toHaveCount(1)
        ->and($summary[0][2])->toMatchArray(['count' => 3, 'profile' => '2h'])
        ->and(json_encode($logs->getArrayCopy()))->not->toContain('password');
});
