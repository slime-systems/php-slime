# Write Path: Commands, Events, Processes & `Interactor`

## Contents
1. [Commands, Events & TransitoryEvents](#1-commands-events--transitoryevents)
2. [Process, Closures & RapidException](#2-process-closures--rapidexception)
3. [Running Commands via Interactor & InteractorFactory](#3-running-commands-via-interactor--interactorfactory)
4. [Controller Event Metadata (`InitializesEvents`)](#4-controller-event-metadata-initializesevents)
5. [Custom State Models](#5-custom-state-models)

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
    public mixed $reason = null,
  ) {}

  protected function rules(): array {
    return [
      'reason' => ['nullable', 'string', 'max:255'],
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

* **Keep `state` minimal:** Store only lifecycle flags and aggregate invariants (`placed`, `cancelled`, counters)—not read-model columns.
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
    ?array $state = null,
    private readonly ?Closure $initializeEvent = null,
    private readonly ?Closure $reserveStock = null,
    private readonly ?Closure $generateOrderId = null,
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
    if ($this->state['placed']) {
      throw new RapidException(self::ALREADY_PLACED);
    }

    // 1. Run throwing precondition closures first (may throw RapidException on out-of-stock, etc.)
    $reservation = ($this->reserveStock)($attrs['sku'], $attrs['quantity']);

    // 2. Generate ID only after all checks pass
    $orderId = ($this->generateOrderId)();

    $payload = [
      'id' => $orderId,
      'customer_id' => $attrs['customerId'],
      'sku' => $attrs['sku'],
      'quantity' => $attrs['quantity'],
      'total_cents' => $reservation['total_cents'],
      'express' => $attrs['express'] ?? false,
    ];

    $event = $this->initializeEvent
      ? ($this->initializeEvent)(Placed::class, $payload)
      : Placed::strict($payload);

    $this->apply($event, new OrderReceiptQueued(['order_id' => $orderId]));
  }

  private function cancel(array $attrs): void {
    if (!$this->state['placed']) {
      throw new RapidException(self::NOT_FOUND);
    }
    if ($this->state['cancelled']) {
      throw new RapidException(self::ALREADY_CANCELLED);
    }

    $payload = array_filter(['reason' => $attrs['reason'] ?? null], fn($v) => $v !== null);

    $this->apply(
      $this->initializeEvent
        ? ($this->initializeEvent)(Cancelled::class, $payload)
        : Cancelled::strict($payload),
    );
  }
}
```

> Use `RapidException::fromThrowable($e, self::SOME_ERROR, ...$metadata)` to wrap third-party exceptions with structured metadata, and `$e->is(OrderProcess::ALREADY_PLACED)` when matching.

---

## 3. Running Commands via `Interactor` & `InteractorFactory`

Inject `SlimeSystems\Bridge\Laravel\InteractorFactory`—it is an invokable factory (`__invoke`) that auto-resolves from Laravel's container and resolves `DomainEventDispatcher` lazily only when called (so read-only actions never initialize the bus):

* Inject via `__construct(private readonly InteractorFactory $makeInteractor)` (or method-inject in Artisan `handle()`) and call `($this->makeInteractor)(...)`.

How `Interactor` executes:
* Loads the `State` row (or creates a new one), calls `$loadProcess($record->state ?? [], $record)`, runs your command(s), saves `state`, advances `next_position` & `lock_version`, and dispatches events with `_state_key`, `_position`, and `_is_replay => false`.
* On concurrent updates, reloads and retries up to `maxRetries` (default `100`) before throwing `StaleRecordException` (implements `ConcurrentWriteDetected`).
* If the command throws or produces no `pendingEvents()`, `Interactor` returns `[]` without touching the database or calling a lazy `stateKey` closure.

### Late ID Generation (`once()`)
When creating a new aggregate whose ID comes from `GlobalCount`, `Interactor` evaluates a lazy `stateKey` closure *after* `Process` succeeds with `pendingEvents()`. Using Laravel's `once()` on a helper method lets both `stateKey` and `Process` share the same lazily allocated ID with zero extra boilerplate:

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
    $command = new CancelCommand(/* ... */);

    $events = $this->interactor($orderId)($command);
    // ...
  }

  private function interactor(?int $id = null): Interactor {
    return ($this->makeInteractor)(
      stateKey: $id !== null
        ? ['type' => 'order', 'id' => $id]
        : fn() => ['type' => 'order', 'id' => $this->newOrderId()],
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

### Live Context (`withContext`)
Prefer putting anything projections need into `$event->data` or `$event->metadata` so `EventReplayer` can reproduce it deterministically. `withContext([...])` is useful occasionally for non-serializable live values (including controller callables like `['notify' => $this->notify(...)]`), because `$context` stays in memory for that dispatch—just guard usage in `handleEvent()` (`($context['notify'] ?? null)?->__invoke(...)` or check `!($context['_is_replay'] ?? false)`) since `withContext()` values are not persisted or present during replay.

### Multi-Part `state_id` (Optional)
Default to a single scalar/string `id` (`['type' => 'order', 'id' => $orderId]`). Only encode a multi-part `id` at the application layer when the aggregate genuinely has no single ID (e.g., pairwise edges like `"{$groupId}:{$accountId}"` or periodic billing ledgers like `"{$fundId}:{$date}"`). Pass the encoded string under `'id'` (never as arrays or top-level keys, and keep it within `VARCHAR(255)`):

```php
stateKey: [
  'type' => 'api-charge',
  'id' => "{$fundId}:{$date}",
]
```

### Batch Commands
Pass multiple commands in one atomic optimistic-lock cycle: `$interactor($cmd1, $cmd2)` (or `$interactor([$cmd1, $cmd2])`).

---

## 4. Controller Event Metadata (`InitializesEvents`)

Include `SlimeSystems\Http\Concerns\InitializesEvents` in controllers (or a base controller) and override `eventMetadata()` to attach audit/tracing metadata automatically when `$this->initializeEvent(...)` builds strict events:

```php
use SlimeSystems\Http\Concerns\InitializesEvents;

abstract class ApiController extends Controller {
  use InitializesEvents;

  protected function eventMetadata(string $eventClass, array $data = []): mixed {
    return array_filter([
      'actor_id' => auth()->id(),
      'ip' => request()?->ip(),
    ], fn($v) => $v !== null);
  }
}
```

---

## 5. Custom State Models

Pass `model: YourStateModel::class` to `Interactor` / `InteractorFactory` to store aggregate state in a dedicated table instead of `process_states`:

* Must have `state` (array/JSON/`MessagePackCast`), `next_position`, and `lock_version` columns.
* `Interactor` resolves associative `stateKey` arrays directly as column filters (`firstOrNew($keyAttributes)` and `where($keyAttributes)->where('lock_version', ...)->update(...)`).
* **Limitation:** Default `StoredEvent::persistEvents()` still calls `StoredEvent::resolveStateKey($context['_state_key'])`, which requires `'type'`/`'type_id'` and `'id'`/`'state_id'`. If your custom model's `stateKey` doesn't follow that shape, provide a custom event persistence handler instead of `StoredEvent::persistEvents(...)`.
