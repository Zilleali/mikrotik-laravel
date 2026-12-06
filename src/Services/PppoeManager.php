<?php

namespace ZillEAli\MikrotikLaravel\Services;

use ZillEAli\MikrotikLaravel\Connections\RouterosClient;
use ZillEAli\MikrotikLaravel\Exceptions\ResourceNotFoundException;
use ZillEAli\MikrotikLaravel\Support\HasIdValidation;
use ZillEAli\MikrotikLaravel\Support\HasValidation;
use ZillEAli\MikrotikLaravel\Support\MikrotikLogger;

/**
 * PppoeManager
 *
 * Manages MikroTik PPPoE secrets (users), profiles,
 * and active sessions via the RouterOS API.
 *
 * Usage:
 *  $manager = new PppoeManager($client);
 *  $manager->getActiveSessions();
 *  $manager->kickSession('ali-home');
 *  $manager->bulkEnable(['user1', 'user2']);
 *
 * @package ZillEAli\MikrotikLaravel\Services
 * @author  Zill E Ali <zilleali1245@gmail.com>
 * @link    https://zilleali.com
 */
class PppoeManager
{
    use HasIdValidation;
    use HasValidation;

    /**
     * RouterOS API commands
     */
    private const CMD_SECRET_PRINT = '/ppp/secret/print';
    private const CMD_SECRET_ADD = '/ppp/secret/add';
    private const CMD_SECRET_SET = '/ppp/secret/set';
    private const CMD_SECRET_REMOVE = '/ppp/secret/remove';
    private const CMD_SECRET_ENABLE = '/ppp/secret/enable';
    private const CMD_SECRET_DISABLE = '/ppp/secret/disable';
    private const CMD_ACTIVE_PRINT = '/ppp/active/print';
    private const CMD_ACTIVE_REMOVE = '/ppp/active/remove';
    private const CMD_PROFILE_PRINT = '/ppp/profile/print';
    private const CMD_PROFILE_ADD = '/ppp/profile/add';

    /**
     * @param RouterosClient $client     Authenticated RouterOS client
     * @param string         $routerName Router the client is connected to —
     *                                   carried by SessionDisconnected events
     */
    public function __construct(
        protected RouterosClient $client,
        protected string $routerName = 'default',
    ) {
    }

    // =========================================================
    // Secrets (PPPoE Users)
    // =========================================================

    /**
     * Get all PPPoE secrets (users) from the router.
     *
     * @return array[] List of secrets with all RouterOS properties
     */
    public function getSecrets(): array
    {
        return $this->client->query(self::CMD_SECRET_PRINT);
    }

    /**
     * Get a single PPPoE secret by username.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findSecret()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $name PPPoE username
     * @return array|null       Secret data or null if not found
     */
    public function getSecret(string $name): ?array
    {
        return $this->findSecret($name);
    }

    /**
     * Get a single PPPoE secret by username.
     *
     * @param  string     $name PPPoE username
     * @return array|null       Secret data or null if not found
     */
    public function findSecret(string $name): ?array
    {
        $secrets = $this->client->query(
            self::CMD_SECRET_PRINT,
            queries: ["name={$name}"]
        );

        return $secrets[0] ?? null;
    }

    /**
     * Create a new PPPoE secret.
     *
     * @param  array $data Required: name, password. Optional: service, profile, comment, etc.
     * @return void
     *
     * Example:
     *  $manager->createSecret([
     *      'name'     => 'ali-home',
     *      'password' => 'pass123',
     *      'service'  => 'pppoe',
     *      'profile'  => '10mbps',
     *      'comment'  => 'Ali House Connection',
     *  ]);
     */
    public function createSecret(array $data): void
    {
        $this->validateRequiredKeys($data, ['name', 'password'], 'pppoe-secret');
        $this->client->query(self::CMD_SECRET_ADD, $data);

        MikrotikLogger::info('pppoe', 'createSecret', ['name' => $data['name'] ?? null, 'profile' => $data['profile'] ?? null]);
    }

    /**
     * Update an existing PPPoE secret by username.
     *
     * @param  string $name PPPoE username to update
     * @param  array  $data Fields to update (password, profile, comment, etc.)
     * @return void
     */
    public function updateSecret(string $name, array $data): void
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $id = $this->extractId($secret, 'pppoe-secret');

        $this->client->query(
            self::CMD_SECRET_SET,
            array_merge(['.id' => $id], $data)
        );

        MikrotikLogger::info('pppoe', 'updateSecret', ['name' => $name, 'fields' => array_keys($data)]);
    }

    /**
     * Delete a PPPoE secret permanently.
     *
     * @param  string $name PPPoE username to delete
     * @return void
     */
    public function deleteSecret(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $id = $this->extractId($secret, 'pppoe-secret');

        $this->client->query(
            self::CMD_SECRET_REMOVE,
            ['.id' => $id]
        );

        MikrotikLogger::critical('pppoe', 'deleteSecret', $name);
    }

    /**
     * Enable a disabled PPPoE secret.
     *
     * @param  string $name PPPoE username
     * @return void
     */
    public function enableSecret(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $id = $this->extractId($secret, 'pppoe-secret');

        $this->client->query(
            self::CMD_SECRET_ENABLE,
            ['.id' => $id]
        );

        MikrotikLogger::warning('pppoe', 'enableSecret', ['user' => $name]);
    }

    /**
     * Disable a PPPoE secret (blocks login without deleting).
     *
     * @param  string $name PPPoE username
     * @return void
     */
    public function disableSecret(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $id = $this->extractId($secret, 'pppoe-secret');

        $this->client->query(
            self::CMD_SECRET_DISABLE,
            ['.id' => $id]
        );

        MikrotikLogger::warning('pppoe', 'disableSecret', ['user' => $name]);
    }

    // =========================================================
    // Bulk Operations
    // =========================================================

    /**
     * Enable multiple PPPoE secrets at once.
     *
     * @param  string[] $names List of PPPoE usernames
     * @return void
     */
    public function bulkEnable(array $names): void
    {
        MikrotikLogger::critical('pppoe', 'bulkEnable', implode(', ', $names));

        foreach ($names as $name) {
            $this->enableSecret($name);
        }
    }

    /**
     * Disable multiple PPPoE secrets at once.
     *
     * @param  string[] $names List of PPPoE usernames
     * @return void
     */
    public function bulkDisable(array $names): void
    {
        MikrotikLogger::critical('pppoe', 'bulkDisable', implode(', ', $names));

        foreach ($names as $name) {
            $this->disableSecret($name);
        }
    }

    /**
     * Kick (disconnect) multiple active sessions at once.
     *
     * @param  string[] $names List of PPPoE usernames to disconnect
     * @return void
     */
    public function bulkKick(array $names): void
    {
        MikrotikLogger::critical('pppoe', 'bulkKick', implode(', ', $names));

        foreach ($names as $name) {
            $this->kickSession($name);
        }
    }

    // =========================================================
    // Active Sessions
    // =========================================================

    /**
     * Get all currently active PPPoE sessions.
     *
     * @return array[] List of active sessions with name, address, uptime, etc.
     */
    public function getActiveSessions(): array
    {
        return $this->client->query(self::CMD_ACTIVE_PRINT);
    }

    /**
     * Find an active session by IP address.
     *
     * Useful for reverse lookup — find which user is on a given IP.
     *
     * Returning null is deprecated — from v2.0 this method throws
     * ResourceNotFoundException when nothing is found. Use findSecretByIp()
     * for a lookup that may legitimately return null.
     *
     * @param  string     $ip IP address to search for
     * @return array|null     Active session data or null if not found
     */
    public function getSecretByIp(string $ip): ?array
    {
        return $this->findSecretByIp($ip);
    }

    /**
     * Find an active session by IP address.
     *
     * Useful for reverse lookup — find which user is on a given IP.
     *
     * @param  string     $ip IP address to search for
     * @return array|null     Active session data or null if not found
     */
    public function findSecretByIp(string $ip): ?array
    {
        $sessions = $this->getActiveSessions();

        foreach ($sessions as $session) {
            if (($session['address'] ?? '') === $ip) {
                return $session;
            }
        }

        return null;
    }

    /**
     * Disconnect (kick) an active PPPoE session by username.
     *
     * @param  string $name PPPoE username to disconnect
     * @return void
     */
    public function kickSession(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $sessions = $this->client->query(
            self::CMD_ACTIVE_PRINT,
            queries: ["name={$name}"]
        );

        if (empty($sessions)) {
            throw ResourceNotFoundException::for('pppoe-session', $name);
        }

        $this->disconnect($sessions[0], $name, 'manual');

        MikrotikLogger::critical('pppoe', 'kickSession', $name);
    }

    // =========================================================
    // Subscriber Lifecycle (billing)
    // =========================================================

    /**
     * Move a subscriber to another profile (plan upgrade / downgrade).
     *
     * RouterOS applies a profile's rate-limit only when a session starts,
     * so by default an online subscriber is disconnected and reconnects on
     * the new plan. An offline subscriber is simply updated.
     *
     * Example:
     *  $manager->changeProfile('ali-home', '20mbps');          // upgrade now
     *  $manager->changeProfile('ali-home', '20mbps', false);   // apply on next login
     *
     * @param  string $name    PPPoE username
     * @param  string $profile Target PPP profile name
     * @param  bool   $kick    Disconnect an active session so the plan applies immediately
     * @return bool            True if an active session was disconnected
     *
     * @throws \ZillEAli\MikrotikLaravel\Exceptions\ValidationException  When name/profile is empty
     * @throws ResourceNotFoundException                                  When the secret or profile does not exist
     */
    public function changeProfile(string $name, string $profile, bool $kick = true): bool
    {
        $this->validateNotEmpty($name, 'name');
        $this->validateNotEmpty($profile, 'profile');
        $this->assertProfileExists($profile);

        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $this->client->query(self::CMD_SECRET_SET, [
            '.id' => $this->extractId($secret, 'pppoe-secret'),
            'profile' => $profile,
        ]);

        $kicked = $kick && $this->disconnectIfOnline($name, 'profile-changed');

        MikrotikLogger::warning('pppoe', 'changeProfile', [
            'user' => $name,
            'from' => $secret['profile'] ?? null,
            'to' => $profile,
            'kicked' => $kicked,
        ]);

        return $kicked;
    }

    /**
     * Change the profile of many subscribers, continuing past failures.
     *
     * The target profile is checked once up front. Each user is then updated
     * independently — a missing secret is recorded in `failed` instead of
     * aborting the run, so a nightly billing job always finishes.
     *
     * @param  string[] $names   PPPoE usernames
     * @param  string   $profile Target PPP profile name
     * @param  bool     $kick    Disconnect active sessions so the plan applies immediately
     * @return array{succeeded: list<string>, failed: array<string, string>}
     *                           `failed` maps username => error message
     *
     * @throws ResourceNotFoundException When the profile does not exist
     */
    public function bulkChangeProfile(array $names, string $profile, bool $kick = true): array
    {
        $this->validateNotEmpty($profile, 'profile');
        $this->assertProfileExists($profile);

        $result = ['succeeded' => [], 'failed' => []];

        foreach ($names as $name) {
            try {
                $this->changeProfile($name, $profile, $kick);
                $result['succeeded'][] = $name;
            } catch (\Throwable $e) {
                $result['failed'][$name] = $e->getMessage();
            }
        }

        return $result;
    }

    /**
     * Suspend a subscriber: disable the secret and disconnect any live session.
     *
     * Safe to call for an offline or already-suspended subscriber. Fires
     * SessionDisconnected with reason "suspended" when a session is dropped.
     *
     * For redirect-to-payment-page setups, move the user to a restricted
     * profile instead: `changeProfile($name, 'suspended')`.
     *
     * @param  string $name PPPoE username
     * @return bool         True if an active session was disconnected
     *
     * @throws ResourceNotFoundException When the secret does not exist
     */
    public function suspend(string $name): bool
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $this->client->query(self::CMD_SECRET_DISABLE, [
            '.id' => $this->extractId($secret, 'pppoe-secret'),
        ]);

        $kicked = $this->disconnectIfOnline($name, 'suspended');

        MikrotikLogger::critical('pppoe', 'suspend', $name);

        return $kicked;
    }

    /**
     * Restore a suspended subscriber by re-enabling the secret.
     *
     * Safe to call for a subscriber who is not suspended.
     *
     * @param  string $name PPPoE username
     * @return void
     *
     * @throws ResourceNotFoundException When the secret does not exist
     */
    public function unsuspend(string $name): void
    {
        $this->validateNotEmpty($name, 'name');
        $secret = $this->findSecret($name);

        if (! $secret) {
            throw ResourceNotFoundException::for('pppoe-secret', $name);
        }

        $this->client->query(self::CMD_SECRET_ENABLE, [
            '.id' => $this->extractId($secret, 'pppoe-secret'),
        ]);

        MikrotikLogger::warning('pppoe', 'unsuspend', ['user' => $name]);
    }

    /**
     * Get every secret assigned to a profile — e.g. all subscribers on a plan.
     *
     * @param  string $profile PPP profile name
     * @return list<array<string, string>> Matching secrets (empty when none)
     */
    public function getSecretsByProfile(string $profile): array
    {
        $this->validateNotEmpty($profile, 'profile');

        return $this->client->query(
            self::CMD_SECRET_PRINT,
            queries: ["profile={$profile}"]
        );
    }

    /**
     * Disconnect the user's active session if there is one.
     *
     * @param  string $name   PPPoE username
     * @param  string $reason SessionDisconnected reason
     * @return bool           True if a session was disconnected
     */
    private function disconnectIfOnline(string $name, string $reason): bool
    {
        $sessions = $this->client->query(
            self::CMD_ACTIVE_PRINT,
            queries: ["name={$name}"]
        );

        if (empty($sessions)) {
            return false;
        }

        $this->disconnect($sessions[0], $name, $reason);

        return true;
    }

    /**
     * Remove an active session and dispatch SessionDisconnected.
     *
     * @param  array<string, string> $session Row from /ppp/active/print
     * @param  string                $name    PPPoE username
     * @param  string                $reason  manual | suspended | profile-changed
     * @return void
     */
    private function disconnect(array $session, string $name, string $reason): void
    {
        $this->client->query(
            self::CMD_ACTIVE_REMOVE,
            ['.id' => $this->extractId($session, 'pppoe-session')]
        );

        // Dispatch event — listeners handle notifications/billing
        if (class_exists(\Illuminate\Support\Facades\Event::class)) {
            \Illuminate\Support\Facades\Event::dispatch(
                new \ZillEAli\MikrotikLaravel\Events\SessionDisconnected(
                    username: $name,
                    router: $this->routerName,
                    service: 'pppoe',
                    ip: $session['address'] ?? null,
                    uptime: $session['uptime'] ?? null,
                    reason: $reason,
                    raw: $session,
                )
            );
        }
    }

    /**
     * @param  string $profile PPP profile name
     * @return void
     *
     * @throws ResourceNotFoundException When the profile does not exist
     */
    private function assertProfileExists(string $profile): void
    {
        $profiles = $this->client->query(
            self::CMD_PROFILE_PRINT,
            queries: ["name={$profile}"]
        );

        if (empty($profiles)) {
            throw ResourceNotFoundException::for('pppoe-profile', $profile);
        }
    }

    // =========================================================
    // Profiles
    // =========================================================

    /**
     * Get all PPPoE profiles (bandwidth plans).
     *
     * @return array[] List of profiles with rate-limit, session-timeout, etc.
     */
    public function getProfiles(): array
    {
        return $this->client->query(self::CMD_PROFILE_PRINT);
    }

    /**
     * Create a new PPPoE profile (bandwidth plan).
     *
     * @param  array $data Required: name. Optional: rate-limit, session-timeout, etc.
     * @return void
     *
     * Example:
     *  $manager->createProfile([
     *      'name'          => '10mbps',
     *      'rate-limit'    => '10M/10M',
     *      'session-timeout' => '30d',
     *  ]);
     */
    public function createProfile(array $data): void
    {
        $this->client->query(self::CMD_PROFILE_ADD, $data);

        MikrotikLogger::info('pppoe', 'createProfile', ['name' => $data['name'] ?? null]);
    }

    // =========================================================
    // Streaming (memory-efficient for large deployments)
    // =========================================================

    /**
     * Stream PPPoE secrets (users) one row at a time.
     *
     * Use instead of getSecrets() when managing tens of thousands of users.
     * The generator fetches and yields one record per iteration without
     * loading the full result set into memory.
     *
     * Usage:
     *  foreach (MikroTik::pppoe()->streamSecrets() as $secret) {
     *      echo $secret['name'];
     *  }
     *
     * @return \Generator<int, array<string, string>>
     */
    public function streamSecrets(): \Generator
    {
        return $this->client->queryStream(self::CMD_SECRET_PRINT);
    }

    /**
     * Stream active PPPoE sessions one row at a time.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function streamSessions(): \Generator
    {
        return $this->client->queryStream(self::CMD_ACTIVE_PRINT);
    }
}
