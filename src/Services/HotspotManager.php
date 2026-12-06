<?php

namespace ZillEAli\MikrotikLaravel\Services;

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Exceptions\ValidationException;
use ZillEAli\MikrotikLaravel\Support\HasIdValidation;
use ZillEAli\MikrotikLaravel\Support\HasValidation;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/**
 * HotspotManager
 *
 * Manages MikroTik Hotspot users, profiles,
 * active hosts, and voucher generation.
 *
 * Usage:
 *  $manager = new HotspotManager($client);
 *  $manager->getActiveHosts();
 *  $manager->generateVouchers(10, prefix: 'VIP');
 *  $manager->kickHost('user1');
 *
 * @package ZillEAli\MikrotikLaravel\Services
 * @author  Zill E Ali <zilleali1245@gmail.com>
 * @link    https://zilleali.com
 */
class HotspotManager
{
    use HasIdValidation;
    use HasValidation;

    /**
     * RouterOS API commands
     */
    private const CMD_USER_PRINT = '/ip/hotspot/user/print';
    private const CMD_USER_ADD = '/ip/hotspot/user/add';
    private const CMD_USER_SET = '/ip/hotspot/user/set';
    private const CMD_USER_REMOVE = '/ip/hotspot/user/remove';
    private const CMD_USER_ENABLE = '/ip/hotspot/user/enable';
    private const CMD_USER_DISABLE = '/ip/hotspot/user/disable';
    private const CMD_ACTIVE_PRINT = '/ip/hotspot/active/print';
    private const CMD_ACTIVE_REMOVE = '/ip/hotspot/active/remove';
    private const CMD_PROFILE_PRINT = '/ip/hotspot/user/profile/print';
    private const CMD_PROFILE_ADD = '/ip/hotspot/user/profile/add';
    private const CMD_PROFILE_SET = '/ip/hotspot/user/profile/set';
    private const CMD_PROFILE_REMOVE = '/ip/hotspot/user/profile/remove';

    /**
     * @param RouterosClient $client Authenticated RouterOS client
     */
    public function __construct(
        protected RouterosClient $client
    ) {
    }

    // =========================================================
    // Users
    // =========================================================

    /**
     * Get all hotspot users.
     *
     * @return array[] List of hotspot users
     */
    public function getUsers(): array
    {
        return $this->client->query(self::CMD_USER_PRINT);
    }

    /**
     * Get a single hotspot user by name.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findUser()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $name Hotspot username
     * @return array|null       User data or null if not found
     */
    public function getUser(string $name): ?array
    {
        return $this->findUser($name);
    }

    /**
     * Get a single hotspot user by name.
     *
     * @param  string     $name Hotspot username
     * @return array|null       User data or null if not found
     */
    public function findUser(string $name): ?array
    {
        $users = $this->client->query(
            self::CMD_USER_PRINT,
            queries: ["name={$name}"]
        );

        return $users[0] ?? null;
    }

    /**
     * Create a new hotspot user.
     *
     * @param  array $data Required: name, password. Optional: profile, comment, limit-uptime, etc.
     * @return void
     *
     * Example:
     *  $manager->createUser([
     *      'name'     => 'guest001',
     *      'password' => 'pass123',
     *      'profile'  => 'default',
     *      'comment'  => '1 hour voucher',
     *  ]);
     */
    public function createUser(array $data): void
    {
        $this->validateRequiredKeys($data, ['name', 'password'], 'hotspot-user');
        $this->client->query(self::CMD_USER_ADD, $data);

        MikrotikLogger::info('hotspot', 'createUser', ['name' => $data['name'] ?? null, 'profile' => $data['profile'] ?? null]);
    }

    /**
     * Update an existing hotspot user.
     *
     * @param  string $name Hotspot username to update
     * @param  array  $data Fields to update
     * @return void
     */
    public function updateUser(string $name, array $data): void
    {
        $this->validateNotEmpty($name, 'name');
        $user = $this->findUser($name);

        if (! $user) {
            throw ResourceNotFoundException::for('hotspot-user', $name);
        }

        $id = $this->extractId($user, 'hotspot-user');

        $this->client->query(
            self::CMD_USER_SET,
            array_merge(['.id' => $id], $data)
        );

        MikrotikLogger::info('hotspot', 'updateUser', ['name' => $name, 'fields' => array_keys($data)]);
    }

    /**
     * Delete a hotspot user permanently.
     *
     * @param  string $name Hotspot username to delete
     * @return void
     */
    public function deleteUser(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $user = $this->findUser($name);

        if (! $user) {
            throw ResourceNotFoundException::for('hotspot-user', $name);
        }

        $id = $this->extractId($user, 'hotspot-user');

        $this->client->query(
            self::CMD_USER_REMOVE,
            ['.id' => $id]
        );

        MikrotikLogger::critical('hotspot', 'deleteUser', $name);
    }

    /**
     * Enable a hotspot user.
     *
     * @param  string $name Hotspot username
     * @return void
     */
    public function enableUser(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $user = $this->findUser($name);

        if (! $user) {
            throw ResourceNotFoundException::for('hotspot-user', $name);
        }

        $id = $this->extractId($user, 'hotspot-user');

        $this->client->query(
            self::CMD_USER_ENABLE,
            ['.id' => $id]
        );

        MikrotikLogger::warning('hotspot', 'enableUser', ['user' => $name]);
    }

    /**
     * Disable a hotspot user (blocks login without deleting).
     *
     * @param  string $name Hotspot username
     * @return void
     */
    public function disableUser(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $user = $this->findUser($name);

        if (! $user) {
            throw ResourceNotFoundException::for('hotspot-user', $name);
        }

        $id = $this->extractId($user, 'hotspot-user');

        $this->client->query(
            self::CMD_USER_DISABLE,
            ['.id' => $id]
        );

        MikrotikLogger::warning('hotspot', 'disableUser', ['user' => $name]);
    }

    // =========================================================
    // Active Hosts
    // =========================================================

    /**
     * Get all currently active hotspot sessions.
     *
     * @return array[] Active hosts with user, address, uptime, etc.
     */
    public function getActiveHosts(): array
    {
        return $this->client->query(self::CMD_ACTIVE_PRINT);
    }

    /**
     * Disconnect (kick) an active hotspot session by username.
     *
     * @param  string $name Hotspot username to disconnect
     * @return void
     */
    public function kickHost(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $sessions = $this->client->query(
            self::CMD_ACTIVE_PRINT,
            queries: ["user={$name}"]
        );

        if (empty($sessions)) {
            throw ResourceNotFoundException::for('hotspot-session', $name);
        }

        $id = $this->extractId($sessions[0], 'hotspot-session');

        $this->client->query(
            self::CMD_ACTIVE_REMOVE,
            ['.id' => $id]
        );

        MikrotikLogger::critical('hotspot', 'kickHost', $name);
    }

    /**
     * Disconnect EVERY active session of a hotspot user.
     *
     * Unlike kickHost(), which drops only the first session and throws when
     * the user is offline, this removes all sessions (users with
     * shared-users > 1 can be online on several devices) and returns how
     * many were dropped — 0 when the user is offline. Use it when
     * suspending or expiring a voucher.
     *
     * @param  string $name Hotspot username
     * @return int          Number of sessions disconnected
     */
    public function kickUser(string $name): int
    {
        $this->validateNotEmpty($name, 'name');
        $sessions = $this->client->query(
            self::CMD_ACTIVE_PRINT,
            queries: ["user={$name}"]
        );

        foreach ($sessions as $session) {
            $this->client->query(
                self::CMD_ACTIVE_REMOVE,
                ['.id' => $this->extractId($session, 'hotspot-session')]
            );
        }

        $count = count($sessions);

        if ($count > 0) {
            MikrotikLogger::critical('hotspot', 'kickUser', "{$name} ({$count} sessions)");
        }

        return $count;
    }

    // =========================================================
    // Profiles
    // =========================================================

    /**
     * Get all hotspot user profiles.
     *
     * @return array[] Profiles with rate-limit, session-timeout, etc.
     */
    public function getProfiles(): array
    {
        return $this->client->query(self::CMD_PROFILE_PRINT);
    }

    /**
     * Create a new hotspot user profile.
     *
     * @param  array $data Required: name. Optional: rate-limit, session-timeout, etc.
     * @return void
     */
    public function createProfile(array $data): void
    {
        $this->client->query(self::CMD_PROFILE_ADD, $data);

        MikrotikLogger::info('hotspot', 'createProfile', ['name' => $data['name'] ?? null]);
    }

    /**
     * Update a hotspot user profile — e.g. change a plan's rate-limit.
     *
     * Existing sessions keep their old limits until they reconnect;
     * use kickUser() to apply the change immediately.
     *
     * Example:
     *  $manager->updateProfile('2h', ['rate-limit' => '5M/5M', 'session-timeout' => '2h']);
     *
     * @param  string               $name Profile name
     * @param  array<string, mixed> $data Fields to update (rate-limit, session-timeout, shared-users…)
     * @return void
     *
     * @throws ResourceNotFoundException When the profile does not exist
     */
    public function updateProfile(string $name, array $data): void
    {
        $this->validateNotEmpty($name, 'name');
        $profile = $this->findProfile($name);

        $this->client->query(
            self::CMD_PROFILE_SET,
            array_merge(['.id' => $this->extractId($profile, 'hotspot-profile')], $data)
        );

        MikrotikLogger::info('hotspot', 'updateProfile', ['name' => $name, 'fields' => array_keys($data)]);
    }

    /**
     * Delete a hotspot user profile.
     *
     * The built-in "default" profile cannot be removed. Move users off the
     * profile first — RouterOS rejects removing a profile that is in use.
     *
     * @param  string $name Profile name
     * @return void
     *
     * @throws ValidationException       When asked to delete "default"
     * @throws ResourceNotFoundException When the profile does not exist
     */
    public function deleteProfile(string $name): void
    {
        $this->validateNotEmpty($name, 'name');

        if ($name === 'default') {
            throw new ValidationException(
                "The built-in 'default' hotspot profile cannot be deleted."
            );
        }

        $profile = $this->findProfile($name);

        $this->client->query(
            self::CMD_PROFILE_REMOVE,
            ['.id' => $this->extractId($profile, 'hotspot-profile')]
        );

        MikrotikLogger::critical('hotspot', 'deleteProfile', $name);
    }

    /**
     * @param  string $name Profile name
     * @return array<string, string>
     *
     * @throws ResourceNotFoundException When the profile does not exist
     */
    private function findProfile(string $name): array
    {
        $profiles = $this->client->query(
            self::CMD_PROFILE_PRINT,
            queries: ["name={$name}"]
        );

        if (empty($profiles)) {
            throw ResourceNotFoundException::for('hotspot-profile', $name);
        }

        return $profiles[0];
    }

    // =========================================================
    // Voucher Generation
    // =========================================================

    /**
     * Generate hotspot vouchers and create them on the router.
     *
     * Each voucher gets a unique random name with optional prefix.
     * Vouchers are created on the router immediately.
     *
     * @param  int    $count    Number of vouchers to generate
     * @param  string $profile  Hotspot profile to assign
     * @param  string $prefix   Name prefix for vouchers e.g. "VIP", "GUEST"
     * @param  int    $length   Random suffix length (characters)
     * @return array[]          Generated vouchers with name and password
     */
    public function generateVouchers(
        int    $count,
        string $profile = 'default',
        string $prefix = 'VC',
        int    $length = 6
    ): array {
        $vouchers = [];

        for ($i = 0; $i < $count; $i++) {
            $suffix = strtoupper(substr(bin2hex(random_bytes($length)), 0, $length));
            $name = $prefix . $suffix;
            $password = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

            $this->createUser([
                'name' => $name,
                'password' => $password,
                'profile' => $profile,
                'comment' => 'voucher',
            ]);

            $vouchers[] = [
                'name' => $name,
                'password' => $password,
                'profile' => $profile,
            ];
        }

        MikrotikLogger::info('hotspot', 'generateVouchers', ['count' => $count, 'profile' => $profile]);

        return $vouchers;
    }

    // =========================================================
    // Streaming
    // =========================================================

    /**
     * Stream hotspot users one row at a time.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function streamUsers(): \Generator
    {
        return $this->client->queryStream(self::CMD_USER_PRINT);
    }

    /**
     * Stream active hotspot sessions one row at a time.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function streamSessions(): \Generator
    {
        return $this->client->queryStream(self::CMD_ACTIVE_PRINT);
    }
}
