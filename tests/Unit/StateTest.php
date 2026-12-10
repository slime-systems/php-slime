<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Eloquent\EventType;
use SlimeSystems\Eloquent\State;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Eloquent\StoredEvent;

describe('State Eloquent Model', function () {
  beforeEach(function () {
    StateType::clearCache();
    Schema::dropIfExists('process_states');
    Schema::dropIfExists('stored_events');
    Schema::dropIfExists('state_types');

    Schema::create('state_types', function (Blueprint $table) {
      StateType::createBlueprint($table);
    });
    Schema::create('process_states', function (Blueprint $table) {
      State::createBlueprint($table);
    });
  });

  afterEach(function () {
    StateType::clearCache();
  });

  test('initializes with default attribute values and composite key', function () {
    $state = new State();

    expect($state->getTable())->toBe('process_states')
      ->and($state->getKeyName())->toBe(['type_id', 'state_id'])
      ->and($state->getIncrementing())->toBeFalse()
      ->and($state->state)->toBe([])
      ->and($state->next_position)->toBe(1)
      ->and($state->lock_version)->toBe(0);
  });

  test('createBlueprint helper creates table with composite primary key schema and optional sharding', function () {
    expect(Schema::hasTable('process_states'))->toBeTrue()
      ->and(Schema::hasColumn('process_states', 'type_id'))->toBeTrue()
      ->and(Schema::hasColumn('process_states', 'state_id'))->toBeTrue()
      ->and(Schema::hasColumn('process_states', 'state'))->toBeTrue()
      ->and(Schema::hasColumn('process_states', 'next_position'))->toBeTrue()
      ->and(Schema::hasColumn('process_states', 'lock_version'))->toBeTrue();

    Schema::create('sharded_states', fn($table) => State::createBlueprint($table, sharding: true));
    expect(Schema::hasColumn('sharded_states', 'query_shard_key'))->toBeTrue();
  });

  test('persists and retrieves record with string state_id (e.g. UUID)', function () {
    $typeId = StateType::idFor('account');

    $state = new State([
      'type_id' => $typeId,
      'state_id' => 'usr_98a76b5c-4321',
      'state' => ['balance' => 500, 'currency' => 'THB'],
      'next_position' => 5,
      'lock_version' => 2,
    ]);
    $state->save();

    $loaded = State::findByTypeAndId('account', 'usr_98a76b5c-4321');
    expect($loaded)->not->toBeNull()
      ->and($loaded->type_id)->toBe($typeId)
      ->and($loaded->type_name)->toBe('account')
      ->and($loaded->state_id)->toBe('usr_98a76b5c-4321')
      ->and($loaded->state)->toBe(['balance' => 500, 'currency' => 'THB'])
      ->and($loaded->next_position)->toBe(5)
      ->and($loaded->lock_version)->toBe(2);
  });

  test('persists and retrieves record with integer/bigint state_id', function () {
    $typeId = StateType::idFor('simple-transaction');

    $bigintId = 9007199254740991;

    $state = new State([
      'type_id' => $typeId,
      'state_id' => (string)$bigintId,
      'state' => ['total' => 12500],
    ]);
    $state->save();

    // Query with integer
    $loadedInt = State::findByTypeAndId('simple-transaction', $bigintId);
    expect($loadedInt)->not->toBeNull()
      ->and($loadedInt->state_id)->toBe((string)$bigintId)
      ->and($loadedInt->state)->toBe(['total' => 12500]);

    // Query with stringified int
    $loadedStr = State::findByTypeAndId('simple-transaction', (string)$bigintId);
    expect($loadedStr)->not->toBeNull()
      ->and($loadedStr->state_id)->toBe((string)$bigintId);
  });

  test('supports native save() updates via setKeysForSaveQuery', function () {
    $typeId = StateType::idFor('order');

    $state = new State([
      'type_id' => $typeId,
      'state_id' => '101',
      'state' => ['status' => 'pending'],
    ]);
    $state->save();

    // Update via save()
    $found = State::findByTypeAndId($typeId, 101);
    $found->state = ['status' => 'paid'];
    $found->save();

    $reloaded = State::findByTypeAndId($typeId, 101);
    expect($reloaded->state['status'])->toBe('paid');
  });

  test('typeName resolves string type name via StateType cache', function () {
    $typeId = StateType::idFor('subscription');

    $state = new State([
      'type_id' => $typeId,
      'state_id' => 'sub_123',
      'state' => [],
    ]);
    $state->save();

    expect($state->type_name)->toBe('subscription')
      ->and($state->getTypeName())->toBe('subscription');
  });

  test('storedEvents builds query for aggregate event stream', function () {
    Schema::create('stored_events', fn($table) => StoredEvent::createBlueprint($table));
    Schema::create('event_types', fn($table) => EventType::createBlueprint($table));

    $state = new State([
      'type_id' => StateType::idFor('order'),
      'state_id' => 'ord-99',
    ]);
    $state->save();

    expect($state->storedEvents()->toSql())->toContain('stored_events');
  });

  test('canonicalizes composite array state_id keys regardless of key order', function () {
    $a = State::resolveStateKey([
      'type' => 'simple-transaction',
      'id' => ['project_id' => 10, 'tx' => ['b' => 2, 'a' => 1], 'tags' => ['x', 'y']],
    ]);
    $b = State::resolveStateKey([
      'type' => 'simple-transaction',
      'id' => ['tags' => ['x', 'y'], 'tx' => ['a' => 1, 'b' => 2], 'project_id' => 10],
    ]);
    $reorderedList = State::resolveStateKey([
      'type' => 'simple-transaction',
      'id' => ['project_id' => 10, 'tx' => ['a' => 1, 'b' => 2], 'tags' => ['y', 'x']],
    ]);

    expect($a['state_id'])->toBe($b['state_id'])
      ->and($a['state_id'])->not->toBe($reorderedList['state_id']);
  });
});
