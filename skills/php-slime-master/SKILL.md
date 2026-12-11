---
name: php-slime-master
description: Practical guide for implementing CQRS, Event Sourcing, domain processes, projections, sharded queries, atomic sequences, binary casts, and PASETO/JWT/Firebase tokens in Laravel using the `slime-systems/php-slime` (`SlimeSystems\*`) library. Use whenever the user works with `php-slime`, `SlimeSystems`, `Hatsume` (`Command`, `Event`, `TransitoryEvent`, `ProcessHelper`, `EventDispatcher`, `DomainEventDispatcher`, `EventQueue`), `Interactor`, `InteractorFactory`, `StoredEvent`, `EventReplayer`, `GlobalCount`, `QuerySharding`, `RapidException`, `ModelHelpers`, `BinaryHex`, `MessagePackCast`, `OpaqueToken`, `ContinuationToken`, `ApiTokenVerifier`, `FirebaseVerifier`, `HandlesApiResponse`, or wants to add event-sourced domain workflows, optimistic-locking aggregates, or cursor/API token auth in a Laravel app—even if they don't explicitly mention `php-slime` by name when working in a project that depends on it.
---

# `php-slime` for Laravel

Implement CQRS, event-sourced aggregates, projections, and token auth in Laravel using `slime-systems/php-slime` (`SlimeSystems\*`).

## Philosophy (Read First)

* **Consenting adults:** `php-slime` trusts internal callers—processes, dispatchers, and helpers omit defensive boilerplate around internal inputs so errors surface directly. Still validate untrusted user/API input at `Command` and token boundaries.
* **Keyword-style options (`...$options`):** Classes like `Interactor` and `State::createBlueprint()` use variadic `...$options` to enforce named arguments in PHP and leave room for future options without breaking calls. Always pass options by exact camelCase name.
* **Lean domain exceptions (`RapidException`):** Define domain error codes as constants using `__CLASS__ . '::CODE'` on your Process class (or trait) and throw `RapidException` instead of creating dozens of PSR-4 exception classes.

## Task Index (Progressive Disclosure)

Pick what you are building and read the matching reference before writing code:

* **One-time project bootstrap** (migrations, lazy `EventQueue`/`DomainEventDispatcher`/`EventBusBridge` wiring in `AppServiceProvider`, global `GlobalCount` offset): read [references/setup-and-bus.md](references/setup-and-bus.md).
* **Write path: domain & controller** (`App\Business` commands/events/`TransitoryEvent`, `ProcessHelper`, `RapidException`, `InteractorFactory`, `InitializesEvents`, `once()` late IDs, composite `stateKey`, custom `State` models): read [references/domain-and-interactor.md](references/domain-and-interactor.md).
* **Read models & event replay** (Eloquent `handleEvent(...)` projections, `ModelHelpers`, `EventReplayer`, `_is_replay`): read [references/projections-and-replay.md](references/projections-and-replay.md).
* **Standalone Eloquent utilities** (`GlobalCount` API, `BinaryHex` + `SlimeBlueprint` macros, `MessagePackCast` + `FieldType` key interning): read [references/eloquent-utilities.md](references/eloquent-utilities.md).
* **HTTP responses & token auth** (`HandlesApiResponse`, HMAC `ApiTokenIssuer`/`ApiTokenVerifier`, `FirebaseVerifier`, PASETO v4 `OpaqueToken` & `ContinuationToken`): read [references/http-and-tokens.md](references/http-and-tokens.md).
* **Optional — High-volume worker sharding** (`QuerySharding`): read [references/query-sharding.md](references/query-sharding.md) *only* when partitioning huge tables across parallel polling workers; skip for normal apps.

## Architecture at a Glance

```text
HTTP / Job / CLI
  └─► Command (array rules, casts & validates untrusted input)
        └─► Interactor (loads State with optimistic lock_version, retries on StaleRecordException)
              └─► App\Business\<Domain>\Process (pure logic + closures; applies Events, updates $state)
                    ├─► State saved (MessagePack state + next_position + lock_version)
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
   * Because Laravel `singleton()` is lazy, the bus is only built on requests/jobs that actually dispatch domain events.
4. **Organize domain code under `App\Business\<Domain>` (PSR-4, one class per file):** Put `<Action>Command.php`, `<Event>.php`, and `<Domain>Process.php` (plus `RapidException` constants) flat under `app/Business/<Domain>/`, and Eloquent read-model projections with `handleEvent(...)` in `app/Models/`.
5. **Inject `SlimeSystems\Bridge\Laravel\InteractorFactory`:** Laravel auto-wires it with zero extra setup, and it resolves `DomainEventDispatcher` lazily only when `make()` is called.

## High-Signal Rules & Gotchas

* **Command `rules()` MUST be arrays, not pipe strings:** `Command::castByRule()` expects `array` per field (`'age' => ['nullable', 'integer']`). Pipe strings like `'nullable|integer'` will fail with a `TypeError`. Also every command class using `Command` MUST explicitly declare `implements ArrayAccess`.
* **Composite `stateKey` must nest under `'id'`:** `State::resolveStateKey()` only reads `type`/`type_id` and `id`/`state_id`. Pass `['type' => 'order', 'id' => ['tenant_id' => $tid, 'order_id' => $oid]]`—never put `tenant_id` at the top level. Associative array IDs are recursively `ksort`ed before `json_encode` (keep total `state_id` under 255 chars).
* **Late ID generation & throwing precondition closures:** Let injected closures inside `Process` throw on failed checks *before* calling `$generateId()`, and memoize the ID (e.g., `once()` in a controller helper) between `Interactor`'s lazy `stateKey` and `Process`—so failed commands or zero-event paths never burn a `GlobalCount` ID or touch the database.
* **Mutate `$this->state` inside `Process`, or use `&state()` externally:** `ProcessHelper::state()` returns by reference (`&$this->state`). Handlers registered via `$this->on(...)` inside `registerEventHandlers()` run automatically before the first `apply()`.
* **Mark side-effect-only events with `TransitoryEvent`:** Implementing `SlimeSystems\Hatsume\TransitoryEvent` keeps transient notifications out of `stored_events` while still routing them through `EventQueue` and `EventBusBridge`.
* **Replay safety:** `EventBusBridge` skips Laravel event dispatch when `$context['_is_replay'] === true` by default (`skipOnReplay: true`). Keep projection handlers idempotent (`indateRecord` / `upsertRecord`) so `EventReplayer` runs are safe to repeat.
