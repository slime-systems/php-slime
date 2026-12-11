<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SlimeSystems\Bridge\Laravel\InteractorFactory;
use SlimeSystems\Eloquent\Interactor;
use SlimeSystems\Eloquent\StaleRecordException;
use SlimeSystems\Eloquent\State;
use SlimeSystems\Eloquent\StateType;
use SlimeSystems\Hatsume\DomainEventDispatcher;

class TestProcess {
  public function __construct(public array $state = [], public array $events = []) {
  }

  public function __invoke(object $cmd): void {
    if (isset($cmd->event)) {
      $this->events[] = $cmd->event;
    }
    $this->state = array_merge($this->state, (array)($cmd->state ?? []));
  }

  public function pendingEvents(): array {
    return $this->events;
  }

  public function state(): array {
    return $this->state;
  }
}

describe('Eloquent Interactor', function () {
  beforeEach(function () {
    StateType::clearCache();
    Schema::dropIfExists('process_states');
    Schema::dropIfExists('state_types');

    Schema::create('state_types', fn(Blueprint $table) => StateType::createBlueprint($table));
    Schema::create('process_states', fn(Blueprint $table) => State::createBlueprint($table));
  });

  afterEach(function () {
    StateType::clearCache();
  });

  test('executes batch commands, persists state, and dispatches events with context', function () {
    $dispatched = [];
    $interactor = (new Interactor(
      type: 'wallet',
      id: 'w-1',
      loadProcess: fn(?array $state = null) => new TestProcess($state ?? []),
      eventHandler: function ($events, $context) use (&$dispatched) {
        $dispatched = ['events' => $events, 'context' => $context];
      },
    ))->withContext(['actor' => 'usr-1']);

    $events = $interactor(
      (object)['event' => 'opened', 'state' => ['owner' => 'Alice']],
      (object)['event' => 'deposited', 'state' => ['balance' => 100]],
    );

    expect($events)->toBe(['opened', 'deposited']);

    $record = State::findByTypeAndId('wallet', 'w-1');
    expect($record->state)->toBe(['owner' => 'Alice', 'balance' => 100])
      ->and($record->next_position)->toBe(3)
      ->and($record->lock_version)->toBe(0);

    expect($dispatched['events'])->toBe(['opened', 'deposited'])
      ->and($dispatched['context'])->toMatchArray([
        'actor' => 'usr-1',
        '_type_id' => $record->type_id,
        '_state_id' => 'w-1',
        '_position' => 1,
        '_is_replay' => false,
      ]);
  });

  test('advances lock_version and next_position on rehydrated calls', function () {
    $interactor = new Interactor(
      type: 'wallet',
      id: 'w-2',
      loadProcess: fn(?array $state = null) => new TestProcess($state ?? []),
    );

    $interactor((object)['event' => 'opened', 'state' => ['balance' => 10]]);
    $interactor((object)['event' => 'deposited', 'state' => ['balance' => 50]]);

    $record = State::findByTypeAndId('wallet', 'w-2');
    expect($record->state['balance'])->toBe(50)
      ->and($record->next_position)->toBe(3)
      ->and($record->lock_version)->toBe(1);
  });

  test('evaluates lazy id closure only when events are produced', function () {
    $lazyIdCalls = 0;
    $dispatched = [];
    $interactor = new Interactor(
      type: 'wallet',
      id: function () use (&$lazyIdCalls) {
        $lazyIdCalls++;
        return 'w-lazy';
      },
      loadProcess: fn(?array $state = null) => new TestProcess($state ?? []),
      eventHandler: function ($events, $context) use (&$dispatched) {
        $dispatched = $context;
      },
    );

    expect($interactor((object)[]))->toBeEmpty()
      ->and($lazyIdCalls)->toBe(0)
      ->and(State::count())->toBe(0)
      ->and(StateType::count())->toBe(0);

    $interactor((object)['event' => 'opened', 'state' => ['balance' => 10]]);

    expect($lazyIdCalls)->toBe(1)
      ->and(State::findByTypeAndId('wallet', 'w-lazy'))->not->toBeNull()
      ->and($dispatched['_state_id'])->toBe('w-lazy');
  });

  test('treats string id matching a PHP function name as literal id', function () {
    $interactor = new Interactor(
      type: 'wallet',
      id: 'time',
      loadProcess: fn(?array $state = null) => new TestProcess($state ?? []),
    );

    $interactor((object)['event' => 'opened', 'state' => ['balance' => 5]]);

    expect(State::findByTypeAndId('wallet', 'time')?->state)->toBe(['balance' => 5]);
  });

  test('retries on collision and throws StaleRecordException when exhausted', function () {
    $typeId = StateType::idFor('wallet');
    (new State([
      'type_id' => $typeId,
      'state_id' => 'w-retry',
      'state' => ['balance' => 100],
      'next_position' => 2,
      'lock_version' => 0,
    ]))->save();

    $attempts = 0;
    $interactor = new Interactor(
      type: 'wallet',
      id: 'w-retry',
      loadProcess: function (?array $state = null) use ($typeId, &$attempts) {
        if (++$attempts === 1) {
          State::where('type_id', $typeId)->where('state_id', 'w-retry')->increment('lock_version');
        }
        return new TestProcess($state ?? []);
      },
      maxRetries: 3,
    );

    $events = $interactor((object)['event' => 'added', 'state' => ['balance' => 150]]);
    expect($events)->toBe(['added'])
      ->and($attempts)->toBe(2)
      ->and(State::findByTypeAndId('wallet', 'w-retry')->lock_version)->toBe(2);

    $failing = new Interactor(
      type: 'wallet',
      id: 'w-retry',
      loadProcess: function (?array $state = null) use ($typeId) {
        State::where('type_id', $typeId)->where('state_id', 'w-retry')->increment('lock_version');
        return new TestProcess($state ?? []);
      },
      maxRetries: 1,
    );

    expect(fn() => $failing((object)['event' => 'fail']))
      ->toThrow(StaleRecordException::class);
  });

  test('InteractorFactory resolves DomainEventDispatcher lazily via container', function () {
    $resolved = false;
    $dispatched = [];

    $this->app->singleton(DomainEventDispatcher::class, function () use (&$resolved, &$dispatched) {
      $resolved = true;
      return new DomainEventDispatcher(function ($events, $context) use (&$dispatched) {
        $dispatched = ['events' => $events, 'context' => $context];
      });
    });

    $factory = new InteractorFactory($this->app);
    expect($resolved)->toBeFalse();

    $interactor = $factory(
      type: 'wallet',
      id: 'w-factory',
      loadProcess: fn(?array $state = null) => new TestProcess($state ?? []),
      context: ['actor' => 'usr-9'],
    );

    expect($resolved)->toBeTrue();

    $interactor((object)['event' => 'opened', 'state' => ['balance' => 25]]);
    expect($dispatched['events'])->toBe(['opened'])
      ->and($dispatched['context']['actor'])->toBe('usr-9');
  });
});
