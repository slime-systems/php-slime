<?php

namespace SlimeSystems\Http\Concerns;

use Illuminate\Http\Request;

trait InitializesEvents {
  /**
   * Factory helper to instantiate events with ambient request metadata.
   *
   * @param class-string $eventClass
   * @param array<string, mixed> $data
   * @return object
   */
  protected function initializeEvent(string $eventClass, array $data = []): object {
    return $eventClass::strict(
      data: $data,
      metadata: $this->eventMetadata($eventClass, $data),
    );
  }

  /**
   * Override in application controllers to attach audit/tracing metadata to events.
   *
   * @param class-string $eventClass
   * @param array<string, mixed> $data
   */
  protected function eventMetadata(string $eventClass, array $data = []): mixed {
    return null;
  }
}

