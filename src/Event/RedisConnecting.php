<?php

declare(strict_types=1);

namespace Switon\Redis\Event;

use JsonSerializable;
use Switon\Core\SenderAwareInterface;
use Switon\Eventing\Attribute\EventLevel;
use Switon\Eventing\Severity;
use Switon\Redis\Connection;
use Switon\Redis\RedisUri;

/**
 * Event emitted before Redis connection attempts.
 *
 * Log category: `switon.redis.connecting`
 *
 * @see \Switon\Redis\Client
 * @see \Switon\Redis\Connection
 * @see \Switon\Redis\Event\RedisConnected
 */
#[EventLevel(Severity::DEBUG)]
class RedisConnecting implements JsonSerializable, SenderAwareInterface
{
    /**
     * @param string $uri Target Redis URI
     */
    public function __construct(
        public Connection $sender,
        public string $uri,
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
