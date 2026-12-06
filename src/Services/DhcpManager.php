<?php

namespace ZillEAli\MikrotikLaravel\Services;

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Support\HasIdValidation;
use ZillEAli\MikrotikLaravel\Support\HasValidation;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/**
 * DhcpManager
 *
 * Manages MikroTik DHCP server leases and servers.
 *
 * Usage:
 *  $manager = new DhcpManager($client);
 *  $manager->getLeases();
 *  $manager->getLeaseByMac('AA:BB:CC:DD:EE:FF');
 *  $manager->makeLeaseStatic('AA:BB:CC:DD:EE:FF');
 *
 * @package ZillEAli\MikrotikLaravel\Services
 * @author  Zill E Ali <zilleali1245@gmail.com>
 * @link    https://zilleali.com
 */
class DhcpManager
{
    use HasIdValidation;
    use HasValidation;

    private const CMD_LEASE_PRINT = '/ip/dhcp-server/lease/print';
    private const CMD_LEASE_ADD = '/ip/dhcp-server/lease/add';
    private const CMD_LEASE_MAKE_STATIC = '/ip/dhcp-server/lease/make-static';
    private const CMD_LEASE_REMOVE = '/ip/dhcp-server/lease/remove';
    private const CMD_SERVER_PRINT = '/ip/dhcp-server/print';
    private const CMD_SERVER_ENABLE = '/ip/dhcp-server/enable';
    private const CMD_SERVER_DISABLE = '/ip/dhcp-server/disable';

    public function __construct(
        protected RouterosClient $client
    ) {
    }

    // =========================================================
    // Leases
    // =========================================================

    /**
     * Get all DHCP leases (active, waiting, expired).
     *
     * @return array[]
     */
    public function getLeases(): array
    {
        return $this->client->query(self::CMD_LEASE_PRINT);
    }

    /**
     * Get a DHCP lease by MAC address.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findLeaseByMac()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $mac MAC address e.g. 'AA:BB:CC:DD:EE:FF'
     * @return array|null      Lease data or null if not found
     */
    public function getLeaseByMac(string $mac): ?array
    {
        return $this->findLeaseByMac($mac);
    }

    /**
     * Get a DHCP lease by MAC address.
     *
     * @param  string     $mac MAC address e.g. 'AA:BB:CC:DD:EE:FF'
     * @return array|null      Lease data or null if not found
     */
    public function findLeaseByMac(string $mac): ?array
    {
        $leases = $this->getLeases();

        foreach ($leases as $lease) {
            if (strtoupper($lease['mac-address'] ?? '') === strtoupper($mac)) {
                return $lease;
            }
        }

        return null;
    }

    /**
     * Get a DHCP lease by IP address.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findLeaseByIp()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $ip IP address e.g. '192.168.1.10'
     * @return array|null     Lease data or null if not found
     */
    public function getLeaseByIp(string $ip): ?array
    {
        return $this->findLeaseByIp($ip);
    }

    /**
     * Get a DHCP lease by IP address.
     *
     * @param  string     $ip IP address e.g. '192.168.1.10'
     * @return array|null     Lease data or null if not found
     */
    public function findLeaseByIp(string $ip): ?array
    {
        $leases = $this->client->query(
            self::CMD_LEASE_PRINT,
            queries: ["address={$ip}"]
        );

        return $leases[0] ?? null;
    }

    /**
     * Get count of currently active (bound) leases.
     *
     * @return int
     */
    public function getActiveLeasesCount(): int
    {
        $leases = $this->getLeases();

        return count(
            array_filter($leases, fn ($l) => ($l['status'] ?? '') === 'bound')
        );
    }

    /**
     * Convert a dynamic lease to a static lease.
     *
     * Ensures the device always gets the same IP on the network.
     * Uses RouterOS `make-static` — dynamic leases cannot be edited with `set`.
     *
     * @param  string $mac MAC address of the lease to make static
     * @return void
     */
    public function makeLeaseStatic(string $mac): void
    {
        $this->validateMac($mac, 'mac-address');
        $lease = $this->findLeaseByMac($mac);

        if (! $lease) {
            throw ResourceNotFoundException::for('dhcp-lease', $mac);
        }

        $id = $this->extractId($lease, 'dhcp-lease');

        $this->client->query(
            self::CMD_LEASE_MAKE_STATIC,
            ['.id' => $id]
        );

        MikrotikLogger::info('dhcp', 'makeLeaseStatic', ['mac' => $mac, 'address' => $lease['address'] ?? null]);
    }

    /**
     * Reserve an IP for a device — create a static DHCP lease.
     *
     * Example:
     *  $manager->addStaticLease('192.168.88.50', 'AA:BB:CC:DD:EE:FF', 'dhcp-lan', 'NVR camera');
     *
     * @param  string      $ip      IP address to reserve
     * @param  string      $mac     Device MAC address
     * @param  string|null $server  DHCP server name (null = any server)
     * @param  string|null $comment Optional comment
     * @return void
     *
     * @throws \ZillEAli\MikrotikLaravel\Exceptions\ValidationException On an invalid IP or MAC
     */
    public function addStaticLease(
        string  $ip,
        string  $mac,
        ?string $server = null,
        ?string $comment = null
    ): void {
        $this->validateIp($ip, 'address');
        $this->validateMac($mac, 'mac-address');

        $data = [
            'address' => $ip,
            'mac-address' => $mac,
        ];

        if ($server !== null) {
            $data['server'] = $server;
        }

        if ($comment !== null) {
            $data['comment'] = $comment;
        }

        $this->client->query(self::CMD_LEASE_ADD, $data);

        MikrotikLogger::info('dhcp', 'addStaticLease', ['ip' => $ip, 'mac' => $mac, 'server' => $server]);
    }

    /**
     * Delete a DHCP lease by MAC address.
     *
     * @param  string $mac MAC address of the lease to delete
     * @return void
     */
    public function deleteLease(string $mac): void
    {
        $this->validateMac($mac, 'mac-address');
        $lease = $this->findLeaseByMac($mac);

        if (! $lease) {
            throw ResourceNotFoundException::for('dhcp-lease', $mac);
        }

        $id = $this->extractId($lease, 'dhcp-lease');

        $this->client->query(
            self::CMD_LEASE_REMOVE,
            ['.id' => $id]
        );

        MikrotikLogger::critical('dhcp', 'deleteLease', $mac);
    }

    // =========================================================
    // Servers
    // =========================================================

    /**
     * Get all DHCP servers configured on the router.
     *
     * @return array[]
     */
    public function getServers(): array
    {
        return $this->client->query(self::CMD_SERVER_PRINT);
    }

    /**
     * Enable a DHCP server by name.
     *
     * @param  string $name DHCP server name e.g. 'dhcp-lan'
     * @return void
     *
     * @throws ResourceNotFoundException When the server does not exist
     */
    public function enableServer(string $name): void
    {
        $this->validateNotEmpty($name, 'name');

        $this->client->query(self::CMD_SERVER_ENABLE, ['.id' => $this->findServerId($name)]);

        MikrotikLogger::warning('dhcp', 'enableServer', ['server' => $name]);
    }

    /**
     * Disable a DHCP server by name — clients stop getting leases from it.
     *
     * @param  string $name DHCP server name e.g. 'dhcp-lan'
     * @return void
     *
     * @throws ResourceNotFoundException When the server does not exist
     */
    public function disableServer(string $name): void
    {
        $this->validateNotEmpty($name, 'name');

        $this->client->query(self::CMD_SERVER_DISABLE, ['.id' => $this->findServerId($name)]);

        MikrotikLogger::warning('dhcp', 'disableServer', ['server' => $name]);
    }

    /**
     * @param  string $name DHCP server name
     * @return string       RouterOS .id
     *
     * @throws ResourceNotFoundException When the server does not exist
     */
    private function findServerId(string $name): string
    {
        $servers = $this->client->query(
            self::CMD_SERVER_PRINT,
            queries: ["name={$name}"]
        );

        if (empty($servers)) {
            throw ResourceNotFoundException::for('dhcp-server', $name);
        }

        return $this->extractId($servers[0], 'dhcp-server');
    }

    // =========================================================
    // Streaming
    // =========================================================

    /**
     * Stream DHCP leases one row at a time.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function streamLeases(): \Generator
    {
        return $this->client->queryStream(self::CMD_LEASE_PRINT);
    }
}
