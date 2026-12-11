# Optional: High-Volume Worker Sharding (`QuerySharding`)

> **Skip this for normal apps.** Only use `QuerySharding` when polling huge tables across multiple parallel background workers (`1..1024` shards) without overlapping rows. For standard queues, Laravel's built-in job queues are enough.

## How It Works
`SlimeSystems\Eloquent\Concerns\QuerySharding` assigns a random 31-bit integer (`query_shard_key` by default) to each Eloquent model on instantiation and save. Workers then filter rows deterministically via `WHERE query_shard_key % shardCount = shardNumber`.

## Migration & Model
```php
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Eloquent\Concerns\QuerySharding;
use SlimeSystems\Eloquent\QuerySharding as QueryShardingHelper;

// Migration (or pass `sharding: true` to State::createBlueprint($table, sharding: true)):
Schema::create('render_jobs', function (Blueprint $table): void {
  $table->id();
  $table->string('status');
  QueryShardingHelper::createBlueprint($table); // unsignedInteger('query_shard_key')->default(0)->index()
});

// Model:
class RenderJob extends Model {
  use QuerySharding;

  // Optional: override column name (defaults to 'query_shard_key')
  // protected string $queryShardKeyName = '_qsk';
}
```

## Querying a Shard Slice
Run worker `0..$shardCount - 1` (max `1024` shards):

```php
RenderJob::query()
  ->where('status', 'pending')
  ->queryShard($shardCount, $shardNumber)
  ->chunk(100, fn($jobs) => ...);
```

* Invalid `$shardCount` (`<= 0` or `> 1024`) or `$shardNumber` (`< 0` or `>= $shardCount`) throws `SlimeSystems\Eloquent\Exceptions\InvalidShardException` (extends `RapidException`).
* Use `QueryShardingHelper::calculateShard($key, $shardCount)` in PHP when routing jobs in memory.
