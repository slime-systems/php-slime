---
name: php-slime-master
description: Practical guide for implementing CQRS, Event Sourcing, domain processes, projections, sharded queries, atomic sequences, binary casts, and PASETO/JWT/Firebase tokens in Laravel using the `slime-systems/php-slime` (`SlimeSystems\*`) library. Use whenever the user works with `php-slime`, `SlimeSystems`, `Hatsume` (`Command`, `Event`, `TransitoryEvent`, `ProcessHelper`, `EventDispatcher`, `DomainEventDispatcher`, `EventQueue`), `Interactor`, `InteractorFactory`, `StoredEvent`, `EventReplayer`, `GlobalCount`, `QuerySharding`, `RapidException`, `ModelHelpers`, `BinaryHex`, `MessagePackCast`, `OpaqueToken`, `ContinuationToken`, `ApiTokenVerifier`, `FirebaseVerifier`, `HandlesApiResponse`, or wants to add event-sourced domain workflows, optimistic-locking aggregates, or cursor/API token auth in a Laravel app—even if they don't explicitly mention `php-slime` by name when working in a project that depends on it.
---

# `php-slime` for Laravel

Implement CQRS, event-sourced aggregates, projections, and token auth in Laravel using `slime-systems/php-slime` (`SlimeSystems\*`).

## Philosophy (Read First)

* **Consenting adults:** `php-slime` trusts internal callers—processes, dispatchers, and helpers omit defensive boilerplate around internal inputs so errors surface directly. Still validate untrusted user/API input at `Command` and token boundaries.
* **Keyword-style options:** Optional config on classes like `Interactor` and `State::createBlueprint()` uses named camelCase arguments (e.g., `maxRetries: 5`, `sharding: true`). Always pass options by exact name.
* **Lean domain exceptions (`RapidException`):** Define domain error codes as constants using `__CLASS__ . '::CODE'` on your Process class (or trait) and throw `RapidException` instead of creating dozens of PSR-4 exception classes.

## Task Index (Progressive Disclosure)

Pick what you are building and read the matching reference before writing code:

* **One-time project bootstrap** (migrations, lazy `EventQueue`/`DomainEventDispatcher`/`EventBusBridge` wiring in `AppServiceProvider`, base controller `InitializesEvents`, global `GlobalCount` offset): read [references/setup-and-bus.md](references/setup-and-bus.md).
* **Domain & controller** (`App\Business` commands/events/`TransitoryEvent`, `ProcessHelper`, `RapidException`, `InteractorFactory`, `once()` late IDs): read [references/domain-and-interactor.md](references/domain-and-interactor.md).
* **Read models & event replay** (Eloquent `handleEvent(...)` projections, `ModelHelpers`, `EventReplayer`, `_is_replay`): read [references/projections-and-replay.md](references/projections-and-replay.md).
* **Standalone Eloquent utilities** (`GlobalCount` API, `BinaryHex` + `SlimeBlueprint` macros, `MessagePackCast` valid types): read [references/eloquent-utilities.md](references/eloquent-utilities.md).
* **HTTP responses & token auth** (`HandlesApiResponse`, HMAC `ApiTokenIssuer`/`ApiTokenVerifier`, `FirebaseVerifier`, PASETO v4 `OpaqueToken` & `ContinuationToken`): read [references/http-and-tokens.md](references/http-and-tokens.md).
* **Optional — High-volume worker sharding** (`QuerySharding`): read [references/query-sharding.md](references/query-sharding.md) *only* when partitioning huge tables across parallel polling workers; skip for normal apps.

## Architecture at a Glance

```text
HTTP / CLI
  └─► Command (array rules, casts & validates untrusted input)
        └─► Interactor (loads State with optimistic locking, retries on StaleRecordException)
              └─► App\Business\<Domain>\Process (turns Commands into Events; minimal decision $state)
                    ├─► State saved (MessagePack state)
                    └─► DomainEventDispatcher (lazy singleton in AppServiceProvider)
                          ├─► EventQueue ─► Projection Models (`handleEvent(...)`)
                          ├─► StoredEvent::persistEvents (skips TransitoryEvent)
                          └─► EventBusBridge (Laravel Dispatcher; skips when _is_replay = true)
```

## Core Setup Checklist

1. **Install & service provider:** `composer require slime-systems/php-slime`. Laravel auto-discovers `SlimeSystems\SlimeServiceProvider`, which registers `Blueprint` macros (`binaryUuid`, `fixedBinary`, `bytes`).
2. **Create core tables:** Add migrations using `createBlueprint()` on `StateType`, `EventType`, `FieldType`, `State`, `StoredEvent`, and `GlobalCount` (see [references/setup-and-bus.md](references/setup-and-bus.md)).
3. **Wire the bus lazily in `AppServiceProvider::register()`:**
   * Bind `EventQueue::class` as a `singleton` wrapping all projection `handleEvent(...)` callables (reused as-is by `EventReplayer`).
   * Bind `DomainEventDispatcher::class` as a `singleton` wrapping `EventQueue`, `StoredEvent::persistEvents(...)`, and optionally `EventBusBridge`.
4. **Organize domain code under `App\Business\<Domain>` (PSR-4, one class per file):** Put `<Action>Command.php`, `<Event>.php`, and `<Domain>Process.php` (plus `RapidException` constants) flat under `app/Business/<Domain>/`, and Eloquent read-model projections with `handleEvent(...)` in `app/Models/`.
5. **Add `InitializesEvents` to your base `Controller` and inject `SlimeSystems\Bridge\Laravel\InteractorFactory`:** Controllers inherit `$this->initializeEvent(...)` (and can override `eventMetadata()`). Inject `InteractorFactory`—never `DomainEventDispatcher` directly—so read-only requests don't construct the bus.

## High-Signal Rules & Gotchas

* **Command `rules()` MUST be arrays, not pipe strings:** `Command::castByRule()` expects `array` per field (`'age' => ['nullable', 'integer']`). Pipe strings like `'nullable|integer'` will fail with a `TypeError`. Also every command class using `Command` MUST explicitly declare `implements ArrayAccess`.
* **Always pass concrete `type` + `id` (`type: 'order', id: $orderId`):** `id` will be casted to `string` by the library (never pass arrays). For global singletons, pass an explicit fixed string like `id: 'default'`. Only encode a multi-part string `id` (e.g., `"{$fundId}:{$date}"`) when a domain genuinely has no single ID (such as per-period ledgers or edge aggregates).
* **Late ID generation & throwing precondition closures:** Let injected closures inside `Process` throw on failed checks *before* calling `$generateId()`, and pass a `Closure` for `id:` (`id: $id ?? $this->newOrderId(...)`) memoized with the Process generator (e.g., `once()` in a per-request controller)—so failed commands or zero-event paths never burn a `GlobalCount` ID or touch the database. Avoid `once()` in loops/batch jobs that create multiple aggregates on the same instance.
* **Keep Process `$state` minimal:** A Process turns commands into events; `$state` holds only the minimum flags/counters needed for internal decisions on future commands (`placed`, `cancelled`, counters)—never duplicate entity or display fields there (put rich data in Events and read-model projections).
* **Update Process `$state` inside `registerEventHandlers()`:** Override `registerEventHandlers()` to register `$this->on(Event::class, ...)` handlers that mutate `$this->state` whenever `$this->apply(...)` emits an event.
* **Mark side-effect-only events with `TransitoryEvent`:** Implementing `SlimeSystems\Hatsume\TransitoryEvent` keeps transient notifications out of `stored_events` while still routing them through `EventQueue` and `EventBusBridge`.
* **Replay safety:** `EventBusBridge` skips Laravel event dispatch when `$context['_is_replay'] === true` by default (`skipOnReplay: true`). Keep projection handlers idempotent (`indateRecord` / `upsertRecord`) so `EventReplayer` runs are safe to repeat.
