<?php

declare(strict_types=1);

namespace Switon\Redis;

use Redis;
use Switon\Core\Attribute\AiEntry;

/**
 * Redis client for commands, pipelines, transactions and subscriptions.
 *
 * Use the injected client for independent commands. Keep one transient client for
 * a transaction, pipeline, scan or subscription. Both paths use the configured
 * database. Both reject `select()` before execution.
 *
 * On a shared client, `CallInPoolException` can also follow execution if the
 * command returned an object. Check for side effects before retrying.
 *
 * Road-signs:
 * - transactions / pipelines / subscriptions: getTransient()
 * - connection and command events: RedisConnected / RedisCalling / RedisCalled
 * - application cache: SimpleCache (switon/cache)
 * - delayed jobs: QueueInterface (switon/queue)
 * - named Redis clients: NamedLookupInterface
 *
 * @see \Switon\Caching\SimpleCache
 * @see \Switon\Throttle\RateLimiterInterface Redis rate limiting (switon/throttle)
 * @see \Switon\Queue\QueueInterface
 * @see \Switon\Di\NamedLookupInterface
 * @see \Switon\Redis\Client::scan()
 * @see \Switon\Redis\Client::hScan()
 * @see \Switon\Redis\Client::sScan()
 * @see \Switon\Redis\Client::zScan()
 * @see \Switon\Redis\Exception\CallInPoolException
 *
 * @mixin Redis
 *
 * @method list<array{string, int}> _masters() Primary node addresses on Redis Cluster.
 * @method mixed ping(string|array{string, int}|null $keyOrMessage = null, ?string $message = null) Cluster calls require a routing key or node first.
 * @method array<array-key, mixed>|false|static info(string|array{string, int} ...$sections) Cluster calls take the routing key or node before sections.
 * @method int|static dbsize(string|array{string, int}|null $node = null) Cluster calls require a routing key or node.
 * @method string getHost() Connected node address. Sentinel diagnostics read this from the transient client.
 * @method int getPort() Connected node port. Sentinel diagnostics read this from the transient client.
 *
 * @see \Switon\Redis\Client
 * @see \Switon\Redis\Client::__call()
 * @see \Switon\Redis\Client::getTransient()
 * @see \Switon\Di\Factory
 * @see \Switon\Redis\Connection
 * @see \Switon\Redis\Exception
 * @see \Switon\Redis\Event\RedisConnecting
 * @see \Switon\Redis\Event\RedisConnected
 * @see \Switon\Redis\Event\RedisCalling
 * @see \Switon\Redis\Event\RedisCalled
 * @see \Switon\Redis\Event\RedisClose
 */
#[AiEntry('redis', 'pubsub', 'redis-cluster', 'redis-sentinel')]
interface ClientInterface
{
    /**
     * Returns the configured Redis URI for inspection.
     *
     * Guidance: redact credentials or query secrets before displaying this value to end users.
     *
     * @return string|null URI or null when not available
     */
    public function getUri(): ?string;

    /**
     * Creates a transient client bound to one dedicated connection.
     *
     * Call this on the injected client and keep the result through the entire operation.
     * Calling it on a transient client returns the same instance.
     * Use the same instance for `watch()`, `multi()` and `exec()`, or for every page
     * of a scan. Fluent batch calls return that transient client.
     *
     * Releasing the last reference discards unfinished batches and clears watches
     * before returning the connection. If reset fails, the wrapper detaches the handle and attempts to close it.
     *
     * @return static
     *
     * @throws \Switon\Pooling\Exception\BusyException If the pool cannot supply a connection
     */
    public function getTransient(): static;
}
