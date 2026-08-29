<?php

declare(strict_types=1);

namespace Switon\Redis\Tests\Unit;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Switon\Core\ClockInterface;
use Switon\Core\ConsoleInterface;
use Switon\Di\NamedLookupInterface;
use Switon\Redis\ClientInterface;
use Switon\Redis\Command\RedisCommand;
use Switon\Redis\Exception\ConnectionException;
use RuntimeException;
use Throwable;
use stdClass;

use function json_decode;

#[AllowMockObjectsWithoutExpectations]
class RedisCommandTest extends TestCase
{
    protected RedisCommand $command;
    protected ConsoleInterface&MockObject $console;
    protected NamedLookupInterface&MockObject $namedLookup;
    protected FakeRedisClient $redis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->command = new RedisCommandProbe();
        $this->console = $this->createMock(ConsoleInterface::class);
        $this->namedLookup = $this->createMock(NamedLookupInterface::class);
        $this->redis = new FakeRedisClient();

        $clock = $this->createStub(ClockInterface::class);
        $clock->method('microtime')->willReturn(1_000.0);
        $clock->method('elapsed')->willReturn(0.001);

        $this->command->setClock($clock);
        $this->command->setConsole($this->console);
        $this->command->setNamedLookup($this->namedLookup);
        $this->command->setRedis($this->redis);
    }

    public function testPingActionWritesOkWhenDefaultConnectionRespondsPong(): void
    {
        $this->redis->pingResponse = 'PONG';
        $this->console->expects($this->once())
            ->method('writeLn')
            ->with('OK');

        $code = $this->command->pingAction();

        $this->assertSame(0, $code);
    }

    public function testTlsServerKeepsTheSchemeAndHidesCredentials(): void
    {
        $this->redis->uri = 'rediss://user:secret@cache.example:6380/2?db=5&auth=secret';
        $lines = [];
        $this->console->method('writeLn')->willReturnCallback(static function (string $line = '') use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(0, $this->command->serverAction());
        $this->assertSame('rediss://cache.example:6380/5', $lines[0]);
        $this->assertStringNotContainsString('secret', implode("
", $lines));
    }

    public function testSentinelInfoUsesTheResolvedMasterForTheAddressAndMetrics(): void
    {
        $client = new FakeSentinelClient();
        $this->command->setRedis($client);
        $result = null;
        $this->console->expects($this->once())->method('writeLn')
            ->willReturnCallback(static function (string $line) use (&$result): void {
                $result = json_decode($line, true);
            });

        $this->assertSame(0, $this->command->infoAction());
        $this->assertSame('sentinel-master', $result['scope']);
        $this->assertSame('orders', $result['master']);
        $this->assertSame(['::1', 6381, 4], [$result['host'], $result['port'], $result['database']]);
        $this->assertSame(17, $result['keys']);
        $this->assertSame('7.4.0', $result['version']);
        $this->assertArrayNotHasKey('uri', $result);
        $this->assertSame([], $client->calls);
        $this->assertEqualsCanonicalizing(['ping', 'info', 'dbsize', 'getHost', 'getPort'], $client->transient->calls);
    }

    public function testSentinelServerSeparatesConfiguredSeedsFromTheSelectedMaster(): void
    {
        $client = new FakeSentinelClient();
        $this->command->setRedis($client);
        $lines = [];
        $this->console->method('writeLn')->willReturnCallback(static function (string $line = '') use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(0, $this->command->serverAction());
        $this->assertSame('sentinel://first:26379,second/main', $lines[0]);
        $this->assertSame('Master: orders ([::1]:6381)', $lines[1]);
        $this->assertStringNotContainsString('secret', implode("
", $lines));
        $this->assertSame([], $client->calls);
        $this->assertEqualsCanonicalizing(['info', 'getHost', 'getPort'], $client->transient->calls);
    }

    public function testClusterIpv6DisplayLeavesTheRoutingAddressUnchanged(): void
    {
        $cluster = new FakeRedisClusterClient();
        $cluster->primaries = [['::1', 7001]];
        $this->command->setRedis($cluster);
        $lines = [];
        $this->console->method('writeLn')->willReturnCallback(static function (string $line = '') use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(0, $this->command->pingAction());
        $this->assertSame('OK (cluster primary [::1]:7001)', $lines[0]);
        $this->assertSame(0, $this->command->serverAction());
        $this->assertSame('cluster://[::1]:7001', $lines[1]);
        $this->assertSame([['_masters'], ['info', ['::1', 7001]]], $cluster->transient->calls);
    }

    public function testClusterPingIdentifiesThePrimaryItChecked(): void
    {
        $cluster = new FakeRedisClusterClient();
        $this->command->setRedis($cluster);
        $this->console->expects($this->once())->method('writeLn')->with('OK (cluster primary 10.0.0.8:7001)');

        $this->assertSame(0, $this->command->pingAction());
        $this->assertSame([['_masters'], ['ping', ['10.0.0.8', 7001]]], $cluster->transient->calls);
    }

    public function testClusterInfoReportsOnePrimaryAndUsesItsAddressForEveryMetric(): void
    {
        $cluster = new FakeRedisClusterClient();
        $this->command->setRedis($cluster);
        $result = null;
        $this->console->expects($this->once())->method('writeLn')
            ->willReturnCallback(static function (string $line) use (&$result): void {
                $result = json_decode($line, true);
            });

        $this->assertSame(0, $this->command->infoAction());
        $node = ['10.0.0.8', 7001];
        $this->assertSame([['_masters'], ['ping', $node], ['info', $node, 'server'], ['dbsize', $node]], $cluster->transient->calls);
        $this->assertSame('cluster-primary', $result['scope']);
        $this->assertSame($node, [$result['host'], $result['port']]);
        $this->assertSame(0, $result['database']);
        $this->assertSame('7.4.0', $result['version']);
        $this->assertSame(12, $result['keys']);
        $this->assertArrayNotHasKey('uri', $result);
    }

    public function testClusterServerRoutesTheSectionAndDisplaysThePrimary(): void
    {
        $cluster = new FakeRedisClusterClient();
        $this->command->setRedis($cluster);
        $lines = [];
        $this->console->method('writeLn')->willReturnCallback(static function (string $line = '') use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(0, $this->command->serverAction('', 'memory'));
        $this->assertSame('cluster://10.0.0.8:7001', $lines[0]);
        $this->assertSame('Scope: cluster-primary', $lines[1]);
        $this->assertSame([['_masters'], ['info', ['10.0.0.8', 7001], 'memory']], $cluster->transient->calls);
    }

    public function testClusterPingFailsWhenNoPrimaryIsAvailable(): void
    {
        $cluster = new FakeRedisClusterClient();
        $cluster->primaries = [];
        $this->command->setRedis($cluster);
        $this->console->expects($this->once())->method('error')
            ->with('Ping failed: {message}', ['message' => 'Redis Cluster reported no primary nodes'], 1)
            ->willReturn(1);

        $this->assertSame(1, $this->command->pingAction());
        $this->assertSame([['_masters']], $cluster->transient->calls);
    }

    public function testPingActionReturnsErrorWhenNamedConnectionReturnsUnexpectedResponse(): void
    {
        $named = new FakeRedisClient();
        $named->pingResponse = 'NOPE';

        $this->namedLookup->expects($this->once())
            ->method('by')
            ->with(ClientInterface::class, 'cache')
            ->willReturn($named);

        $this->console->expects($this->once())
            ->method('error')
            ->with('Ping failed: unexpected response', [], 1)
            ->willReturn(1);

        $code = $this->command->pingAction('cache');

        $this->assertSame(1, $code);
    }

    public function testPingActionReturnsErrorWhenDefaultConnectionThrowsConnectionException(): void
    {
        $this->redis->pingThrowable = new RuntimeException('Redis connection failed for test');

        $this->console->expects($this->once())
            ->method('error')
            ->with(
                'Ping failed: {message}',
                ['message' => 'Redis connection failed for test'],
                1
            )
            ->willReturn(1);

        $code = $this->command->pingAction();

        $this->assertSame(1, $code);
    }

    public function testInfoActionOutputsJsonWithParsedUriAndMetrics(): void
    {
        $this->redis->pingResponse = true;
        $this->redis->uri = 'redis://user:pass@127.0.0.1:6380/2?db=5&auth=secret';
        $this->redis->infoResponse = ['redis_version' => '7.2.5'];
        $this->redis->dbsizeResponse = 33;

        $captured = null;
        $this->console->expects($this->once())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line) use (&$captured): void {
                $captured = json_decode($line, true);
            });

        $code = $this->command->infoAction('', true, true);

        $this->assertSame(0, $code);
        $this->assertSame('default', $captured['connection']);
        $this->assertSame('Connected', $captured['status']);
        $this->assertSame('127.0.0.1', $captured['host']);
        $this->assertSame(6380, $captured['port']);
        $this->assertSame(5, $captured['database']);
        $this->assertSame('7.2.5', $captured['version']);
        $this->assertSame(33, $captured['keys']);
        $this->assertSame($this->redis->uri, $captured['uri']);
        $this->assertArrayHasKey('latency_ms', $captured);
    }

    public function testInfoActionOutputsJsonErrorWhenNamedConnectionResolutionFails(): void
    {
        $this->namedLookup->expects($this->once())
            ->method('by')
            ->with(ClientInterface::class, 'secondary')
            ->willThrowException(new RuntimeException('connection missing'));

        $captured = null;
        $this->console->expects($this->once())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line) use (&$captured): void {
                $captured = json_decode($line, true);
            });

        $code = $this->command->infoAction('secondary', false, true);

        $this->assertSame(1, $code);
        $this->assertSame('connection missing', $captured['error']);
        $this->assertSame('secondary', $captured['connection']);
    }

    public function testInfoActionReturnsConsoleErrorWhenJsonIsFalseAndConnectionLookupFails(): void
    {
        $this->namedLookup->expects($this->once())
            ->method('by')
            ->with(ClientInterface::class, 'secondary')
            ->willThrowException(ConnectionException::of('lookup failed'));

        $this->console->expects($this->once())
            ->method('error')
            ->with('Info failed: {message}', ['message' => 'lookup failed'], 1)
            ->willReturn(1);

        $code = $this->command->infoAction('secondary', false, false);

        $this->assertSame(1, $code);
    }

    public function testInfoActionUsesConsoleTableWhenJsonIsFalse(): void
    {
        $this->redis->pingResponse = 'PONG';
        $this->redis->uri = 'redis://127.0.0.1:6379/1';
        $this->redis->infoResponse = ['redis_version' => '7.0.0'];
        $this->redis->dbsizeResponse = 10;

        $this->console->expects($this->once())
            ->method('table')
            ->with(
                ['connection', 'status', 'latency', 'host', 'port', 'database', 'version', 'keys'],
                $this->callback(static function (array $rows): bool {
                    return isset($rows[0]) && $rows[0][0] === 'default' && $rows[0][1] === 'Connected';
                }),
                8
            );

        $code = $this->command->infoAction('', false, false);

        $this->assertSame(0, $code);
    }

    public function testServerActionWritesNoInformationWhenRedisInfoReturnsFalse(): void
    {
        $this->redis->uri = 'redis://127.0.0.1:6379/0';
        $this->redis->infoResponse = false;

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('', '');

        $this->assertSame(0, $code);
        $this->assertSame('redis://127.0.0.1:6379/0', $lines[0] ?? null);
        $this->assertContains('No information available (Redis returned false).', $lines);
    }

    public function testServerActionWritesNoInformationWhenRedisInfoReturnsNull(): void
    {
        $this->redis->uri = 'redis://127.0.0.1:6379/0';
        $this->redis->infoResponse = null;

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('', '');

        $this->assertSame(0, $code);
        $this->assertSame('redis://127.0.0.1:6379/0', $lines[0] ?? null);
        $this->assertContains('No information available (Redis returned null).', $lines);
    }

    public function testServerActionWritesNoInformationWhenRedisInfoReturnsEmptyString(): void
    {
        $this->redis->uri = 'redis://127.0.0.1:6379/0';
        $this->redis->infoResponse = '';

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('', '');

        $this->assertSame(0, $code);
        $this->assertSame('redis://127.0.0.1:6379/0', $lines[0] ?? null);
        $this->assertContains('No information available (Redis returned empty string).', $lines);
    }

    public function testServerActionReturnsErrorWhenRedisInfoReturnsUnexpectedType(): void
    {
        $this->redis->uri = 'redis://127.0.0.1:6379/0';
        $this->redis->infoResponse = new stdClass();

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('', '');

        $this->assertSame(1, $code);
        $this->assertSame('redis://127.0.0.1:6379/0', $lines[0] ?? null);
        $this->assertTrue(
            (bool)array_filter($lines, static fn (string $l): bool => str_contains($l, 'Unexpected response type')),
            'should print unexpected type line'
        );
    }

    public function testServerActionReturnsErrorWhenInfoThrowsThrowable(): void
    {
        $this->redis->infoThrowable = new RuntimeException('boom');

        $this->console->expects($this->once())
            ->method('error')
            ->with('Exception in info(): {message}', ['message' => 'boom'])
            ->willReturn(1);

        $code = $this->command->serverAction('', '');

        $this->assertSame(1, $code);
    }

    public function testServerActionParsesPlainTextInfoStringAndPrintsSectionHeader(): void
    {
        $this->redis->uri = 'redis://127.0.0.1:6379/0';
        $this->redis->infoResponse = "# Server\r\nredis_version:7.2.0\r\nuptime_in_seconds:12\r\n";

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('', '');

        $this->assertSame(0, $code);
        $this->assertTrue(in_array('# Server', $lines, true), 'should print section header');
        $this->assertTrue(
            (bool)array_filter($lines, static fn (string $l): bool => str_contains($l, 'redis version: 7.2.0')),
            'should print parsed key/value line'
        );
    }

    public function testServerActionPrintsNamedConnectionAndSectionHeader(): void
    {
        $named = new FakeRedisClient();
        $named->uri = 'redis://127.0.0.1:6381/3';
        $named->infoResponse = ['# Clients' => '', 'connected_clients' => 12];

        $this->namedLookup->expects($this->once())
            ->method('by')
            ->with(ClientInterface::class, 'cache')
            ->willReturn($named);

        $lines = [];
        $this->console->expects($this->atLeastOnce())
            ->method('writeLn')
            ->willReturnCallback(static function (string $line = '') use (&$lines): void {
                $lines[] = $line;
            });
        $this->console->method('colorize')->willReturnCallback(static fn (string $text) => $text);

        $code = $this->command->serverAction('cache', 'clients');

        $this->assertSame(0, $code);
        $this->assertContains('redis://127.0.0.1:6381/3', $lines);
        $this->assertContains('Connection: cache', $lines);
        $this->assertContains('Redis Clients Information:', $lines);
    }

    public function testFormatKeyReplacesUnderscoresWithSpaces(): void
    {
        $this->assertSame('connected clients', $this->command->formatKeyForTest('connected_clients'));
    }

    public function testFormatValueFormatsBoolAndNumbers(): void
    {
        $this->console->method('colorize')->willReturnCallback(static function (string $text, int $options = 0): string {
            return $text;
        });

        $this->assertSame('yes', $this->command->formatValueForTest(true));
        $this->assertSame('no', $this->command->formatValueForTest(false));
        $this->assertSame('1,234', $this->command->formatValueForTest(1234));
        $this->assertSame('1,235', $this->command->formatValueForTest(1234.56));
        $this->assertSame('hello', $this->command->formatValueForTest('hello'));
    }

    public function testIsImportantMetricMatchesKnownKeys(): void
    {
        $this->assertTrue($this->command->isImportantMetricForTest('redis_version'));
        $this->assertFalse($this->command->isImportantMetricForTest('random_key'));
    }

}

class RedisCommandProbe extends RedisCommand
{
    public function formatKeyForTest(string $key): string
    {
        return $this->formatKey($key);
    }

    public function formatValueForTest(mixed $value): string
    {
        return $this->formatValue($value);
    }

    public function isImportantMetricForTest(string $key): bool
    {
        return $this->isImportantMetric($key);
    }

    public function setClock(ClockInterface $clock): void
    {
        $this->clock = $clock;
    }

    public function setConsole(ConsoleInterface $console): void
    {
        $this->console = $console;
    }

    public function setNamedLookup(NamedLookupInterface $namedLookup): void
    {
        $this->namedLookup = $namedLookup;
    }

    public function setRedis(ClientInterface $redis): void
    {
        $this->redis = $redis;
    }
}

class FakeRedisClient implements ClientInterface
{
    public mixed $pingResponse = 'PONG';
    public ?Throwable $pingThrowable = null;

    public mixed $infoResponse = ['redis_version' => 'unknown'];

    public int $dbsizeResponse = 0;

    public ?string $uri = null;

    public ?Throwable $infoThrowable = null;

    public function getUri(): ?string
    {
        return $this->uri;
    }

    public function ping(): mixed
    {
        if ($this->pingThrowable instanceof Throwable) {
            throw $this->pingThrowable;
        }
        return $this->pingResponse;
    }

    public function info(?string $section = null): mixed
    {
        if ($this->infoThrowable instanceof Throwable) {
            throw $this->infoThrowable;
        }
        return $this->infoResponse;
    }

    public function dbsize(): int
    {
        return $this->dbsizeResponse;
    }

    public function getTransient(): static
    {
        return $this;
    }
}

class FakeRedisClusterClient implements ClientInterface
{
    public array $primaries = [['10.0.0.8', 7001], ['10.0.0.9', 7002]];
    public array $calls = [];
    public ?self $transient = null;

    public function getUri(): string
    {
        return 'cluster://seed:7000,backup?auth=secret';
    }

    public function getTransient(): static
    {
        return $this->transient = clone $this;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $this->calls[] = [$method, ...$arguments];

        return match ($method) {
            '_masters' => $this->primaries,
            'ping' => true,
            'info' => ['redis_version' => '7.4.0'],
            'dbsize' => 12,
        };
    }
}

class FakeSentinelClient implements ClientInterface
{
    public array $calls = [];
    public ?self $transient = null;

    public function getUri(): string
    {
        return 'sentinel://user:secret@first:26379,second/main?master=orders&db=4&auth=secret&sentinel_auth=secret';
    }

    public function getTransient(): static
    {
        return $this->transient = clone $this;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $this->calls[] = $method;

        return match ($method) {
            'getHost' => '::1',
            'getPort' => 6381,
            'ping' => true,
            'info' => ['redis_version' => '7.4.0'],
            'dbsize' => 17,
        };
    }
}
