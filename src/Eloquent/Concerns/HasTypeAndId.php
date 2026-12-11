<?php

declare(strict_types = 1);

namespace SlimeSystems\Eloquent\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Schema\Blueprint;
use SlimeSystems\Eloquent\StateType;

trait HasTypeAndId {
  /**
   * Resolve (type_id, state_id) columns from aggregate type and ID.
   *
   * @return array{type_id: int, state_id: string}
   */
  public static function resolveTypeAndId(int|string $type, int|string $id): array {
    return [
      'type_id' => is_int($type) ? $type : StateType::idFor($type),
      'state_id' => (string)$id,
    ];
  }

  /**
   * Scope query to matching (type_id, state_id).
   *
   * @param Builder<static> $query
   * @return Builder<static>
   */
  public function scopeWhereTypeAndId(Builder $query, int|string $type, int|string $id): Builder {
    $resolved = static::resolveTypeAndId($type, $id);
    return $query->where('type_id', $resolved['type_id'])->where('state_id', $resolved['state_id']);
  }

  /**
   * Scope query to a specific aggregate.
   *
   * @param Builder<static> $query
   * @return Builder<static>
   */
  public function scopeForAggregate(Builder $query, int|string $type, int|string $id): Builder {
    return $this->scopeWhereTypeAndId($query, $type, $id);
  }

  /**
   * Accessor for string type name resolved from StateType cache.
   */
  protected function typeName(): Attribute {
    return Attribute::get(fn() => $this->type_id !== null ? StateType::nameFor((int)$this->type_id) : null);
  }

  /**
   * Convenience getter for string type name resolved from StateType cache.
   */
  public function getTypeName(): ?string {
    return $this->type_name;
  }

  /**
   * Add composite (type_id, state_id) columns to schema blueprint.
   */
  public static function createTypeAndIdBlueprint(Blueprint $table): void {
    $table->unsignedInteger('type_id');
    $table->string('state_id');
  }
}
