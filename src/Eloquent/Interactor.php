<?php

namespace SlimeSystems\Eloquent;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

class Interactor {
  private readonly mixed $eventHandler;
  private readonly string|Model $model;
  private readonly int $maxRetries;
  private array $context;

  /**
   * @param int|string $type Aggregate type name or ID
   * @param int|string|Closure $id Aggregate ID or lazy closure resolving the ID
   * @param callable(array<string, mixed>, ?Model=): object $loadProcess Factory creating the process aggregate
   * @param mixed ...$options Optional dependencies: eventHandler, model, maxRetries, context
   */
  public function __construct(
    private readonly int|string $type,
    private readonly int|string|Closure $id,
    private readonly mixed $loadProcess,
    ...$options,
  ) {
    if ($this->type === '') {
      throw new InvalidArgumentException('Interactor type cannot be empty.');
    }
    if ($this->id === '') {
      throw new InvalidArgumentException('Interactor id cannot be empty.');
    }

    $this->eventHandler = $options['eventHandler'] ?? null;
    $this->model = $options['model'] ?? State::class;
    $this->maxRetries = $options['maxRetries'] ?? 100;
    $this->context = $options['context'] ?? [];
  }

  /**
   * Returns a clone of the interactor with additional execution context.
   *
   * @param array<string, mixed> $context
   */
  public function withContext(array $context): self {
    $clone = clone $this;
    $clone->context = array_merge($clone->context, $context);
    return $clone;
  }

  /**
   * Invokes the interactor with domain commands.
   *
   * @param object|array<int, object> ...$commands
   * @return list<object> Pending events produced and dispatched
   * @throws StaleRecordException If concurrent write or duplicate key is detected
   */
  public function __invoke(object|array ...$commands): array {
    $commands = (count($commands) === 1 && is_array($commands[0])) ? $commands[0] : $commands;
    $retries = max(1, $this->maxRetries);

    for ($attempt = 1; $attempt <= $retries; $attempt++) {
      try {
        return $this->executeOnce($commands);
      } catch (StaleRecordException $e) {
        if ($attempt >= $retries) {
          throw $e;
        }
      }
    }

    return [];
  }

  /**
   * Performs a single command execution cycle.
   *
   * @param list<object> $commands
   * @return list<object>
   * @throws StaleRecordException
   */
  private function executeOnce(array $commands): array {
    $isLazyId = $this->id instanceof Closure;
    /** @var class-string<State> $modelClass */
    $modelClass = is_string($this->model) ? $this->model : $this->model::class;

    $keyAttributes = $isLazyId ? [] : $modelClass::resolveTypeAndId($this->type, $this->id);
    $record = $isLazyId ? new $modelClass() : $modelClass::firstOrNew($keyAttributes);

    $initialNextPosition = (int)($record->next_position ?? 1);
    $process = ($this->loadProcess)($record->state ?? [], $record);

    foreach ($commands as $command) {
      is_callable($process) ? $process($command) : $process->call($command);
    }

    $pendingEvents = $process->pendingEvents();
    if (empty($pendingEvents)) {
      return [];
    }

    $record->state = $process->state();
    $record->next_position = $initialNextPosition + count($pendingEvents);

    $activeKeyAttributes = $isLazyId
      ? $modelClass::resolveTypeAndId($this->type, $this->resolveLazyId())
      : $keyAttributes;

    if ($isLazyId) {
      $record->fill($activeKeyAttributes);
    }

    $this->persistRecord($record, $activeKeyAttributes);

    if ($this->eventHandler !== null) {
      ($this->eventHandler)($pendingEvents, array_merge($this->context, [
        '_type_id' => $activeKeyAttributes['type_id'],
        '_state_id' => $activeKeyAttributes['state_id'],
        '_position' => $initialNextPosition,
        '_is_replay' => false,
      ]));
    }

    return $pendingEvents;
  }

  private function resolveLazyId(): int|string {
    $id = ($this->id)();
    if ($id === '') {
      throw new InvalidArgumentException('Interactor id cannot be empty.');
    }

    return $id;
  }

  /**
   * Persists new or existing model with optimistic locking.
   *
   * @param array<string, mixed> $keyAttributes
   * @throws StaleRecordException
   */
  private function persistRecord(Model $record, array $keyAttributes): void {
    if (!$record->exists) {
      try {
        $record->save();
      } catch (UniqueConstraintViolationException $e) {
        throw new StaleRecordException('Concurrent write detected: record already exists for aggregate.', previous: $e);
      } catch (QueryException $e) {
        if ($e->getCode() === '23505' || $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE')) {
          throw new StaleRecordException('Concurrent write detected: record already exists for aggregate.', previous: $e);
        }
        throw $e;
      }
      return;
    }

    $lockVersion = (int)($record->lock_version ?? 0);

    $affected = $record::query()
      ->where($keyAttributes)
      ->where('lock_version', $lockVersion)
      ->update([
        'state' => $record->getAttributes()['state'],
        'next_position' => $record->next_position,
        'lock_version' => $lockVersion + 1,
      ]);

    if ($affected === 0) {
      throw new StaleRecordException('Concurrent write detected for state record.');
    }

    $record->lock_version = $lockVersion + 1;
  }
}
