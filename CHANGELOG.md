# Changelog

Changes to `semitexa/cache` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

## 2026.12.10.1734 — 2026-12-10

### Security
- Requires `predis/predis` `^3.7.1` (was `^2.0`). Every Predis 2 release is blocked by Composer for two advisories (PKSA-f9j7-4qg7-xnh7, command injection on cluster and replication connections; PKSA-b567-hr8h-6y87, a quadratic-time regex in `MONITOR` parsing). PKSA-rsrk-k4fb-2km5, a cluster transaction abort that leaves `MULTI` open, affects Predis 3.0.0 to 3.6.x and is fixed in 3.7.0, so `^3.7.1` needs no advisory ignore.

### Changed
- An unreachable Redis is still a cache miss on Predis 3. A refused connect is now a `Predis\Connection\Resource\Exception\StreamInitException` and a timed-out read a `Predis\TimeoutException`, not a `ConnectionException`: `get()` and `put()` degrade on all three, and `forget()` and `clearNamespace()` still throw, now with those classes.
