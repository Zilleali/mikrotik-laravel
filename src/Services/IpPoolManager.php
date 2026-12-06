<?php

namespace ZillEAli\MikrotikLaravel\Services;

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Support\HasIdValidation;
use ZillEAli\MikrotikLaravel\Support\HasValidation;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/**
 * IpPoolManager
 *
 * Manages MikroTik IP pools — address ranges assigned
 * to PPPoE, DHCP, and Hotspot services.
 *
 * Usage:
 *  $manager = new IpPoolManager($client);
 *  $manager->getPools();
 *  $manager->getUsedAddresses('pppoe-pool');
 *  $manager->getUsedCount('pppoe-pool');
 *
 * @package ZillEAli\MikrotikLaravel\Services
 * @author  Zill E Ali <zilleali1245@gmail.com>
 * @link    https://zilleali.com
 */
class IpPoolManager
{
    use HasIdValidation;
    use HasValidation;

    private const CMD_POOL_PRINT = '/ip/pool/print';
    private const CMD_POOL_ADD = '/ip/pool/add';
    private const CMD_POOL_REMOVE = '/ip/pool/remove';
    private const CMD_USED_PRINT = '/ip/pool/used/print';

    public function __construct(
        protected RouterosClient $client
    ) {
    }

    // =========================================================
    // Pools
    // =========================================================

    /**
     * Get all IP pools configured on the router.
     *
     * @return array[] Pools with name, ranges, next-pool
     */
    public function getPools(): array
    {
        return $this->client->query(self::CMD_POOL_PRINT);
    }

    /**
     * Get a single IP pool by name.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findPool()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $name Pool name e.g. 'pppoe-pool'
     * @return array|null       Pool data or null if not found
     */
    public function getPool(string $name): ?array
    {
        return $this->findPool($name);
    }

    /**
     * Get a single IP pool by name.
     *
     * @param  string     $name Pool name e.g. 'pppoe-pool'
     * @return array|null       Pool data or null if not found
     */
    public function findPool(string $name): ?array
    {
        $pools = $this->client->query(
            self::CMD_POOL_PRINT,
            queries: ["name={$name}"]
        );

        return $pools[0] ?? null;
    }

    /**
     * Create a new IP pool.
     *
     * @param  array $data Required: name, ranges. Optional: next-pool, comment
     * @return void
     *
     * Example:
     *  $manager->createPool([
     *      'name'      => 'pppoe-pool',
     *      'ranges'    => '10.0.0.1-10.0.0.254',
     *      'comment'   => 'PPPoE user pool',
     *  ]);
     */
    public function createPool(array $data): void
    {
        $this->validateRequiredKeys($data, ['name', 'ranges'], 'ip-pool');
        $this->client->query(self::CMD_POOL_ADD, $data);

        MikrotikLogger::info('ip-pool', 'createPool', ['name' => $data['name'] ?? null, 'ranges' => $data['ranges'] ?? null]);
    }

    /**
     * Delete an IP pool by name.
     *
     * @param  string $name Pool name to delete
     * @return void
     */
    public function deletePool(string $name): void
    {
        $pool = $this->findPool($name);

        if (! $pool) {
            throw ResourceNotFoundException::for('ip-pool', $name);
        }

        $id = $this->extractId($pool, 'ip-pool');

        $this->client->query(
            self::CMD_POOL_REMOVE,
            ['.id' => $id]
        );

        MikrotikLogger::critical('ip-pool', 'deletePool', $name);
    }

    // =========================================================
    // Used Addresses
    // =========================================================

    /**
     * Get all currently used IP addresses from a pool.
     *
     * Each entry shows which user/service is using the address.
     *
     * @param  string  $poolName Pool name to query
     * @return array[]           Used addresses with pool, address, info
     */
    public function getUsedAddresses(string $poolName): array
    {
        return $this->client->query(
            self::CMD_USED_PRINT,
            queries: ["pool={$poolName}"]
        );
    }

    /**
     * Get count of used IP addresses in a pool.
     *
     * @param  string $poolName Pool name
     * @return int              Number of used addresses
     */
    public function getUsedCount(string $poolName): int
    {
        return count($this->getUsedAddresses($poolName));
    }

    // =========================================================
    // Utilization
    // =========================================================

    /**
     * Pool utilization — how full a pool is. Use it to alert before
     * PPPoE / DHCP clients start failing to get an address.
     *
     * Size is computed from the pool's `ranges` (comma-separated single
     * IPs, `a-b` ranges and CIDR prefixes). Addresses in a `next-pool`
     * are not counted. IPv6 ranges are ignored.
     *
     * Example:
     *  $manager->getUtilization('pppoe-pool');
     *  // ['pool' => 'pppoe-pool', 'total' => 253, 'used' => 212,
     *  //  'free' => 41, 'percent' => 83.8]
     *
     * @param  string $poolName Pool name
     * @return array{pool: string, total: int, used: int, free: int, percent: float}
     *
     * @throws ResourceNotFoundException When the pool does not exist
     */
    public function getUtilization(string $poolName): array
    {
        $this->validateNotEmpty($poolName, 'pool');
        $pool = $this->findPool($poolName);

        if (! $pool) {
            throw ResourceNotFoundException::for('ip-pool', $poolName);
        }

        return $this->buildUtilization($pool, $this->getUsedCount($poolName));
    }

    /**
     * Utilization of every pool, using two API calls in total.
     *
     * @return list<array{pool: string, total: int, used: int, free: int, percent: float}>
     *         Sorted fullest first
     */
    public function getAllUtilization(): array
    {
        $usedPerPool = [];

        foreach ($this->client->query(self::CMD_USED_PRINT) as $row) {
            $name = $row['pool'] ?? '';
            $usedPerPool[$name] = ($usedPerPool[$name] ?? 0) + 1;
        }

        $result = array_map(
            fn (array $pool) => $this->buildUtilization($pool, $usedPerPool[$pool['name'] ?? ''] ?? 0),
            $this->getPools()
        );

        usort($result, fn ($a, $b) => $b['percent'] <=> $a['percent']);

        return $result;
    }

    /**
     * Count the IPv4 addresses described by a RouterOS `ranges` value.
     *
     * Accepts e.g. "10.0.0.2-10.0.0.254,10.0.1.0/24,10.0.2.1".
     * Malformed or IPv6 parts are skipped.
     *
     * @param  string $ranges RouterOS pool ranges
     * @return int            Number of addresses
     */
    public function countRangeAddresses(string $ranges): int
    {
        $total = 0;

        foreach (array_filter(array_map('trim', explode(',', $ranges))) as $part) {
            if (str_contains($part, '/')) {
                [$ip, $prefix] = explode('/', $part, 2);

                if (ip2long($ip) !== false && ctype_digit($prefix) && (int) $prefix <= 32) {
                    $total += 2 ** (32 - (int) $prefix);
                }

                continue;
            }

            [$start, $end] = array_pad(explode('-', $part, 2), 2, $part);
            $from = ip2long(trim($start));
            $to = ip2long(trim($end));

            if ($from !== false && $to !== false && $to >= $from) {
                $total += $to - $from + 1;
            }
        }

        return $total;
    }

    /**
     * @param  array<string, string> $pool Row from /ip/pool/print
     * @param  int                   $used Addresses in use
     * @return array{pool: string, total: int, used: int, free: int, percent: float}
     */
    private function buildUtilization(array $pool, int $used): array
    {
        $total = $this->countRangeAddresses($pool['ranges'] ?? '');

        return [
            'pool' => $pool['name'] ?? '',
            'total' => $total,
            'used' => $used,
            'free' => max(0, $total - $used),
            'percent' => $total > 0 ? round($used / $total * 100, 1) : 0.0,
        ];
    }
}
