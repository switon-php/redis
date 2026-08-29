<?php

declare(strict_types=1);

namespace Switon\Redis;

use Switon\Redis\Exception\InvalidUriFormatException;

use function explode;
use function is_string;
use function ltrim;
use function parse_str;
use function parse_url;
use function preg_match;
use function preg_replace;
use function trim;

/** @internal Shared URI rules for connections and diagnostic output. */
final class RedisUri
{
    /** Keep the path and options, but give parse_url() only one host and port. */
    public static function firstNode(string $uri): string
    {
        return preg_replace('~^((?:cluster|sentinel)://(?:[^/?#]*@)?+[^,/?#]*),[^/?#]*~', '$1', $uri) ?? $uri;
    }

    public static function scheme(string $uri): string
    {
        return parse_url(self::firstNode($uri), PHP_URL_SCHEME) ?: '';
    }

    /** @return array<string|int, string|array<array-key, mixed>> */
    public static function query(string $uri): array
    {
        parse_str(parse_url(self::firstNode($uri), PHP_URL_QUERY) ?: '', $query);
        return $query;
    }

    /**
     * Split the authority before parsing individual hosts. IPv6 brackets remain part of the address.
     *
     * @return list<array{string, int}>
     */
    public static function seeds(string $uri, int $defaultPort): array
    {
        $endpoint = self::endpoint($uri);
        preg_match('~^(cluster|sentinel)://([^/?#]*)~', $endpoint, $parts);
        $seeds = [];
        foreach (explode(',', $parts[2] ?? '') as $seed) {
            $seed = trim($seed);
            if ($seed === '') {
                continue;
            }
            if (!preg_match('~^(\[[^\[\]]+\]|[^:\[\]]+)(?::(\d+))?$~D', $seed, $match)) {
                InvalidUriFormatException::raise('Invalid Redis seed in "{uri}"', ['uri' => $endpoint]);
            }
            $port = isset($match[2]) ? (int)$match[2] : $defaultPort;
            if ($port < 1 || $port > 65535) {
                InvalidUriFormatException::raise('Invalid Redis seed port in "{uri}"', ['uri' => $endpoint]);
            }
            $seeds[] = [$match[1], $port];
        }
        if ($seeds === []) {
            InvalidUriFormatException::raise('Invalid Redis {scheme} URI format: "{uri}"', [
                'scheme' => $parts[1] ?? '', 'uri' => $endpoint,
            ]);
        }
        return $seeds;
    }

    /** Resolve the Sentinel master name from the explicit option or URI path. */
    public static function master(string $uri): string
    {
        $master = self::query($uri)['master'] ?? ltrim(parse_url(self::firstNode($uri), PHP_URL_PATH) ?: '', '/');
        $master = is_string($master) ? trim($master) : '';
        if ($master === '') {
            InvalidUriFormatException::raise(
                'Invalid Redis sentinel URI format: missing master name in "{uri}"',
                ['uri' => self::endpoint($uri)]
            );
        }

        return $master;
    }

    public static function database(string $uri): int
    {
        $scheme = self::scheme($uri);
        if ($scheme === 'cluster') {
            return 0;
        }

        $query = self::query($uri);
        if (isset($query['db'])) {
            return (int)$query['db'];
        }

        if ($scheme === 'sentinel') {
            return 0;
        }

        $path = parse_url($uri, PHP_URL_PATH) ?: '';
        return preg_match('#^/(\d+)$#', $path, $match) ? (int)$match[1] : 0;
    }

    /** Omit user information and query options, including both Redis and Sentinel credentials. */
    public static function endpoint(string $uri): string
    {
        $endpoint = explode('?', $uri, 2)[0];
        return preg_replace('~^([^:]+://)[^/]*@~', '$1', $endpoint) ?? '';
    }
}
