# Redis Package {#redis-package}

Use `Switon\Redis\ClientInterface` for Redis commands in a Switon application. Independent
calls can use different connections. When the next command depends on state left by the last
one, keep a transient client for the operation.

**Key features:**

- Borrow a connection per command or pin one pool slot with `getTransient()`.
- Keep a scan cursor across batches and a transaction or pipeline on one connection.
- Configure single-node Redis, TLS, Sentinel or Cluster by URI.

## Installation {#installation}

PHP 8.3+ and the `redis` extension are required.

```bash
composer require switon/redis
```

## Quick Start {#quick-start}

Configure the default client in `switon.yml`. Set `REDIS_URL` to a URI such as
`redis://127.0.0.1:6379/0?pool_size=4&pool_timeout=1`.

```yaml
Switon\Redis\ClientInterface:
  class: Switon\Di\Factory
  default:
    uri: ${REDIS_URL}
```

Inject the client into a Switon-managed service. The first command opens the native connection.

```php
use Switon\Core\Attribute\Autowired;
use Switon\Redis\ClientInterface;

final class PageViews
{
    #[Autowired] protected ClientInterface $redis;

    public function record(int $pageId): int|false
    {
        return $this->redis->incr("views:$pageId");
    }
}
```

## Core Concepts {#core-concepts}

### Which client should I use? {#pooled-client}

| Task | Call |
| --- | --- |
| Independent commands such as `get()`, `set()` and `incr()` | Use the injected client |
| `watch()`, `multi()`, `pipeline()` or a cursor scan | Use one transient client for the whole operation |
| `subscribe()`, `pSubscribe()`, `sSubscribe()` or `monitor()` where supported by the driver | Use a transient client and budget a slot for the full call |
| Another logical database | Configure another client URI. Both modes reject `select()` |

A transient client borrows from the same pool. A long-running subscription can occupy a slot
indefinitely. Use a separate configured client for subscriptions that must not compete with requests.

### How do I run a batch? {#transient-client}

For single-node Redis, choose `multi()` to execute commands as a Redis transaction.
Choose `pipeline()` for batched network I/O without transaction semantics.
Executing or discarding a pipeline leaves an earlier `WATCH` active until you call
`unwatch()`, finish a Redis transaction or release the transient.

```php
$results = $redis->getTransient()->multi()
    ->incr('demo:orders')
    ->expire('demo:orders', 300)
    ->exec();
```

For an optimistic update, keep the same transient client from `watch()` through the read and
`exec()`. Handle a `false` result from `exec()` when the watched data changes.
If you decide against the update before `multi()`, call `unwatch()`.

### How do I scan every batch? {#scans}

Pass a variable by reference. An empty batch can still have a nonzero cursor.
This example scans one single-node database and counts distinct matching keys.

```php
function countPageKeys(\Switon\Redis\ClientInterface $redis): int
{
    $scan = $redis->getTransient();
    $cursor = null;
    $seen = [];
    do {
        $keys = $scan->scan($cursor, 'views:*', 100);
        foreach ($keys ?: [] as $key) {
            $seen[$key] = true;
        }
    } while ($cursor !== 0 && $cursor !== null);

    return count($seen);
}
```

For `hScan()`, `sScan()` and `zScan()`, pass the collection key before the cursor.
Cluster `scan()` also needs a routing key or node address after the cursor. One call targets one node.

## Configuration {#configuration}

### Connection URIs {#connection-uri}

```text
redis://127.0.0.1:6379/2?timeout=2&read_timeout=5
rediss://cache.example:6380/0?auth=example
sentinel://sentinel-a:26379,sentinel-b:26379/main?db=3
cluster://node-a:7000,node-b:7001?timeout=2
```

- `db` overrides the numeric database path. Sentinel uses the path for the master name,
  overridden by `master`. Cluster ignores database selection.
- Cluster seeds default to port 6379 and Sentinel seeds to 26379. Each seed can specify its own port.
  Enclose IPv6 addresses in brackets, as in `cluster://[::1]:7000,[::1]:7001`.
- `auth` authenticates to Redis. `sentinel_auth` authenticates to Sentinel separately.
  URI user information is excluded from seed addresses and does not supply authentication.
- `pool_size` defaults to four. `pool_timeout` defaults to one second and controls waiting
  for a free slot in coroutine mode. Zero tries immediately. Synchronous callers never wait for a slot.
- `timeout` controls connection setup. `read_timeout` controls reads, including Cluster reads. `persistent=1` takes effect only in coroutine mode.
- `heartbeat` sets the idle interval in seconds before a reuse check, initially 60.
  See [heartbeat behavior](faq.md#heartbeat-zero).

## Diagnostics {#diagnostics}

Use `redis:ping` to check connectivity, `redis:info` for connection metrics and
`redis:server` for server information. The optional connection name selects a named client.
For Cluster clients, each command checks one primary and reports its address. In `redis:info`,
`scope=cluster-primary` means the key count covers only that node.
For Sentinel, `redis:info` reports the resolved master’s host and port, the configured
`master` name and `scope=sentinel-master`. Use `redis:server` to compare the configured
Sentinel address with the master serving the request.

Treat `getUri()` and explicit `redis:info --uri` output as sensitive because they include the original URI.

The events in `Switon\Redis\Event` distinguish connection setup
(`RedisConnecting`, `RedisConnected`, `RedisClose`) from command calls
(`RedisCalling`, `RedisCalled`). A thrown command skips `RedisCalled`. Command arguments and
results can contain application data. Choose debug logging accordingly.

## Next {#next}

- [Diagnose pool and scan behavior](faq.md#redis-faq)
- [Understand transient lifetime](design.md#design-rationale)
- [Pool capacity and timeouts](https://github.com/switon-php/pool/blob/main/docs/README.md)
