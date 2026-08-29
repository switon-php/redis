<?php

declare(strict_types=1);

namespace Switon\Redis;

use Switon\Core\Attribute\Autowired;
use Switon\Pooling\PoolGuard;
use Switon\Pooling\PoolManagerInterface;
use Switon\Redis\Exception\CallInPoolException;

use function is_object;
use function preg_match;
use function strcasecmp;

/**
 * Redis client implementation backed by Switon connection pools.
 *
 * Ordinary calls borrow one slot per command. getTransient() pins one slot
 * until the last reference to that client is released. Choose the database
 * in the URI so subsequent borrowers cannot inherit a dynamic selection.
 *
 * @see \Switon\Redis\ClientInterface
 * @see \Switon\Redis\Connection
 * @see \Switon\Redis\Exception
 * @see \Switon\Redis\Exception\CallInPoolException
 * @see \Switon\Pooling\PoolManagerInterface
 * @see \Switon\Redis\Client::__call()
 * @see \Switon\Redis\Client::getTransient()
 */
class Client implements ClientInterface
{
    /** @var PoolManagerInterface<Client, Connection> */
    #[Autowired] protected PoolManagerInterface $poolManager;

    #[Autowired] protected ?string $uri;
    #[Autowired] protected int $pool_timeout = 1;
    #[Autowired] protected int $pool_size = 4;

    /** @var PoolGuard<Client, Connection>|null */
    protected ?PoolGuard $guard = null;

    public function getUri(): ?string
    {
        return $this->uri ?? null;
    }

    /**
     * Register this client in the pool manager and parse optional pool URI options.
     *
     * Supports `pool_timeout` and `pool_size` query parameters.
     */
    public function __construct()
    {
        if (isset($this->uri)) {
            if (preg_match('#pool_timeout=(\d+)#', $this->uri, $matches) === 1) {
                $this->pool_timeout = (int)$matches[1];
            }

            if (preg_match('#pool_size=(\d+)#', $this->uri, $matches) === 1) {
                $this->pool_size = (int)$matches[1];
            }

            $this->poolManager->add($this, [Connection::class, ['uri' => $this->uri, 'owner' => $this]], $this->pool_size);
        }
    }

    /**
     * Dispatch Redis calls through pooled or dedicated connections.
     *
     * Pooled calls reject transactions, scans and subscriptions before dispatch.
     * An unexpected object result is rejected after execution, so the command may
     * already have taken effect. Both modes reject `select()` before dispatch.
     *
     * @param string $method Redis method name
     * @param array<int|string, mixed> $arguments Redis method arguments
     *
     * @return mixed
     *
     * @throws CallInPoolException
     */
    public function __call(string $method, array $arguments): mixed
    {
        if (strcasecmp($method, 'select') === 0) {
            CallInPoolException::raise('Method "{method}" changes the connection database. Configure a separate client URI instead.', ['method' => $method]);
        }
        if (!$this->guard && preg_match('#^(watch|unwatch|multi|pipeline|[shz]?scan|[ps]?subscribe|monitor)$#i', $method)) {
            CallInPoolException::raise('Method "{method}" requires getTransient()', ['method' => $method]);
        }

        // Use the transient guard or borrow one connection from the pool.
        $guard = $this->guard ?? $this->poolManager->guard($this, $this->pool_timeout);
        /** @var Connection $connection */
        $connection = $guard->resource;

        $return = $connection->__call($method, $arguments);

        // Object returns are not allowed on pooled calls.
        if (!$this->guard && is_object($return)) {
            CallInPoolException::raise('Method "{method}" cannot be called in connection pool', ['method' => $method]);
        }

        // Keep the guard alive when phpredis returns itself for fluent calls.
        return $return === $connection ? $this : $return;
    }

    /** Release transaction state before the guard returns this connection to the pool. */
    public function __destruct()
    {
        if ($this->guard !== null) {
            $this->guard->resource->reset();
        }
    }

    /**
     * Scan keys on a transient client. Start with null and continue until the cursor is zero.
     * Options follow phpredis, including the routing key or address for RedisCluster.
     */
    public function scan(int|string|null &$iterator, mixed ...$options): mixed
    {
        return $this->__call('scan', [&$iterator, ...$options]);
    }

    /** Scan hash fields and values, updating the caller’s cursor by reference. */
    public function hScan(string $key, int|string|null &$iterator, mixed ...$options): mixed
    {
        return $this->__call('hScan', [$key, &$iterator, ...$options]);
    }

    /** Scan set members, updating the caller’s cursor by reference. */
    public function sScan(string $key, int|string|null &$iterator, mixed ...$options): mixed
    {
        return $this->__call('sScan', [$key, &$iterator, ...$options]);
    }

    /** Scan sorted set members and scores, updating the caller’s cursor by reference. */
    public function zScan(string $key, int|string|null &$iterator, mixed ...$options): mixed
    {
        return $this->__call('zScan', [$key, &$iterator, ...$options]);
    }

    /**
     * Create a transient client bound to one dedicated pooled connection.
     *
     * @return static
     */
    public function getTransient(): static
    {
        if ($this->guard !== null) {
            return $this;
        }

        $transient = clone $this;
        $transient->guard = $this->poolManager->guard($this, $this->pool_timeout);
        return $transient;
    }
}
