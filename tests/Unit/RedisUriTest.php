<?php

declare(strict_types=1);

namespace Switon\Redis\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Switon\Redis\Exception\InvalidUriFormatException;
use Switon\Redis\RedisUri;

class RedisUriTest extends TestCase
{
    public function testFirstNodeKeepsOptionsAfterMultipleSeeds(): void
    {
        $uri = 'cluster://user:pass@first:7000,second:7001?auth=one,two&timeout=2';

        $this->assertSame('cluster://user:pass@first:7000?auth=one,two&timeout=2', RedisUri::firstNode($uri));
        $this->assertSame('cluster', RedisUri::scheme($uri));
        $this->assertSame(['auth' => 'one,two', 'timeout' => '2'], RedisUri::query($uri));
        $this->assertSame(0, RedisUri::database($uri));
    }

    public function testSentinelMasterPathIsNotADatabase(): void
    {
        $uri = 'sentinel://user:pass@first:26379,second:26380/main?db=3';

        $this->assertSame('sentinel://first:26379,second:26380/main', RedisUri::endpoint($uri));
        $this->assertSame(3, RedisUri::database($uri));
        $this->assertSame('sentinel://user:pass@first:26379/main?db=3', RedisUri::firstNode($uri));
    }

    public function testFirstNodeKeepsCommasInUserInfoAndQuery(): void
    {
        $uri = 'sentinel://user:p,ass@[::1]:26380,second/main?master=other&auth=one,two';
        $this->assertSame('sentinel://user:p,ass@[::1]:26380/main?master=other&auth=one,two', RedisUri::firstNode($uri));
        $this->assertSame('other', RedisUri::master($uri));
        $this->assertSame([['[::1]', 26380], ['second', 26379]], RedisUri::seeds($uri, 26379));
    }

    public function testSingleSeedKeepsCommasInUserInfo(): void
    {
        $uri = 'sentinel://user:p,ass@[::1]/main?db=3';
        $this->assertSame($uri, RedisUri::firstNode($uri));
        $this->assertSame('main', RedisUri::master($uri));
        $this->assertSame([['[::1]', 26379]], RedisUri::seeds($uri, 26379));
    }

    public function testMalformedIpv6SeedFailsWithoutExposingCredentials(): void
    {
        $this->expectException(InvalidUriFormatException::class);
        $this->expectExceptionMessage('Invalid Redis seed in "cluster://[::1,second"');
        RedisUri::seeds('cluster://user:pass@[::1,second?auth=secret', 6379);
    }

    public function testSeedPortMustFitTheTcpRange(): void
    {
        $this->expectException(InvalidUriFormatException::class);
        RedisUri::seeds('sentinel://[::1]:65536/main', 26379);
    }

    public function testQueryDatabaseOverridesPath(): void
    {
        $uri = 'rediss://user:pass@cache.example:6380/2?db=5&auth=secret';

        $this->assertSame(5, RedisUri::database($uri));
        $this->assertSame(2, RedisUri::database('redis://cache.example:6380/2'));
        $this->assertSame(0, RedisUri::database('redis://cache.example:6380/not-a-number'));
        $this->assertSame('rediss://cache.example:6380/2', RedisUri::endpoint($uri));
    }
}
