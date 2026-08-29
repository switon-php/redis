<?php

declare(strict_types=1);

namespace Switon\Redis\Connector;

use Redis;
use RedisCluster;
use Switon\Core\MakerInterface;
use Switon\Core\Runtime;
use Switon\Redis\ConnectorInterface;
use Switon\Redis\RedisUri;

/**
 * Connector for `cluster://` Redis Cluster URIs.
 *
 * Parses seed list and creates `RedisCluster` via maker.
 *
 * Guidance: seed hosts default to port `6379` when omitted.
 *
 * @see \Switon\Redis\Connection
 * @see \Switon\Redis\ConnectorInterface
 */
class ClusterConnector implements ConnectorInterface
{
    public function __construct(protected MakerInterface $maker)
    {
    }

    public function supports(string $scheme): bool
    {
        return $scheme === 'cluster';
    }

    public function connect(string $uri): Redis|RedisCluster
    {
        $seeds = [];
        foreach (RedisUri::seeds($uri, 6379) as [$host, $port]) {
            $seeds[] = "$host:$port";
        }

        $query = RedisUri::query($uri);
        $timeout = isset($query['timeout']) ? (int)$query['timeout'] : 1;
        $readTimeout = (float)($query['read_timeout'] ?? 0.0);
        $persistent = Runtime::isCoroutineEnabled() && isset($query['persistent']) && $query['persistent'] !== '0';
        $auth = $query['auth'] ?? null;

        /** @var RedisCluster $cluster */
        $cluster = $this->maker->make(RedisCluster::class, [null, $seeds, $timeout, $readTimeout, $persistent, $auth]);
        return $cluster;
    }
}
