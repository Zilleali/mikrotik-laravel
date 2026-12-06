# Changelog

All notable changes to `zilleali/mikrotik-laravel` are documented here.

Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [1.9.0] — 2026-12-06

### Added

#### Subscriber lifecycle — PPPoE (`MikroTik::pppoe()`)

- `changeProfile(name, profile, kick = true)` — plan upgrade / downgrade; checks the profile exists, and disconnects an online subscriber so the new rate-limit applies immediately (RouterOS only applies a profile at session start). Returns whether a session was dropped; offline subscribers are just updated
- `bulkChangeProfile(names, profile, kick = true)` — checks the profile once, then updates each user independently and returns `['succeeded' => [...], 'failed' => [name => error]]`, so one missing user never aborts a billing run
- `suspend(name)` / `unsuspend(name)` — disable / enable the secret and drop any live session; safe for offline or already-suspended subscribers
- `getSecretsByProfile(profile)` — every subscriber on a plan
- `SessionDisconnected` now carries reason `suspended` or `profile-changed` for these disconnects (`manual` for `kickSession()`)

#### Subscriber lifecycle — Hotspot (`MikroTik::hotspot()`)

- `kickUser(name)` — disconnects **every** session of a user (shared-users > 1) and returns the count; returns 0 instead of throwing when the user is offline. `kickHost()` is unchanged
- `updateProfile(name, data)` / `deleteProfile(name)` — manage hotspot user profiles; the built-in `default` profile cannot be deleted

#### RouterOS 7 WiFi — `MikroTik::wireless()`

- `WirelessManager` now works with the RouterOS 7 WiFi package (`/interface/wifi`, and `/interface/wifiwave2` on 7.12 and earlier) as well as the legacy `/interface/wireless` package — same methods, no code changes
- Driver `auto` (default) detects the stack per router on first use, so mixed fleets need no configuration; force one with `MIKROTIK_WIRELESS_DRIVER` (`auto` | `wireless` | `wifi` | `wifiwave2`) or `new WirelessManager($client, 'wifi')`
- `getDriver()` / `isWifiPackage()` — which stack the router uses
- On the WiFi package, registration-table rows also expose RouterOS `signal` as `signal-strength`, so code written for the legacy package keeps working
- New config block: `mikrotik.wireless.driver`

#### DHCP — `MikroTik::dhcp()`

- `addStaticLease(ip, mac, ?server, ?comment)` — reserve an IP for a device
- `enableServer(name)` / `disableServer(name)`

#### IP Pool utilization — `MikroTik::ipPool()`

- `getUtilization(pool)` — `['pool', 'total', 'used', 'free', 'percent']`; alert before PPPoE / DHCP clients run out of addresses
- `getAllUtilization()` — every pool, fullest first, in two API calls
- `countRangeAddresses(ranges)` — size of a RouterOS `ranges` value (single IPs, `a-b` ranges and CIDR prefixes, comma-separated)

#### Nullable `findX()` lookups

- Every lookup that returns null when nothing matches now has a `findX()` twin with the same signature: `findSecret()`, `findSecretByIp()`, `findUser()` (Hotspot and Router Users), `findSimpleQueue()`, `findPool()`, `findBridge()`, `findLeaseByMac()`, `findLeaseByIp()`, `findStaticEntry()`, `findInterface()`, `findAddress()`, `findServer()`, `findDefaultRoute()`, `findRouteByDestination()`, `findScript()`, `findScheduler()`, `findUserSession()`, `findTarget()`, `findArpByIp()`, `findArpByMac()`, `findMacByIp()`, `findIpByMac()`, `findPppoeUserUsage()` (24 methods)
- Use `findX()` when "not found" is a normal outcome; the package's own internal lookups now use them

### Deprecated

- **`getX()` returning null** for the 24 lookups above. In 1.x nothing changes — `getX()` delegates to `findX()` and still returns null. From **v2.0** `getX()` throws `ResourceNotFoundException` when nothing is found, as the package convention requires. To prepare, switch `if (! $x = ...->getX())` checks to `findX()`. (`SystemManager::getTemperature()` is not affected: null means the router has no sensor.)

### Fixed

#### Logging configuration

- `config/mikrotik.php` had no `logging` block, so `MIKROTIK_LOG_ENABLED`, `MIKROTIK_LOG_CHANNEL` and `MIKROTIK_LOG_LEVEL` had no effect — package logging was always on, to `stack`, at `info`. The block now ships with the config. **If you published the config before v1.9.0**, add the `logging` block or republish (`php artisan vendor:publish --tag=mikrotik-config --force`)
- `MIKROTIK_LOG_LEVEL` sets the level for routine writes; set it to `debug` to keep them out of an `info`-threshold channel. Destructive actions always log at warning

#### Session events — router name

- `SessionDisconnected` fired by `PppoeManager` (`kickSession()`, `suspend()`, `changeProfile()`) always reported router `default`. It now carries the router the session was dropped on, whether selected with `MikroTik::on('x')`, a one-shot `MikroTik::router('x')`, or `MikroTik::fleet()` — so listeners on a multi-router setup update the right NAS. `PppoeManager` takes an optional second constructor argument `$routerName` (default `'default'`)

#### DHCP

- `makeLeaseStatic()` sent `/ip/dhcp-server/lease/set`, which RouterOS rejects for dynamic leases — it now uses `/ip/dhcp-server/lease/make-static`

#### Logging — every write method now logs through `MikrotikLogger`

- 77 write methods across 19 managers did not log at all, including 15 destructive ones (`removeRoute`, `deletePool`, `removeAddress`, `deleteLease`, `flushCache`…) that the logging convention requires at `critical`
- Levels: `critical` for destructive actions (remove / delete / flush); `warning` for enable / disable and security-sensitive writes (router users, firewall and bridge rules, scripts and schedulers, RADIUS, routes, WireGuard peers, wireless access list); `info` (the configured level) for other creates and updates
- Logs are written only after the router accepts the command — a rejected write is never logged as done
- Passwords and secrets never reach log context: creates log identifying fields only (name, profile, address…) and updates log the changed field names (`'fields' => ['password']`), never their values
- Covered managers: ARP, Bridge, DHCP, DNS, Firewall, Hotspot, Interface, IP Address, IP Pool, NTP, PPPoE, Queue, RADIUS, Route, Router Users, Script, Syslog, VPN, Wireless

---

## [1.8.1] — 2026-12-06

### Dependencies

#### Security — lockfile refresh (CI / development only)

- Regenerated `composer.lock`, clearing all 36 advisories reported by `composer audit` (2 high in `laravel/framework`, 1 high in `symfony/yaml`)
- `laravel/framework` 12.69.3 → 12.75.0
- `symfony/http-kernel`, `http-foundation`, `filesystem`, `yaml` → 7.4.25; `routing`, `mailer`, `mime` → 7.4.24
- `livewire/livewire` 4.4.7 → 4.4.11, `laravel/pulse` 1.8.1 → 1.11.0
- `phpstan/phpstan` 2.2.9 → 2.4.0, `phpstan/phpstan-phpunit` 2.0.21 → 2.1.8, `friendsofphp/php-cs-fixer` 3.95.27 → 3.95.33
- `composer.json` constraints unchanged — applications installing the package resolve their own versions and are not affected

#### Dependabot

- PRs now target `develop` instead of `main`
- Minor/patch updates are grouped into one PR per dependency type (production / development), so lockfile-only PRs no longer conflict with each other

---

## [1.8.0] — 2026-10-04

### Added

#### FleetManager — `MikroTik::fleet()` (multi-router management)

- `each(callback)` — run any operation on every router; returns a `FleetResult`, one unreachable site never aborts the run
- `health()` — identity, version, board, CPU, memory %, uptime and API latency for every router
- `reachable()` / `unreachable()` — split the fleet by live API reachability
- `activeSessionCounts()` / `totalActiveSessions()` — PPPoE + Hotspot counts per router and fleet-wide
- `findPppoeSession(username)` / `findSessionByIp(ip)` / `findHotspotSession(username)` — locate which NAS a subscriber is on
- `kickPppoeEverywhere(username)` — disconnect a subscriber on every router they are online on (logged at critical)
- `only(...)` / `except(...)` / `group(name)` — target a subset; routers are tagged via a `groups` key in `config.routers`
- `fleet.include_default` config (`MIKROTIK_FLEET_INCLUDE_DEFAULT`) — skip the top-level router when it is duplicated in `routers`

#### Router Scoping

- `MikroTik::on('branch')` — manager pinned to one router for any number of calls (unlike `router()`, which resets after one call); shares the connection pool
- `MikroTik::getRouterNames(?group)` — list configured routers, optionally by group
- `MikroTik::currentRouterName()` — router the next call will target

#### `FleetResult`

- `successful()`, `failed()`, `get()`, `error()`, `succeededRouters()`, `failedRouters()`, `hasFailures()`, `map()`, `toArray()`; countable and iterable

#### Artisan

- `php artisan mikrotik:fleet` — one-screen health + sessions table for all routers; `--group`, repeatable `--router`, `--json`; exits non-zero if any router is down

### Fixed

- `mikrotik:sync --router=X` and `mikrotik:monitor --router=X` only sent the first query to router X — system resources, identity and hotspot data came from the default router and were cached under X's key
- Default router ignored `MIKROTIK_SSL_VERIFY` and `MIKROTIK_SSL_CA_CERT` — `verify_peer` / `ca_cert_path` were dropped from its resolved config
- `SessionCreated` / `SessionDisconnected` dispatched from a pinned manager now carry the correct router name
- Facade docblock was missing `diagnostics()` and `export()`, so IDEs and static analysis could not resolve them

---

## [1.7.0] — 2026-07-04

### Added

#### MikrotikFake — Test Helper

- `MikrotikFake::fake()` — swaps the Laravel container binding; no real router needed in tests
- `forCommand(command, rows)` — pre-load responses keyed by RouterOS command path
- `forStream(command, rows)` — pre-load rows for Generator-based streaming methods
- `assertQueried(command)` — assert a command was sent to the router
- `assertNotQueried(command)` — assert a command was NOT sent
- `assertQueryCount(int)` — assert total number of commands sent
- `recordedQueries()` — full ordered list of commands sent during the test
- `FakeRouterosClient` — internal fake socket client; no TCP connection opened

#### Laravel Pulse Card

- `RouterHealthRecorder` — records CPU%, memory%, API latency, uptime beats into Pulse storage
- `RouterHealthCard` — Livewire card rendering router health with color-coded bars
- Blade view `mikrotik-laravel::pulse.router-health` — dark/light theme aware
- Registered automatically when `laravel/pulse` is installed — zero config required
- Optional: add `laravel/pulse: ^1.0` to your app to enable
- Publish views: `php artisan vendor:publish --tag=mikrotik-pulse-views`

#### DiagnosticsManager — `MikroTik::diagnostics()`

- `isAlive()` — lightweight bool health check via `/system/identity/print`
- `ping()` — structured result: `{host, port, connected, alive, latency_ms, error}`
- `latency(samples)` — averaged N-sample API latency in milliseconds
- `getRaw(command, params)` — raw protocol words for debugging
- `connectionInfo()` — `{host, port, connected, protocol: 'API'|'API-SSL'}`

#### ExportManager — `MikroTik::export()` (SSH-based)

- `exportFull(flags)` — full `/export` text via SSH
- `exportSection(section, flags)` — section-specific export e.g. `/ip/firewall/filter`
- `parseConfig(raw)` — parses export text into `['section' => ['cmd', ...]]` map
- `diffConfigs(before, after)` — returns `{added, removed, sections_changed}`
- Requires: SSH service on router + `MIKROTIK_SSH_KEY` env var + `spatie/ssh` (auto-installed)

#### Generator Streaming

- `RouterosClient::queryStream()` — lazy row-by-row iteration via PHP Generator
- `PppoeManager::streamSecrets()` / `streamSessions()`
- `HotspotManager::streamUsers()` / `streamSessions()`
- `QueueManager::streamQueues()`
- `DhcpManager::streamLeases()`
- `SessionMonitor::streamActiveSessions()` — combined PPPoE + Hotspot with `type` key

#### Socket / Timeout Config

- `RouterosClient::configure()` — apply `socket_timeout`, `socket_blocking`, `throw_timeout_exception`
- `MIKROTIK_SOCKET_TIMEOUT` — socket read timeout (default 30s)
- `MIKROTIK_SOCKET_BLOCKING` — blocking mode toggle (default true)
- `MIKROTIK_THROW_TIMEOUT_EXCEPTION` — throw on timeout vs return empty (default true)
- Timeout detection in `decodeLength()` via `stream_get_meta_data()`

### Dependencies

- Added `spatie/ssh: ^1.8` to `require`
- Added `laravel/pulse: ^1.0` to `require-dev` and `suggest`

---

## [1.6.0] — 2026-06-24

### Added

- `MikrotikLogger` — centralized PSR-3 logging across all 22 service managers
- Structured log context: manager name, action, target, router name
- Log channel and level configurable via `MIKROTIK_LOG_CHANNEL` / `MIKROTIK_LOG_LEVEL`
- Log enable/disable toggle via `MIKROTIK_LOG_ENABLED`
- `MikrotikLogger::critical()` — dedicated log method for destructive operations (reboot, delete, kick)
- `MikrotikLogger::connection()` — connection lifecycle events (connect, disconnect, retry)

---

## [1.5.0] — 2026-06-10

### Added

#### Input Validation

- All 18 writable service managers validate required fields before sending to router
- `ResourceNotFoundException` — thrown when `getX()` returns no result for a given name/ID
- `.id` validation in API responses — detects missing IDs from router replies
- Structured `ValidationException` messages with field names

#### Exception Improvements

- `ConnectionException::routerNotFound()` — named router not in config
- `ConnectionException::retriesExhausted()` — all retry attempts failed
- `ApiException::notFound()` — resource not found on router
- `ApiException::permissionDenied()` — API user lacks permission

---

## [1.4.0] — 2026-05-26

### Added

- PHPStan level 5 static analysis — zero errors
- `ConnectionException` factory methods — unreachable,
  authenticationFailed, timeout, routerNotFound, retriesExhausted
- `ApiException` factory methods — fromTrap, permissionDenied, notFound
- PHPStan CI job added to pipeline
- Facade `@method` docblocks fixed — all use statements added

### Fixed

- `MikrotikManager` — inline comments cleaned
- `MikroTik` Facade — missing use statements added

## [1.3.0] — 2026-05-20

### Fixed

- CI pipeline — pin `shivammathur/setup-php` to commit hash
  for supply chain attack prevention
- `.gitignore` — ensure `.php-cs-fixer.cache` excluded from git history

---

## [1.2.0] — 2026-05-19

### Added

- `IpAddressManager` — IP address CRUD, enable/disable, interface filter
- `ArpManager` — ARP table, static entries, MAC lookup, cache flush
- `DnsManager` — static entries, cache, server config, domain blocking
- `RouteManager` — static routes, default gateway, failover routes
- `NtpManager` — NTP client config, timezone, sync status
- `ScriptManager` — scripts CRUD, run script, schedulers
- `SyslogManager` — remote targets, rules, setupRemoteSyslog() one-call
- `SessionMonitor` — combined PPPoE+Hotspot sessions, isUserOnline(), getSummary()
- `UsageTracker` — per-user bandwidth, getTopUsers(), getTotalNetworkUsage()
- `RateLimiter` — API call throttling, per-second/minute limits

---

## [1.1.0] — 2026-05-18

### Added

#### SSL Connection

- `RouterosClientSSL` — TLS encrypted connection via port 8729
- Self-signed certificate support — ISP standard
- `verifyPeer` option for strict CA verification
- Auto-selected from config: `MIKROTIK_SSL=true`
- `getConnectionInfo()` — returns SSL status

#### Bridge Manager

- `getBridges()` / `getBridge($name)`
- `addBridge($data)` / `removeBridge($name)`
- `getBridgePorts()` / `getBridgePortsByBridge($bridge)`
- `addBridgePort($data)` / `removeBridgePort($interface)`
- `getPortCount($bridge)`
- `getBridgeHosts()` / `getBridgeHostsByBridge($bridge)`
- `getBridgeFilters()` / `addBridgeFilter($data)`

#### ConnectionPool

- Persistent `RouterosClient` connections keyed by router name
- `isAlive($name)` — health check before reuse
- `pruneDeadConnections()` — cleanup dropped connections
- `getAliveConnections()` — list active connections
- `flush()` — disconnect all
- `MikrotikManager` refactored to use pool instead of plain array

#### Widget Stubs

- Framework-agnostic widget data classes — no UI dependency
- `ActiveSessionsWidget` — PPPoE + Hotspot session data
- `RouterHealthWidget` — CPU, RAM, uptime, version data
- `BandwidthChartWidget` — TX/RX traffic data
- `InterfaceTableWidget` — interface status data

---

## [1.0.0] — 2026-05-16

### Added

#### Core

- `RouterosClient` — TCP socket client with RouterOS sentence protocol
- Variable-length encoding/decoding (1–5 bytes)
- RouterOS v6.43+ plain login + legacy MD5 challenge-response
- Auto-disconnect via destructor — no socket leaks
- Retry mechanism — configurable `retry_attempts` + `retry_delay`
- `MikrotikManager` — central manager with multi-router support
- `MikroTik` Facade — static access to all managers
- `CachingProxy` — transparent TTL caching with auto-invalidation on write

#### Managers (12 total)

- `PppoeManager` — secrets, profiles, sessions, bulk operations
- `HotspotManager` — users, profiles, active hosts, voucher generation
- `QueueManager` — simple/tree queues, bulk bandwidth limits
- `FirewallManager` — filter rules, NAT, mangle, address lists
- `SystemManager` — resources, health, logs, ping, reboot
- `InterfaceManager` — interfaces, traffic, VLANs, enable/disable
- `DhcpManager` — leases, servers, static lease conversion
- `WirelessManager` — registration table, access list, client count
- `IpPoolManager` — pools, used addresses
- `RadiusManager` — servers, incoming CoA config
- `RouterUserManager` — router users, groups, active sessions
- `VpnManager` — WireGuard peers, L2TP/PPTP sessions

#### Events

- `SessionCreated` — PPPoE/Hotspot session created
- `SessionDisconnected` — PPPoE/Hotspot session disconnected
- `RouterConnected` — successful router connection
- `RouterUnreachable` — router unreachable after retries

#### Artisan Commands

- `php artisan mikrotik:ping` — test router TCP connectivity
- `php artisan mikrotik:sync` — sync router data to Laravel cache
- `php artisan mikrotik:monitor` — real-time terminal health monitor

#### Infrastructure

- GitHub Actions CI — PHP 8.2/8.3 × Laravel 11/12
- PHP CS Fixer code style enforcement
- Packagist published — `composer require zilleali/mikrotik-laravel`
- Branch protection rules on `main`
- Issue templates — bug report, feature request, RouterOS integration
- Community standards — CODE_OF_CONDUCT, CONTRIBUTING, SECURITY, PR template

### Tests

- 70+ unit tests across all managers
- Mock-based testing — no real router required
- `TrackableClient` for cache hit/miss verification
