# Read Models: Projections (`handleEvent`) & Replay

## Contents
1. [Idempotent Projections on Eloquent Models](#1-idempotent-projections-on-eloquent-models)
2. [Event Replay (`EventReplayer`)](#2-event-replay-eventreplayer)

---

## 1. Idempotent Projections on Eloquent Models

Keep projection logic directly on the Eloquent Model via static `handleEvent(...)` + `match ($event::class)`—no separate `*Projector` classes, router wrappers, or container bindings needed.

Use `SlimeSystems\Eloquent\Concerns\ModelHelpers` for concurrency-safe writes (`indateRecord` inserts first and updates on unique collision; `upsertRecord` updates first and inserts with retries):

```php
<?php

namespace App\Models;

use App\Business\Order\Cancelled;
use App\Business\Order\Placed;
use Illuminate\Database\Eloquent\Model;
use SlimeSystems\Eloquent\Concerns\ModelHelpers;

class Order extends Model {
  use ModelHelpers;

  public $incrementing = false;
  protected $guarded = [];

  public static function handleEvent(object $event, array $context = []): void {
    match ($event::class) {
      Placed::class => self::handlePlaced($event, $context),
      Cancelled::class => self::handleCancelled($event, $context),
      default => null,
    };
  }

  public static function handlePlaced(Placed $event, array $context = []): void {
    static::indateRecord(
      ['id' => $event->data['id']],
      [
        'customer_id' => $event->data['customer_id'],
        'sku' => $event->data['sku'],
        'quantity' => $event->data['quantity'],
        'total_cents' => $event->data['total_cents'],
        'express' => $event->data['express'],
        'status' => 'placed',
        'placed_at' => $event->occurredAt,
      ],
    );
  }

  public static function handleCancelled(Cancelled $event, array $context = []): void {
    static::where('id', $context['_state_key']['id'])->update([
      'status' => 'cancelled',
      'cancel_reason' => $event->data['reason'] ?? null,
    ]);
  }
}
```

Register `Order::handleEvent(...)` inside `EventQueue` in `AppServiceProvider` (see [setup-and-bus.md](setup-and-bus.md)). Because handlers are static first-class callables, `EventQueue` builds lazily with zero upfront object allocation.

* If a handler uses optional live-only keys passed via `Interactor::withContext([...])`, guard them (`($context['notify'] ?? null)?->__invoke(...)` or check `!($context['_is_replay'] ?? false)`) so replays remain safe.

---

## 2. Event Replay (`EventReplayer`)

Use `SlimeSystems\Eloquent\Replay\EventReplayer` against your `EventQueue` (never `DomainEventDispatcher`, so events aren't re-persisted to `stored_events`):

```php
use SlimeSystems\Eloquent\Replay\EventReplayer;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Hatsume\EventQueue;

$queue = app(EventQueue::class);

// Replay one aggregate (optional fromPosition / toPosition / chunkSize)
EventReplayer::forAggregate(
  stateKey: ['type' => 'order', 'id' => 42],
  handler: $queue,
  fromPosition: 1,
);

// Replay all events chronologically (optionally filtered by StateType ID)
EventReplayer::all(
  handler: $queue,
  typeId: StateType::idFor('order'),
  chunkSize: 500,
);
```

* Every replayed invocation passes `'_is_replay' => true` in `$context` (alongside `_state_key`, `_type_id`, `_state_id`, `_position`, `_occurred_at`).
* `EventBusBridge` skips Laravel event dispatch when `_is_replay` is `true` (unless instantiated with `skipOnReplay: false`).
