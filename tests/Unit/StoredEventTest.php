<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Eloquent\EventType;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Eloquent\StoredEvent;
use SlimeSystems\Hatsume\Event;
use SlimeSystems\Hatsume\TransitoryEvent;

class StoredTestDomainEvent {
  use Event;
}

class StoredTestTransitoryEvent implements TransitoryEvent {
  use Event;
}

describe('StoredEvent Eloquent Model', function () {
  beforeEach(function () {
    Schema::dropIfExists('stored_events');
    Schema::dropIfExists('event_types');
    Schema::dropIfExists('state_types');

    Schema::create('state_types', function ($table) {
      StateType::createBlueprint($table);
    });

    Schema::create('event_types', function ($table) {
      EventType::createBlueprint($table);
    });

    Schema::create('stored_events', function ($table) {
      StoredEvent::createBlueprint($table);
    });

    StateType::clearCache();
    EventType::clearCache();
  });

  test('persists non-transitory events with sequential positions', function () {
    $event1 = new StoredTestDomainEvent(['amount' => 100], ['source' => 'web']);
    $event2 = new StoredTestDomainEvent(['amount' => 200], ['source' => 'api']);

    $savedCount = StoredEvent::persistEvents([$event1, $event2], [
      '_type' => 'order',
      '_id' => 'ord-123',
      '_position' => 1,
    ]);

    expect($savedCount)->toBe(2);

    $records = StoredEvent::forAggregate('order', 'ord-123')->get();

    expect($records)->toHaveCount(2)
      ->and($records[0]->position)->toBe(1)
      ->and($records[0]->getEventClass())->toBe(StoredTestDomainEvent::class)
      ->and($records[0]->data)->toBe(['amount' => 100])
      ->and($records[0]->metadata)->toBe(['source' => 'web'])
      ->and($records[1]->position)->toBe(2)
      ->and($records[1]->data)->toBe(['amount' => 200]);
  });

  test('filters out TransitoryEvent from persistence and exits early when none remain', function () {
    $transitoryOnly = StoredEvent::persistEvents([new StoredTestTransitoryEvent(['alert' => 'ping'])], []);
    expect($transitoryOnly)->toBe(0)
      ->and(StoredEvent::count())->toBe(0);

    $count = StoredEvent::persistEvents([
      new StoredTestDomainEvent(['name' => 'Persistent']),
      new StoredTestTransitoryEvent(['name' => 'Ephemeral']),
    ], [
      '_type' => 'account',
      '_id' => '456',
      '_position' => 5,
    ]);

    expect($count)->toBe(1);

    $records = StoredEvent::forAggregate('account', '456')->get();
    expect($records)->toHaveCount(1)
      ->and($records[0]->position)->toBe(5)
      ->and($records[0]->data)->toBe(['name' => 'Persistent']);
  });

  test('reconstitutes stored event into original domain event via toEvent', function () {
    $now = Carbon::parse('2026-01-01 12:00:00');
    $original = new StoredTestDomainEvent(['key' => 'val'], ['source' => 'test'], $now);

    StoredEvent::persistEvents([$original], [
      '_type_id' => StateType::idFor('user'),
      '_state_id' => '999',
      '_position' => 1,
    ]);

    $stored = StoredEvent::forAggregate('user', '999')->first();
    $reconstituted = $stored->toEvent();

    expect($reconstituted)->toBeInstanceOf(StoredTestDomainEvent::class)
      ->and($reconstituted->data)->toBe(['key' => 'val'])
      ->and($reconstituted->metadata)->toBe(['source' => 'test'])
      ->and($reconstituted->occurredAt->toIso8601String())->toBe($now->toIso8601String());
  });

  test('scopeFromPosition filters events starting from position threshold', function () {
    StoredEvent::persistEvents([
      new StoredTestDomainEvent(['step' => 1]),
      new StoredTestDomainEvent(['step' => 2]),
      new StoredTestDomainEvent(['step' => 3]),
    ], [
      '_type' => 'stream',
      '_id' => '1',
      '_position' => 10,
    ]);

    $filtered = StoredEvent::forAggregate('stream', '1')
      ->fromPosition(11)
      ->get();

    expect($filtered)->toHaveCount(2)
      ->and($filtered[0]->position)->toBe(11)
      ->and($filtered[1]->position)->toBe(12);
  });
});
