# Bootstrap: Migrations & Bus Wiring

## Contents
1. [Core Migrations](#1-core-migrations)
2. [Lazy Bus Wiring in AppServiceProvider](#2-lazy-bus-wiring-in-appserviceprovider)
3. [Base Controller Setup (`InitializesEvents`)](#3-base-controller-setup-initializesevents)
4. [Optional: Global Sequence Offset](#4-optional-global-sequence-offset)

---

## 1. Core Migrations

Create migrations using each model's `createBlueprint()` helper:

```php
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Eloquent\EventType;
use SlimeSystems\Eloquent\FieldType;
use SlimeSystems\Eloquent\GlobalCount;
use SlimeSystems\Eloquent\State;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Eloquent\StoredEvent;

Schema::create('state_types', StateType::createBlueprint(...));
Schema::create('event_types', EventType::createBlueprint(...));
Schema::create('field_types', FieldType::createBlueprint(...));
Schema::create('process_states', State::createBlueprint(...));
Schema::create('stored_events', StoredEvent::createBlueprint(...));
Schema::create('global_counts', GlobalCount::createBlueprint(...));
```

* `field_types` enables MessagePack key interning automatically; if omitted, `MessagePackSerializer` falls back to raw string keys.

---

## 2. Lazy Bus Wiring in `AppServiceProvider`

Bind `EventQueue` (projections only — shared with `EventReplayer`) and `DomainEventDispatcher` (live pipeline: projections + `StoredEvent::persistEvents` + optional `EventBusBridge`) as lazy singletons in `AppServiceProvider::register()`:

```php
<?php

namespace App\Providers;

use App\Models\Order;
use Illuminate\Support\ServiceProvider;
use SlimeSystems\Bridge\Laravel\EventBusBridge;
use SlimeSystems\Eloquent\StoredEvent;
use SlimeSystems\Hatsume\DomainEventDispatcher;
use SlimeSystems\Hatsume\EventQueue;

class AppServiceProvider extends ServiceProvider {
  public function register(): void {
    $this->app->singleton(EventQueue::class, function (): EventQueue {
      return new EventQueue(
        Order::handleEvent(...),
        // Add other projection handlers here
      );
    });

    $this->app->singleton(DomainEventDispatcher::class, function ($app): DomainEventDispatcher {
      return new DomainEventDispatcher(
        $app->make(EventQueue::class),
        StoredEvent::persistEvents(...),
        $app->make(EventBusBridge::class), // optional; skips when _is_replay = true
      );
    });
  }
}
```

* Both bindings are lazy—requests that never invoke `InteractorFactory` (to resolve `DomainEventDispatcher`) never construct the bus.
* `SlimeSystems\SlimeServiceProvider` is auto-discovered via Composer and registers `SlimeBlueprint` macros (`binaryUuid`, `fixedBinary`, `bytes`).

---

## 3. Base Controller Setup (`InitializesEvents`)

Include `SlimeSystems\Http\Concerns\InitializesEvents` on your base `Controller` so all controllers inherit `$this->initializeEvent(...)` and can override `eventMetadata()` to attach audit/tracing metadata per controller or app-wide:

```php
<?php

namespace App\Http\Controllers;

use SlimeSystems\Http\Concerns\InitializesEvents;

abstract class Controller {
  use InitializesEvents;

  protected function eventMetadata(string $eventClass, array $data = []): mixed {
    return ['actor_id' => auth()->id()];
  }
}
```

---

## 4. Optional: Global Sequence Offset

If you want new `GlobalCount` sequences to start at a randomized offset (`1..524287`) or a per-sequence offset, configure it in `AppServiceProvider::boot()`:

```php
use SlimeSystems\Eloquent\GlobalCount;

GlobalCount::resolveInitialValueUsing(GlobalCount::randomInitialValue(...));

// Or key-aware:
GlobalCount::resolveInitialValueUsing(fn(string $key): int => match ($key) {
  'invoice' => 10000,
  default => GlobalCount::randomInitialValue(),
});
```

* Call `GlobalCount::resolveInitialValueUsing(null)` in test `afterEach`/`tearDown` if tests modify the global resolver.
