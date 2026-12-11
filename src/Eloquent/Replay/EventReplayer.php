<?php

namespace SlimeSystems\Eloquent\Replay;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use SlimeSystems\Eloquent\StoredEvent;

class EventReplayer {
  /**
   * @param class-string<StoredEvent>|StoredEvent $model
   */
  public function __construct(
    private readonly string|StoredEvent $model = StoredEvent::class,
  ) {
  }

  /**
   * Static convenience helper to replay an aggregate's events.
   */
  public static function forAggregate(
    int|string $type,
    int|string $id,
    callable   $handler,
    int        $fromPosition = 1,
    ?int       $toPosition = null,
    int        $chunkSize = 500,
  ): int {
    return (new self())->replayAggregate($type, $id, $handler, $fromPosition, $toPosition, $chunkSize);
  }

  /**
   * Replays events for a specific aggregate into a projection handler.
   *
   * @param int|string $type
   * @param int|string $id
   * @param callable(object, array<string, mixed>=): void $handler
   * @param int $fromPosition Starting position (inclusive, defaults to 1)
   * @param int|null $toPosition Ending position (inclusive, optional)
   * @param int $chunkSize Chunk size for streaming from database
   * @return int Total number of events replayed
   */
  public function replayAggregate(
    int|string $type,
    int|string $id,
    callable   $handler,
    int        $fromPosition = 1,
    ?int       $toPosition = null,
    int        $chunkSize = 500,
  ): int {
    $modelClass = is_string($this->model) ? $this->model : $this->model::class;

    /** @var Builder<StoredEvent> $query */
    $query = $modelClass::forAggregate($type, $id)->fromPosition($fromPosition);

    if ($toPosition !== null) {
      $query->where('position', '<=', $toPosition);
    }

    $count = 0;
    $query->chunk($chunkSize, function (Collection $chunk) use ($handler, &$count) {
      /** @var StoredEvent $storedEvent */
      foreach ($chunk as $storedEvent) {
        $event = $storedEvent->toEvent();
        $context = [
          '_type_id' => $storedEvent->type_id,
          '_state_id' => $storedEvent->state_id,
          '_position' => $storedEvent->position,
          '_occurred_at' => $storedEvent->occurred_at,
          '_is_replay' => true,
        ];

        $handler($event, $context);
        $count++;
      }
    });

    return $count;
  }

  /**
   * Static convenience helper to replay all events.
   */
  public static function all(
    callable $handler,
    ?int     $typeId = null,
    int      $chunkSize = 500,
  ): int {
    return (new self())->replayAll($handler, $typeId, $chunkSize);
  }

  /**
   * Replays all stored events in historical chronological order across all aggregates.
   *
   * @param callable(object, array<string, mixed>=): void $handler
   * @param int|null $typeId Optional filter by StateType ID
   * @param int $chunkSize
   * @return int Total number of events replayed
   */
  public function replayAll(
    callable $handler,
    ?int     $typeId = null,
    int      $chunkSize = 500,
  ): int {
    $modelClass = is_string($this->model) ? $this->model : $this->model::class;

    /** @var Builder<StoredEvent> $query */
    $query = $modelClass::query()
      ->orderBy('occurred_at', 'asc')
      ->orderBy('position', 'asc');

    if ($typeId !== null) {
      $query->where('type_id', $typeId);
    }

    $count = 0;
    $query->chunk($chunkSize, function (Collection $chunk) use ($handler, &$count) {
      /** @var StoredEvent $storedEvent */
      foreach ($chunk as $storedEvent) {
        $event = $storedEvent->toEvent();
        $context = [
          '_type_id' => $storedEvent->type_id,
          '_state_id' => $storedEvent->state_id,
          '_position' => $storedEvent->position,
          '_occurred_at' => $storedEvent->occurred_at,
          '_is_replay' => true,
        ];

        $handler($event, $context);
        $count++;
      }
    });

    return $count;
  }
}
