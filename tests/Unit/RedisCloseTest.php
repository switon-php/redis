<?php

declare(strict_types=1);

namespace Switon\Redis\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Redis;
use Switon\Eventing\EventWrapper;
use Switon\Redis\Connection;
use Switon\Redis\Event\RedisClose;

class RedisCloseTest extends TestCase
{
    public function testCloseEventLogsOnlyTheEndpointAndPreservesTheListenerUri(): void
    {
        $uri = 'redis://user:secret@localhost:6379/2?auth=token&read_timeout=1';
        $event = new RedisClose($this->createStub(Connection::class), $uri, new Redis());

        $this->assertSame(['uri' => 'redis://localhost:6379/2'], (new EventWrapper($event))->jsonSerialize());
        $this->assertSame($uri, $event->uri);
    }
}
