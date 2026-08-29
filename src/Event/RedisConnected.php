<?php

declare(strict_types=1);

namespace Switon\Redis\Event;

use JsonSerializable;
use Redis;
use RedisCluster;
use Switon\Core\SenderAwareInterface;
use Switon\Eventing\Attribute\EventLevel;
use Switon\Eventing\Severity;
use Switon\Redis\Connection;
use Switon\Redis\RedisUri;

/**
 * Event emitted after Redis connections are established.
 *
 * Log category: `switon.redis.connected`
 *
 * @see \Switon\Redis\Client
 * @see \Switon\Redis\Connection
 * @see \Switon\Redis\Event\RedisConnecting
 * @see \Switon\Redis\Event\RedisClose
 */
#[EventLevel(Severity::DEBUG)]
class RedisConnected implements JsonSerializable, SenderAwareInterface
{
    /**
     * @param string $uri Connected Redis URI
     * @param Redis|RedisCluster $redis Native Redis client instance
     */
    public function __construct(
        public Connection $sender,
        public string $uri,
        public Redis|RedisCluster $redis,
    ) {

    }

    public function getSender(): Connection
    {
        return $this->sender;
    }

    /** @return array{uri: string} Endpoint without credentials or query options. */
    public function jsonSerialize(): array
    {
        return ['uri' => RedisUri::endpoint($this->uri)];
    }
}
