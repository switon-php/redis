# Design Rationale {#design-rationale}

## Why make connection ownership explicit? {#purpose}

Two independent reads can use different connections. A `WATCH`, a read and a subsequent
transaction must reach the same connection. The application knows where that sequence ends.
`getTransient()` makes the boundary visible without requiring a second pool configuration.

## What keeps a chain alive? {#transient-client}

The transient client is a clone holding a `PoolGuard` from the original client's pool.
When phpredis returns its own handle for a queued command, Switon returns the transient
client to the caller. That keeps the guard alive even in `getTransient()->pipeline()->get($key)->exec()`.

The last reference controls return. An assigned client still holds its slot after `exec()`.
Keep it local to the operation or release it with `unset()` when finished.

## What can the next borrower inherit? {#cleanup}

Before the guard returns the connection, Switon discards an unfinished transaction or
pipeline and clears an outstanding watch. A pipeline flush leaves server-side watches active,
so cleanup checks for a pending watch even after a batch has finished. An idle heartbeat
would enqueue an extra command inside a batch, so the check is skipped during a batch or watch.

If cleanup fails, the wrapper detaches the native handle and explicitly attempts to close it.
Dropping the PHP reference alone can leave a persistent socket available to another borrower
with an active watch. Failed database selection also closes the handle before propagating the error.

Database selection lasts beyond a command. Each client chooses its database when opening
the connection. Both borrowing modes reject `select()`. The client does not track arbitrary
state changes made through raw commands or native driver options.

## Why are scans explicit methods? {#scans}

PHP's `__call()` cannot recover a caller's reference from an ordinary argument.
The four scan methods accept a cursor by reference and keep that reference while
forwarding the call through the usual command events.

## See also {#see-also}

- [Usage guide](README.md#quick-start)
- [Troubleshooting](faq.md#redis-faq)
