<?php

declare(strict_types=1);

namespace Switon\Redis;

use Psr\EventDispatcher\EventDispatcherInterface;
use Redis;
use RedisCluster;
use RedisClusterException;
use RedisException;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ClockInterface;
use Switon\Core\MakerInterface;
use Switon\Core\OwnerAwareInterface;
use Switon\Redis\Connector\ClusterConnector;
use Switon\Redis\Connector\RedisConnector;
use Switon\Redis\Connector\SentinelConnector;
use Switon\Redis\Event\RedisCalled;
use Switon\Redis\Event\RedisCalling;
use Switon\Redis\Event\RedisClose;
use Switon\Redis\Event\RedisConnected;
use Switon\Redis\Event\RedisConnecting;
use Switon\Redis\Exception\AuthException;
use Switon\Redis\Exception\ConnectionException;
use Switon\Redis\Exception\DatabaseSelectException;
use Switon\Redis\Exception\InvalidUriFormatException;
use Throwable;

use function in_array;
use function is_string;
use function preg_match;
use function strtolower;

/**
 * Manages Redis single-node, TLS, Sentinel, and Cluster connections from URI definitions.
 *
 * Guidance: Use `sentinel://.../<master>` for HA master discovery and `rediss://` for TLS transport.
 *
 * Road-signs:
 * - scheme router in getConnect()
 * - rediss uses tls:// host for Redis connect
 * - sentinel resolves master then connects Redis
 * - cluster seeds build RedisCluster
 * - heartbeat failure triggers reconnect + re-resolve
 *
 * @see \Switon\Redis\ClientInterface
 * @see \Switon\Redis\Client
 * @see \Switon\Redis\Event\RedisConnecting
 * @see \Switon\Redis\Event\RedisConnected
 * @see \Switon\Redis\Event\RedisCalling
 * @see \Switon\Redis\Event\RedisCalled
 * @see \Switon\Redis\Event\RedisClose
 *
 * @implements OwnerAwareInterface<ClientInterface>
 */
class Connection implements OwnerAwareInterface
{
    #[Autowired] protected ClientInterface $owner;
    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected ClockInterface $clock;
    #[Autowired] protected MakerInterface $maker;

    #[Autowired] protected string $uri;
    /** @var array<string, ConnectorInterface|string> URI scheme to connector instance, class name or DI alias. */
    #[Autowired] protected array $connectors = [
        'cluster' => ClusterConnector::class,
        'redis' => RedisConnector::class,
        'rediss' => RedisConnector::class,
        'sentinel' => SentinelConnector::class,
    ];

    protected Redis|RedisCluster|null $redis = null;
    protected ?float $last_heartbeat = null;
    protected int $heartbeat;
    protected bool $watching = false;

    /**
     * Initialize heartbeat interval from URI query.
     *
     * Uses `heartbeat` when provided; defaults to 60 seconds.
     */
    /** @noinspection PhpTypedPropertyMightBeUninitializedInspection */
    public function __construct()
    {
        if (preg_match('#heartbeat=(\d+)#', $this->uri, $match) === 1) {
            $this->heartbeat = (int)$match[1];
        } else {
            $this->heartbeat = 60;
        }
    }

    /**
     * Reset runtime connection state on clone.
     */
    public function __clone()
    {
        $this->redis = null;
        $this->last_heartbeat = null;
        $this->watching = false;
    }

    public function getOwner(): ClientInterface
    {
        return $this->owner;
    }

    /**
     * Resolves a native Redis client by URI scheme through protocol connectors.
     */
    protected function connectByUri(string $uri): Redis|RedisCluster
    {
        $scheme = RedisUri::scheme($uri);

        $connector = $this->connectors[$scheme] ?? null;
        if (is_string($connector)) {
            $connector = $this->maker->make($connector);
        }
        if ($connector instanceof ConnectorInterface) {
            return $connector->connect($uri);
        }

        InvalidUriFormatException::raise('Invalid Redis URI format: "{uri}"', ['uri' => RedisUri::endpoint($uri)]);
    }

    /**
     * Gets the active Redis connection and reconnects when heartbeat checks fail.
     *
     * Dispatches `RedisConnecting`/`RedisConnected` and applies URI options
     * for auth, database selection, and read timeout.
     *
     * @return Redis|RedisCluster
     *
     * @throws InvalidUriFormatException
     * @throws ConnectionException
     * @throws AuthException
     * @throws DatabaseSelectException
     */
    public function getConnect(): Redis|RedisCluster
    {
        // A heartbeat inside MULTI or a pipeline would add an unexpected reply.
        if ($this->redis !== null
            && $this->clock->microtime() - $this->last_heartbeat > $this->heartbeat
            && !$this->watching
            && $this->redis->getMode() === Redis::ATOMIC
        ) {
            try {
                $reply = $this->redis instanceof RedisCluster
                    ? @$this->redis->echo('heartbeat', 'heartbeat')
                    : @$this->redis->echo('heartbeat');
                if ($reply === false) {
                    $this->close();
                }
            } catch (RedisException|RedisClusterException) {
                $this->close();
            }
        }

        if ($this->redis === null) {
            $uri = $this->uri;

            $this->eventDispatcher->dispatch(new RedisConnecting($this, $uri));

            $redis = $this->connectByUri($uri);

            try {
                if ($redis instanceof Redis) {
                    $db = RedisUri::database($uri);
                    $query = RedisUri::query($uri);
                    if ($db !== 0 && !$redis->select($db)) {
                        DatabaseSelectException::raise('Failed to select Redis database {db}', ['db' => $db]);
                    }

                    if (($read_timeout = $query['read_timeout'] ?? null) !== null) {
                        $redis->setOption(Redis::OPT_READ_TIMEOUT, $read_timeout);
                    }
                }

                $this->eventDispatcher->dispatch(new RedisConnected($this, $uri, $redis));
            } catch (Throwable $failure) {
                // Dropping a persistent handle can put a partially configured socket back into phpredis.
                try {
                    $redis->close();
                } catch (Throwable) {
                    // Preserve the connection setup failure.
                }
                throw $failure;
            }

            $this->redis = $redis;
        }

        $this->last_heartbeat = $this->clock->microtime();

        return $this->redis;
    }

    /**
     * Closes the current Redis connection and dispatches `RedisClose`.
     */
    public function close(): void
    {
        $redis = $this->redis;
        if ($redis === null) {
            return;
        }

        $this->redis = null;
        $this->last_heartbeat = null;
        $this->watching = false;
        try {
            $this->eventDispatcher->dispatch(new RedisClose($this, $this->uri, $redis));
        } finally {
            $redis->close();
        }
    }

    /** @internal Clear unfinished work before returning a transient connection. */
    public function reset(): void
    {
        if ($this->redis === null) {
            return;
        }

        try {
            $redis = $this->redis;
            $mode = $redis->getMode();
            $clean = $mode === Redis::ATOMIC;
            // Cluster handles have no MULTI/PIPELINE reset. A non-atomic cluster client is closed below.
            if (!$clean && $redis instanceof Redis) {
                $clean = $redis->discard();
            }
            // Discarding a client-side pipeline leaves a server-side WATCH active.
            if ($clean && $this->watching && $mode !== Redis::MULTI) {
                $clean = $redis instanceof Redis && $redis->unwatch();
            }
        } catch (Throwable) {
            $clean = false;
        }
        $this->watching = false;

        if (!$clean) {
            try {
                $this->close();
            } catch (Throwable) {
                // The guard must still return the detached wrapper during destruction.
            }
        }
    }

    /**
     * Executes one Redis command with blocking-command timeout handling.
     *
     * `subscribe`, `psubscribe`, `ssubscribe` and `monitor` temporarily force `OPT_READ_TIMEOUT=-1`.
     *
     * @param string $name Redis command name
     * @param array<int|string, mixed> $arguments Redis command arguments
     *
     * @return mixed
     */
    public function call(string $name, array $arguments): mixed
    {
        $redis = $this->getConnect();

        $name = strtolower($name);
        $read_timeout = null;
        $native = $redis instanceof Redis ? $redis : null;
        if ($native !== null && in_array($name, ['subscribe', 'psubscribe', 'ssubscribe', 'monitor'], true)) {
            $read_timeout = $native->getOption(Redis::OPT_READ_TIMEOUT);
            $native->setOption(Redis::OPT_READ_TIMEOUT, -1);
        }

        try {
            // Only a real MULTI ends WATCH on EXEC or DISCARD. A pipeline can queue WATCH itself.
            $endsTransaction = $this->watching && ($name === 'exec' || $name === 'discard')
                && $redis->getMode() === Redis::MULTI;
            $return = @$redis->$name(...$arguments);
            if ($name === 'watch' && ($return === true || $return === $redis)) {
                $this->watching = true;
            } elseif ($endsTransaction || ($name === 'unwatch' && $return === true)) {
                $this->watching = false;
            }
        } finally {
            if ($read_timeout !== null && $native !== null) {
                $native->setOption(Redis::OPT_READ_TIMEOUT, $read_timeout);
            }
        }

        return $return;
    }

    /**
     * Wraps Redis command execution with `RedisCalling` and `RedisCalled` events.
     *
     * @param string $method Redis method name
     * @param array<int|string, mixed> $arguments Redis method arguments
     *
     * @return mixed
     */
    public function __call(string $method, array $arguments): mixed
    {
        $this->eventDispatcher->dispatch(new RedisCalling($this, $method, $arguments));

        $start_time = $this->clock->microtime();
        $return = $this->call($method, $arguments);
        $elapsed = $this->clock->elapsed($start_time);

        $this->eventDispatcher->dispatch(new RedisCalled($this, $method, $arguments, $elapsed, $return));

        return $return !== null && $return === $this->redis ? $this : $return;
    }
}
