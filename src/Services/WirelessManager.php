<?php

namespace ZillEAli\MikrotikLaravel\Services;

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ApiException;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Exceptions\ValidationException;
use ZillEAli\MikrotikLaravel\Support\HasIdValidation;
use ZillEAli\MikrotikLaravel\Support\HasValidation;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/**
 * WirelessManager
 *
 * Manages MikroTik wireless interfaces, registration table
 * (connected clients), and access lists.
 *
 * Works with both wireless stacks:
 *  - "wireless"  — legacy package (/interface/wireless), RouterOS 6 and
 *                  RouterOS 7 on older hardware
 *  - "wifi"      — RouterOS 7.13+ WiFi package (/interface/wifi)
 *  - "wifiwave2" — the same package on RouterOS 7.12 and earlier
 *                  (/interface/wifiwave2)
 *
 * The default driver "auto" detects which one the router has on first use,
 * so a fleet mixing old and new routers needs no per-router configuration.
 * Force a driver with MIKROTIK_WIRELESS_DRIVER or the constructor.
 *
 * Critical for ISPs running wireless distribution networks.
 *
 * Usage:
 *  $manager = new WirelessManager($client);           // auto-detect
 *  $manager = new WirelessManager($client, 'wifi');   // force RouterOS 7 WiFi
 *  $manager->getRegistrationTable();
 *  $manager->getConnectedClientsCount();
 *  $manager->addToAccessList('AA:BB:CC:DD:EE:FF', ['interface' => 'wlan1']);
 *
 * @package ZillEAli\MikrotikLaravel\Services
 * @author  Zill E Ali <zilleali1245@gmail.com>
 * @link    https://zilleali.com
 */
class WirelessManager
{
    use HasIdValidation;
    use HasValidation;

    public const DRIVER_AUTO = 'auto';
    public const DRIVER_WIRELESS = 'wireless';
    public const DRIVER_WIFI = 'wifi';
    public const DRIVER_WIFIWAVE2 = 'wifiwave2';

    /**
     * Menu path per driver.
     *
     * @var array<string, string>
     */
    private const MENUS = [
        self::DRIVER_WIRELESS => '/interface/wireless',
        self::DRIVER_WIFI => '/interface/wifi',
        self::DRIVER_WIFIWAVE2 => '/interface/wifiwave2',
    ];

    /**
     * Order in which "auto" probes the router. The legacy menu goes first:
     * the packages are mutually exclusive, so a WiFi-package router traps on
     * /interface/wireless and moves on — while test doubles (which answer
     * every command) and legacy routers keep the pre-1.9 behaviour.
     */
    private const DETECT_ORDER = [self::DRIVER_WIRELESS, self::DRIVER_WIFI, self::DRIVER_WIFIWAVE2];

    /** Resolved driver — null until detected. */
    private ?string $resolved = null;

    /**
     * @param  RouterosClient $client Authenticated RouterOS client
     * @param  string         $driver auto | wireless | wifi | wifiwave2
     *
     * @throws ValidationException When the driver name is unknown
     */
    public function __construct(
        protected RouterosClient $client,
        string $driver = self::DRIVER_AUTO,
    ) {
        if ($driver !== self::DRIVER_AUTO && ! isset(self::MENUS[$driver])) {
            throw new ValidationException(
                "Unknown wireless driver '{$driver}'. Use auto, wireless, wifi or wifiwave2."
            );
        }

        $this->resolved = $driver === self::DRIVER_AUTO ? null : $driver;
    }

    // =========================================================
    // Driver
    // =========================================================

    /**
     * The wireless stack this manager talks to: wireless | wifi | wifiwave2.
     *
     * With the "auto" driver the router is probed once, on first call:
     * /interface/wireless, then /interface/wifi, then /interface/wifiwave2.
     * The first menu that answers wins; if none does (e.g. a CCR with no
     * radio) the legacy driver is kept, matching pre-1.9 behaviour.
     *
     * @return string
     */
    public function getDriver(): string
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        foreach (self::DETECT_ORDER as $driver) {
            try {
                $this->client->query(self::MENUS[$driver] . '/print');

                return $this->resolved = $driver;
            } catch (ApiException) {
                // Menu not present on this router — try the next stack.
            }
        }

        return $this->resolved = self::DRIVER_WIRELESS;
    }

    /**
     * True when the router uses the RouterOS 7 WiFi package (wifi / wifiwave2).
     *
     * @return bool
     */
    public function isWifiPackage(): bool
    {
        return $this->getDriver() !== self::DRIVER_WIRELESS;
    }

    // =========================================================
    // Wireless Interfaces
    // =========================================================

    /**
     * Get all wireless interfaces.
     *
     * Field names follow the router's stack — e.g. legacy `ssid` / `band`,
     * WiFi package `configuration.ssid` / `channel.band`.
     *
     * @return array[] Interfaces with ssid, band, frequency, disabled, etc.
     */
    public function getInterfaces(): array
    {
        return $this->client->query($this->cmd('/print'));
    }

    // =========================================================
    // Registration Table (Connected Clients)
    // =========================================================

    /**
     * Get the full wireless registration table.
     *
     * Each entry is a currently connected wireless client with
     * signal strength, TX/RX rate, uptime, MAC address, etc.
     *
     * On the WiFi package the RouterOS `signal` field is also exposed as
     * `signal-strength`, so code written for the legacy package keeps working.
     *
     * @return array[]
     */
    public function getRegistrationTable(): array
    {
        $rows = $this->client->query($this->cmd('/registration-table/print'));

        if (! $this->isWifiPackage()) {
            return $rows;
        }

        return array_map(function (array $row): array {
            if (! isset($row['signal-strength']) && isset($row['signal'])) {
                $row['signal-strength'] = $row['signal'];
            }

            return $row;
        }, $rows);
    }

    /**
     * Get connected clients for a specific wireless interface.
     *
     * @param  string  $interface Interface name e.g. 'wlan1', 'wifi1'
     * @return array[]
     */
    public function getRegistrationByInterface(string $interface): array
    {
        $all = $this->getRegistrationTable();

        return array_values(
            array_filter($all, fn ($c) => ($c['interface'] ?? '') === $interface)
        );
    }

    /**
     * Get total count of connected wireless clients across all interfaces.
     *
     * @return int
     */
    public function getConnectedClientsCount(): int
    {
        return count($this->getRegistrationTable());
    }

    // =========================================================
    // Access List
    // =========================================================

    /**
     * Get all wireless access list entries.
     *
     * The access list controls which MAC addresses can connect
     * to the wireless interface.
     *
     * @return array[]
     */
    public function getAccessList(): array
    {
        return $this->client->query($this->cmd('/access-list/print'));
    }

    /**
     * Add a MAC address to the wireless access list.
     *
     * Extra fields differ per stack: legacy uses `authentication` /
     * `forwarding`, the WiFi package uses `action` (accept | reject).
     *
     * @param  string $mac  Device MAC address e.g. 'AA:BB:CC:DD:EE:FF'
     * @param  array  $data Optional: interface, authentication / action, comment, etc.
     * @return void
     *
     * Example:
     *  $manager->addToAccessList('AA:BB:CC:DD:EE:FF', [
     *      'interface'      => 'wlan1',
     *      'authentication' => 'true',      // WiFi package: 'action' => 'accept'
     *      'comment'        => 'office laptop',
     *  ]);
     */
    public function addToAccessList(string $mac, array $data = []): void
    {
        $this->validateMac($mac, 'mac-address');
        $this->client->query(
            $this->cmd('/access-list/add'),
            array_merge(['mac-address' => $mac], $data)
        );

        MikrotikLogger::warning('wireless', 'addToAccessList', ['mac' => $mac, 'driver' => $this->getDriver()]);
    }

    /**
     * Remove a MAC address from the wireless access list.
     *
     * @param  string $mac Device MAC address to remove
     * @return void
     */
    public function removeFromAccessList(string $mac): void
    {
        $this->validateMac($mac, 'mac-address');
        $entries = $this->client->query(
            $this->cmd('/access-list/print'),
            queries: ["mac-address={$mac}"]
        );

        if (empty($entries)) {
            throw ResourceNotFoundException::for('wireless-access-list-entry', $mac);
        }

        $id = $this->extractId($entries[0], 'wireless-access-list-entry');

        $this->client->query(
            $this->cmd('/access-list/remove'),
            ['.id' => $id]
        );

        MikrotikLogger::critical('wireless', 'removeFromAccessList', $mac);
    }

    /**
     * Build a command path under the active driver's menu.
     *
     * @param  string $suffix e.g. '/registration-table/print'
     * @return string
     */
    private function cmd(string $suffix): string
    {
        return self::MENUS[$this->getDriver()] . $suffix;
    }
}
