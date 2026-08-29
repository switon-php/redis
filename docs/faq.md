# Redis FAQ {#redis-faq}

## Borrowing {#borrowing}

### Why did I get `CallInPoolException`? {#multi-scan-fail}

Start transactions, pipelines, scans and subscriptions on `$redis->getTransient()`.
For `select()`, configure a client for the target database instead. Method names are checked
case-insensitively.

### Why is the pool still busy after `exec()`? {#use-gettransient}

A variable holding the transient client still owns a slot. Release it after the last command.
With a one-slot pool, calling the original client while holding a transient can exhaust the pool.
Use the transient for related commands within the same operation.

### Why does a scan return no keys before it finishes? {#scan-batches}

A batch may have no matches. Check the cursor after every call, including an empty result.
Pass the same variable to the [next scan](README.md#scans).

## Connections {#connection}

### Does `heartbeat=0` disable checks? {#heartbeat-zero}

No. Any positive idle interval can trigger a check on the next eligible call. A failed check
opens a new connection and repeats Sentinel discovery if configured. This is a reuse check,
not a background timer or an automatic retry of failed application commands.

### Why does the database differ from the URI path? {#cluster-db}

The `db` query option wins over a single-node path. A Sentinel path names the master.
Redis Cluster uses database zero.

### Is the URI safe to log? {#uri-logging}

`getUri()` returns the original string. The JSON representations of `RedisConnecting`,
`RedisConnected` and `RedisClose` omit user information and query options. Their public `uri` properties still
contain the original value. See [diagnostics](README.md#diagnostics).
