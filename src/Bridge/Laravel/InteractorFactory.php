<?php

declare(strict_types = 1);

namespace SlimeSystems\Bridge\Laravel;

use Closure;
use Illuminate\Contracts\Container\Container;
use SlimeSystems\Eloquent\Interactor;
use SlimeSystems\Hatsume\DomainEventDispatcher;

readonly class InteractorFactory {
  public function __construct(
    private Container $container,
  ) {
  }

  /**
   * Build an Interactor wired to the container's DomainEventDispatcher lazily.
   *
   * @param int|string $type Aggregate type name or ID
   * @param int|string|Closure $id Aggregate ID or lazy closure resolving the ID
   * @param callable $loadProcess Factory creating the process aggregate
   * @param mixed ...$options Additional Interactor options (model, maxRetries, context, eventHandler)
   */
  public function __invoke(int|string $type, int|string|Closure $id, callable $loadProcess, mixed ...$options): Interactor {
    $options['eventHandler'] ??= $this->container->make(DomainEventDispatcher::class);

    return new Interactor(
      $type,
      $id,
      $loadProcess,
      ...$options,
    );
  }
}
