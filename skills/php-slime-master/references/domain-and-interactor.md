# Write Path: Commands, Events, Processes & `Interactor`

## Contents
1. [Commands, Events & TransitoryEvents](#1-commands-events--transitoryevents)
2. [Process, Closures & RapidException](#2-process-closures--rapidexception)
3. [Running Commands via Interactor & InteractorFactory](#3-running-commands-via-interactor--interactorfactory)

---

## 1. Commands, Events & `TransitoryEvent`s

Follow PSR-4 (`one class per file`) under `app/Business/<Domain>/` (`namespace App\Business\<Domain>;`):

```text
app/Business/Order/
├── PlaceCommand.php          # App\Business\Order\PlaceCommand
├── CancelCommand.php         # App\Business\Order\CancelCommand
├── Placed.php                # App\Business\Order\Placed
├── Cancelled.php             # App\Business\Order\Cancelled
├── OrderReceiptQueued.php    # App\Business\Order\OrderReceiptQueued
└── OrderProcess.php          # App\Business\Order\OrderProcess
```

* Keeping Commands, Events, and `<Domain>Process` in the same `App\Business\<Domain>` namespace avoids `use` imports inside `OrderProcess`, and naming it `<Domain>Process` avoids `Process` collisions in controllers. (Only split into `Commands/` and `Events/` subfolders if a domain grows huge.)

### Commands (`SlimeSystems\Hatsume\Command`)
* Always implement `ArrayAccess` on the command class.
* Always return **arrays of rules** from `rules()` (never `'required|string'` pipe strings).
* Empty strings (`''`) are normalized to `null` before validation; validated values are auto-cast for `boolean`/`bool`, `integer`/`int`/`digits`/`digits_between`, `numeric`/`decimal`, and `string` rules.
* Failures throw `SlimeSystems\Hatsume\ValidationException` (extends Laravel's `ValidationException`).

```php
<?php
// app/Business/Order/PlaceCommand.php

namespace App\Business\Order;

use ArrayAccess;
use SlimeSystems\Hatsume\Command;

class PlaceCommand implements ArrayAccess {
  use Command;

  public function __construct(
    public mixed $customerId = null,
    public mixed $sku = null,
    public mixed $quantity = null,
    public mixed $express = null,
  ) {}

  protected function rules(): array {
    return [
      'customerId' => ['required', 'integer', 'min:1'],
      'sku' => ['required', 'string', 'max:64'],
      'quantity' => ['required', 'integer', 'min:1', 'max:100'],
      'express' => ['nullable', 'boolean'],
    ];
  }
}
```

```php
<?php
// app/Business/Order/CancelCommand.php

namespace App\Business\Order;

use ArrayAccess;
use SlimeSystems\Hatsume\Command;

class CancelCommand implements ArrayAccess {
  use Command;

  public function __construct(
    public mixed $orderId = null,
    public mixed $reason = null,
  ) {}

  protected function rules(): array {
    return [
      'orderId' => ['required', 'integer', 'min:1'],
      'reason' => ['required', 'string', 'max:255'],
    ];
  }
}
```

### Events (`SlimeSystems\Hatsume\Event` & `TransitoryEvent`)
* `Event` provides `public readonly array $data`, `public readonly mixed $metadata`, and `public readonly Carbon $occurredAt`.
* Instantiate via `EventClass::strict(data: ..., metadata: ..., occurredAt: ...)` when you want `protected static function rules(): array` enforced, or `new EventClass($data, $metadata, $occurredAt)` directly.
* Implement `TransitoryEvent` for ephemeral events (e.g., sending a receipt email) that should trigger handlers/listeners but **not** be saved in `stored_events`.

```php
<?php
// app/Business/Order/Placed.php

namespace App\Business\Order;

use SlimeSystems\Hatsume\Event;

class Placed {
  use Event;

  protected static function rules(): array {
    return [
      'id' => ['required', 'integer'],
      'customer_id' => ['required', 'integer'],
      'sku' => ['required', 'string', 'max:64'],
      'quantity' => ['required', 'integer'],
      'total_cents' => ['required', 'integer'],
      'express' => ['required', 'boolean'],
    ];
  }
}
```

```php
<?php
// app/Business/Order/Cancelled.php

namespace App\Business\Order;

use SlimeSystems\Hatsume\Event;

class Cancelled {
  use Event;
}
```

```php
<?php
// app/Business/Order/OrderReceiptQueued.php

namespace App\Business\Order;

use SlimeSystems\Hatsume\Event;
use SlimeSystems\Hatsume\TransitoryEvent;

class OrderReceiptQueued implements TransitoryEvent {
  use Event;
}
```

---

## 2. Process, Closures & `RapidException`

* **Processes turn commands into events:** Only store the minimum variables needed for internal decisions on future commands (e.g., `placed`, `cancelled`, counters, seen IDs). Never store full entity or display fields in `$state`—rich data belongs in the emitted Events (and flows to read-model projections).
* **Define domain failure codes with `__CLASS__`:** Throw `RapidException` instead of creating one PSR-4 exception file per error case.
* **Let injected closures throw to enforce preconditions:** Pass external checks/side-effects (inventory checks, pricing lookup, uniqueness, payment holds) as `Closure`s. Let them throw `RapidException` directly on failure and return normalized data on success.
* **Run throwing checks *before* late ID generation:** Call `$generateId()` last, only after every guard and throwing closure has succeeded—so failed commands never burn sequence numbers.
* **Zero-event commands are valid:** If a command validates preconditions against `$this->state` and returns without calling `$this->apply(...)`, `Interactor` skips persistence and returns `[]`.

```php
<?php
// app/Business/Order/OrderProcess.php

namespace App\Business\Order;

use Closure;
use SlimeSystems\Exceptions\RapidException;
use SlimeSystems\Hatsume\ProcessHelper;
use SlimeSystems\Hatsume\UnknownCommand;

class OrderProcess {
  use ProcessHelper;

  public const string ALREADY_PLACED = __CLASS__ . '::ALREADY_PLACED';
  public const string NOT_FOUND = __CLASS__ . '::NOT_FOUND';
  public const string ALREADY_CANCELLED = __CLASS__ . '::ALREADY_CANCELLED';

  public function __construct(
    ?array $state,
    private readonly Closure $initializeEvent,
    private readonly Closure $reserveStock,
    private readonly Closure $generateOrderId,
  ) {
    $this->state = $this->mergeState([
      'placed' => false,
      'cancelled' => false,
    ], $state);
  }

  public function __invoke(object $command): void {
    match ($command::class) {
      PlaceCommand::class => $this->place($command->validatedAttributes()),
      CancelCommand::class => $this->cancel($command->validatedAttributes()),
      default => throw new UnknownCommand($command),
    };
  }

  protected function registerEventHandlers(): void {
    $this->on(Placed::class, function (): void {
      $this->state['placed'] = true;
    });

    $this->on(Cancelled::class, function (): void {
      $this->state['cancelled'] = true;
    });
  }

  private function place(array $attrs): void {
    if ($this->state['placed'])
      throw new RapidException(self::ALREADY_PLACED);

    // Run throwing precondition closures first (may throw RapidException on out-of-stock, etc.)
    $reservation = ($this->reserveStock)($attrs['sku'], $attrs['quantity']);

    // Generate ID only after all checks pass
    $orderId = ($this->generateOrderId)();

    $this->apply(
      ($this->initializeEvent)(Placed::class, [
        'id' => $orderId,
        'customer_id' => $attrs['customerId'],
        'sku' => $attrs['sku'],
        'quantity' => $attrs['quantity'],
        'total_cents' => $reservation['total_cents'],
        'express' => $attrs['express'] ?? false,
      ]),
      ($this->initializeEvent)(OrderReceiptQueued::class, [
        'order_id' => $orderId,
      ]),
    );
  }

  private function cancel(array $attrs): void {
    if (!$this->state['placed'])
      throw new RapidException(self::NOT_FOUND);

    if ($this->state['cancelled'])
      throw new RapidException(self::ALREADY_CANCELLED);

    $this->apply(($this->initializeEvent)(Cancelled::class, [
      'id' => $attrs['orderId'],
      'reason' => $attrs['reason'],
    ]));
  }
}
```

> Use `RapidException::fromThrowable($e, self::SOME_ERROR, ...$metadata)` to wrap third-party exceptions with structured metadata, and `$e->is(OrderProcess::ALREADY_PLACED)` when matching.

---

## 3. Running Commands via `Interactor` & `InteractorFactory`

Inject `SlimeSystems\Bridge\Laravel\InteractorFactory` via `__construct(private readonly InteractorFactory $makeInteractor)` (or method-inject in Artisan `handle()`) and call `($this->makeInteractor)(...)`—inject `InteractorFactory` rather than `DomainEventDispatcher` directly so read-only actions never initialize the event bus.

Concurrent updates are retried automatically (`maxRetries: 100` by default) before throwing `StaleRecordException`.

### Late ID Generation (`once()`)
When creating a new aggregate whose ID comes from `GlobalCount`, pass a `Closure` for `id:`—`Interactor` evaluates it only *after* `Process` succeeds with `pendingEvents()`. Using Laravel's `once()` on a helper method lets both `Interactor` and `Process` share the same lazily allocated ID:

```php
use App\Business\Order\CancelCommand;
use App\Business\Order\OrderProcess;
use App\Business\Order\PlaceCommand;
use SlimeSystems\Bridge\Laravel\InteractorFactory;
use SlimeSystems\Eloquent\GlobalCount;
use SlimeSystems\Eloquent\Interactor;

class OrderController extends Controller {
  public function __construct(
    private readonly InteractorFactory $makeInteractor,
  ) {}

  public function store(/* ... */) {
    $command = new PlaceCommand(/* ... */);

    $events = $this->interactor()($command);
    // ...
  }

  public function cancel(int $orderId /* ... */) {
    $command = new CancelCommand(orderId: $orderId /* ... */);

    $events = $this->interactor($orderId)($command);
    // ...
  }

  private function interactor(?int $id = null): Interactor {
    return ($this->makeInteractor)(
      type: 'order',
      id: $id ?? $this->newOrderId(...),
      loadProcess: fn(array $state) => new OrderProcess(
        state: $state,
        initializeEvent: $this->initializeEvent(...),
        reserveStock: $this->reserveStock(...),
        generateOrderId: $this->newOrderId(...),
      ),
    )->withContext(['actor_id' => auth()->id()]);
  }

  private function newOrderId(): int {
    return once(fn() => GlobalCount::nextValue('order'));
  }
}
```

> `once()` caches per controller/object instance—ideal for HTTP controllers handling one aggregate per request. In batch jobs or loops that create multiple aggregates on the same instance, instantiate per item or use a local memoized closure instead. For a global singleton aggregate, pass an explicit fixed string like `id: 'default'` (never `null`).

### Live Context (`withContext`)
Prefer putting anything projections need into `$event->data` or `$event->metadata` so `EventReplayer` can reproduce it deterministically. `withContext([...])` is useful occasionally for non-serializable live values (including controller callables like `['notify' => $this->notify(...)]`), because `$context` stays in memory for that dispatch—just guard usage in `handleEvent()` (`($context['notify'] ?? null)?->__invoke(...)` or check `!($context['_is_replay'] ?? false)`) since `withContext()` values are not persisted or present during replay.

### Multi-Part `state_id` (Optional)
Default to a single scalar/string `id` (`type: 'order', id: $orderId`). Only encode a multi-part `id` at the application layer when the aggregate genuinely has no single ID (e.g., pairwise edges like `"{$groupId}:{$accountId}"` or periodic billing ledgers like `"{$fundId}:{$date}"`), keeping it within `VARCHAR(255)`:

```php
type: 'api-charge',
id: "{$fundId}:{$date}",
```

### Batch Commands
Pass multiple commands in one atomic optimistic-lock cycle: `$interactor($cmd1, $cmd2)` (or `$interactor([$cmd1, $cmd2])`).
