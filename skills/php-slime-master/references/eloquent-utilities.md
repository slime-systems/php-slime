# Standalone Eloquent Utilities: Sequences, Binary IDs & MessagePack

## Contents
1. [GlobalCount Atomic Sequences](#1-globalcount-atomic-sequences)
2. [BinaryHex, BinaryHexCast & SlimeBlueprint](#2-binaryhex-binaryhexcast--slimeblueprint)
3. [MessagePack Serialization & FieldType Interning](#3-messagepack-serialization--fieldtype-interning)

---

## 1. `GlobalCount` Atomic Sequences

`SlimeSystems\Eloquent\GlobalCount` provides Compare-And-Swap (CAS) monotonic sequence allocation that works uniformly across SQLite, MySQL, and PostgreSQL.

```php
use SlimeSystems\Eloquent\GlobalCount;

// Default sequence ('global-count'), starts at 1
$id = GlobalCount::nextValue();

// Named sequence
$orderId = GlobalCount::nextValue('order');

// Custom starting offset (scalar or lazy callable, evaluated only if key doesn't exist yet)
$invoiceId = GlobalCount::nextValue('invoice', 1000);
$randomOffsetId = GlobalCount::nextValue('order', GlobalCount::randomInitialValue(...));

// Inspect or reset
$next = GlobalCount::currentValue('order'); // int|null (does not increment)
$row = GlobalCount::peek('order');          // GlobalCount|null
GlobalCount::reset('order', 5000);
```

*(See [setup-and-bus.md](setup-and-bus.md) for configuring `GlobalCount::resolveInitialValueUsing(...)` globally in `AppServiceProvider::boot()`.)*

---

## 2. `BinaryHex`, `BinaryHexCast` & `SlimeBlueprint`

Store fixed-width binary IDs (UUIDs, SHA hashes, ObjectIds) compactly as binary columns in SQL while exposing hex strings in JSON and raw binary for PDO queries.

### Migration Macros (Registered by `SlimeServiceProvider`)
```php
Schema::create('api_sessions', function (Blueprint $table): void {
  $table->binaryUuid('id')->primary();         // fixed 16-byte binary
  $table->fixedBinary('token_hash', 32);       // fixed 32-byte binary
  $table->bytes('device_id', 16)->nullable();  // alias for fixedBinary
});
```

### Model Cast & Usage
```php
use Illuminate\Database\Eloquent\Model;
use SlimeSystems\Eloquent\Casts\BinaryHexCast;
use SlimeSystems\Support\BinaryHex;

class ApiSession extends Model {
  public $incrementing = false;
  protected $keyType = 'string';

  protected $casts = [
    'id' => BinaryHexCast::class,
    'token_hash' => BinaryHexCast::class,
    'device_id' => BinaryHexCast::class,
  ];
}

// Accepts BinaryHex, hex string, or raw binary when creating:
$session = ApiSession::create([
  'id' => bin2hex(random_bytes(16)),
  'token_hash' => hash('sha256', $secret, true),
]);

$session->id->toHex();    // hex string
$session->id->toBinary(); // raw bytes
(string)$session->id;     // raw bytes (for PDO bindings)
json_encode($session);    // serializes BinaryHex attributes as hex strings

// Querying by primary key or column:
ApiSession::find(BinaryHex::val($hexOrRaw));
ApiSession::where('token_hash', BinaryHex::val($hexOrRaw))->first();
```

---

## 3. MessagePack Serialization & `FieldType` Interning

`State::$state`, `StoredEvent::$data`, and `StoredEvent::$metadata` use `SlimeSystems\Eloquent\Casts\MessagePackCast`, backed by `MessagePackSerializer`:
* Automatically preserves `Carbon`/`DateTimeInterface` (`DateTimeExtension`) and `SlimeSystems\ObjectId` (`ObjectIdExtension`).
* When the `field_types` table exists (`FieldType::isAvailable()`), associative map keys are recursively interned to small integer IDs via `FieldType::idFor()` on pack and restored via `FieldType::nameFor()` on unpack.
* Disable globally if needed with `MessagePackSerializer::setInternKeys(false)`.
* Use `MessagePackCast` on your own Eloquent models when storing compact structured blobs in `$table->binary('payload')`.
