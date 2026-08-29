# Switon Redis Package

[![CI](https://img.shields.io/github/actions/workflow/status/switon-php/redis/ci.yml?branch=main&label=CI)](https://github.com/switon-php/redis/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Use ordinary phpredis calls for independent reads and writes. When several commands must
share a connection, start the chain with `getTransient()`.

## Highlights

- A simple `get()` borrows a pool slot for one call.
- A transaction or pipeline keeps its slot through chained calls, including `exec()`.
- Cursor scans update the caller's iterator by reference across batches.

## Installation

```bash
composer require switon/redis
```

## Quick Start

With a [configured single-node client](docs/README.md#quick-start) injected as
`Switon\Redis\ClientInterface $redis`, compare one read with a batch of two.

```php
$redis->set('demo:city', 'Oslo', 60);
$city = $redis->get('demo:city'); // 'Oslo'

$values = $redis->getTransient()->pipeline()
    ->get('demo:city')
    ->strlen('demo:city')
    ->exec(); // ['Oslo', 4]
```

The chain keeps the connection until the last call returns. If you save the transient client
in a variable, it keeps the slot until you release that reference.

## Documentation

- [Usage guide](docs/README.md) — How do I configure a client, run a transaction or scan keys?
- [Design rationale](docs/design.md) — What keeps the same connection through a chain?
- [FAQ](docs/faq.md) — Why did a command fail or a pool run out of slots?

## License

MIT.
