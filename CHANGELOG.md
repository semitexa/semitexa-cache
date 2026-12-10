# Changelog

Changes to `semitexa/cache` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

## Unreleased

### Security
- Requires `predis/predis` `^3.7.1` (was `^2.0`). Every Predis 2 release is blocked by Composer for two advisories (PKSA-f9j7-4qg7-xnh7, command injection on cluster and replication connections; PKSA-b567-hr8h-6y87, a quadratic-time regex in `MONITOR` parsing). One advisory has no fixed release yet and covers every Predis 3: PKSA-rsrk-k4fb-2km5, a cluster transaction abort that leaves `MULTI` open. Semitexa uses no Redis cluster and no `MULTI`; a project ignores that one id in `config.policy.advisories.ignore-id` of its root `composer.json` (a new semitexa/ultimate project already does) and removes it once Predis ships a fix.

### Changed
- An unreachable Redis is still a cache miss on Predis 3. A refused connect is now a `Predis\Connection\Resource\Exception\StreamInitException` and a timed-out read a `Predis\TimeoutException`, not a `ConnectionException`: `get()` and `put()` degrade on all three, and `forget()` and `clearNamespace()` still throw, now with those classes.
