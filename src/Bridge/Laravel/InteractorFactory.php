<?php

declare(strict_types = 1);

namespace SlimeSystems\Bridge\Laravel;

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
   * @param mixed $stateKey Scalar ID, composite array key, or lazy closure
   * @param callable $loadProcess Factory creating the process aggregate
   * @param mixed ...$options Additional Interactor options (model, maxRetries, context, eventHandler)
   */
  public function __invoke(mixed $stateKey, callable $loadProcess, mixed ...$options): Interactor {
    $options['eventHandler'] ??= $this->container->make(DomainEventDispatcher::class);

    return new Interactor(
      $stateKey,
      $loadProcess,
      ...$options,
    );
  }
}
