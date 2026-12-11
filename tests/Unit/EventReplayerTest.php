<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Eloquent\EventType;
use SlimeSystems\Eloquent\Replay\EventReplayer;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Eloquent\StoredEvent;
use SlimeSystems\Hatsume\Event;

class ReplayTestAccountCreated {
  use Event;
}

class ReplayTestAccountRenamed {
  use Event;
}

describe('EventReplayer', function () {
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

  test('replays events for an aggregate in sequential position order across chunks', function () {
    StoredEvent::persistEvents([
      new ReplayTestAccountCreated(['id' => 1, 'name' => 'Alice']),
      new ReplayTestAccountRenamed(['id' => 1, 'name' => 'Alicia']),
      new ReplayTestAccountRenamed(['id' => 1, 'name' => 'Alicia B.']),
    ], [
      '_type' => 'account',
      '_id' => 1,
      '_position' => 1,
    ]);

    $replayed = [];
    $replayer = new EventReplayer();
    $count = $replayer->replayAggregate('account', 1, function ($event, $context) use (&$replayed) {
      $replayed[] = [
        'class' => $event::class,
        'name' => $event->data['name'],
        'type_id' => $context['_type_id'],
        'state_id' => $context['_state_id'],
        'position' => $context['_position'],
        'is_replay' => $context['_is_replay'] ?? false,
      ];
    }, chunkSize: 2);

    expect($count)->toBe(3)
      ->and($replayed)->toHaveCount(3)
      ->and($replayed[0]['position'])->toBe(1)
      ->and($replayed[0]['state_id'])->toBe('1')
      ->and($replayed[0]['type_id'])->toBe(StateType::idFor('account'))
      ->and($replayed[0]['is_replay'])->toBeTrue()
      ->and($replayed[0]['class'])->toBe(ReplayTestAccountCreated::class)
      ->and($replayed[0]['name'])->toBe('Alice')
      ->and($replayed[1]['position'])->toBe(2)
      ->and($replayed[1]['name'])->toBe('Alicia')
      ->and($replayed[2]['position'])->toBe(3)
      ->and($replayed[2]['name'])->toBe('Alicia B.');
  });

  test('respects fromPosition and toPosition range', function () {
    StoredEvent::persistEvents([
      new ReplayTestAccountCreated(['id' => 2, 'name' => 'Bob']),
      new ReplayTestAccountRenamed(['id' => 2, 'name' => 'Bob 1']),
      new ReplayTestAccountRenamed(['id' => 2, 'name' => 'Bob 2']),
      new ReplayTestAccountRenamed(['id' => 2, 'name' => 'Bob 3']),
    ], [
      '_type' => 'account',
      '_id' => 2,
      '_position' => 1,
    ]);

    $positions = [];
    $count = EventReplayer::forAggregate('account', 2, function ($event, $context) use (&$positions) {
      $positions[] = $context['_position'];
    }, fromPosition: 2, toPosition: 3);

    expect($count)->toBe(2)
      ->and($positions)->toBe([2, 3]);
  });

  test('replays all events across all aggregates in chronological order', function () {
    $now = Carbon::now();

    StoredEvent::persistEvents([
      new ReplayTestAccountCreated(['id' => 10, 'name' => 'Ten'], occurredAt: $now->copy()->subMinutes(10)),
    ], ['_type' => 'account', '_id' => 10, '_position' => 1]);

    StoredEvent::persistEvents([
      new ReplayTestAccountCreated(['id' => 20, 'name' => 'Twenty'], occurredAt: $now->copy()->subMinutes(5)),
    ], ['_type' => 'account', '_id' => 20, '_position' => 1]);

    StoredEvent::persistEvents([
      new ReplayTestAccountCreated(['id' => 30, 'name' => 'Thirty'], occurredAt: $now->copy()->subMinutes(1)),
    ], ['_type' => 'account', '_id' => 30, '_position' => 1]);

    $names = [];
    $count = EventReplayer::all(function ($event) use (&$names) {
      $names[] = $event->data['name'];
    });

    expect($count)->toBe(3)
      ->and($names)->toBe(['Ten', 'Twenty', 'Thirty']);
  });
});
