# HTTP Responses & Token Infrastructure

## Contents
1. [HandlesApiResponse](#1-handlesapiresponse)
2. [HMAC API Tokens (ApiTokenIssuer / ApiTokenVerifier)](#2-hmac-api-tokens-apitokenissuer--apitokenverifier)
3. [Firebase ID Token Verification](#3-firebase-id-token-verification)
4. [PASETO v4.local State & Continuation Tokens](#4-paseto-v4local-state--continuation-tokens)

---

## 1. `HandlesApiResponse`

Include `SlimeSystems\Http\Concerns\HandlesApiResponse` in API controllers (pair with `InitializesEvents` on your base controller in [setup-and-bus.md](setup-and-bus.md) if dispatching CQRS events):

* `renderSuccess($data, $status = 200, $headers = [])` → `{"data": ...}`
* `renderException($codeOrException, $message = null, $metadata = null, $status = 422, $headers = [])` → `{"exception": {"code": ..., "message": ..., "metadata": ...}}` (omits `message`/`metadata` when null/empty).
* Passing a `RapidException` (or `TokenException`) directly extracts `$e->identifier`, `$e->getMessage()`, and `$e->metadata`:

```php
use SlimeSystems\Exceptions\RapidException;
use SlimeSystems\Hatsume\ValidationException;
use SlimeSystems\Http\Concerns\HandlesApiResponse;
use SlimeSystems\Tokens\TokenException;

abstract class ApiController extends Controller {
  use HandlesApiResponse;
}

// Inside controller actions:
try {
  // ...
  return $this->renderSuccess(['id' => $id]);
} catch (ValidationException $e) {
  return $this->renderException('SchemaViolation', metadata: ['errors' => $e->errors()]);
} catch (TokenException|RapidException $e) {
  return $this->renderException($e);
}
```

---

## 2. HMAC API Tokens (`ApiTokenIssuer` / `ApiTokenVerifier`)

Verifies HS256 (or configured algorithm) JWTs with `kid` key lookup, `iat` freshness/clock-skew checks, and SHA-256 raw-body integrity (`api:hash`).

### Verifying Incoming Requests
`verify()` accepts a Laravel `Request` (reading `Authorization: Bearer <token>` or fallback `input('request')` and `$request->getContent()`) or explicit `($token, $rawBody)`:

```php
use SlimeSystems\Tokens\Api\ApiTokenVerifier;

$verifier = new ApiTokenVerifier(
  fetchSecret: fn(string $kid, array $header): ?string => ApiKey::where('kid', $kid)->value('secret'),
  maxAgeSeconds: 300,
  futureSkewSeconds: 30,
  hashAlgorithm: 'sha256',
  requireApiHash: true, // set false for body-less bearer tokens
  handleResult: fn(array $claims, array $header) => (object)['claims' => $claims, 'kid' => $header['kid']],
  allowedAlgorithms: ['HS256'],
);

$result = $verifier->verify($request);
```

* `$fetchSecret` can also be a static map `['kid-1' => $secret]`.
* Failures throw `SlimeSystems\Tokens\TokenException` (extends `RapidException`) with identifiers:
  * `TokenException::INVALID`
  * `TokenException::EXPIRED`
  * `TokenException::CLOCK_SKEW`
  * `TokenException::KEY_NOT_FOUND`
  * `TokenException::MISMATCHED_HASH`
  * `TokenException::SCHEMA_VIOLATION`

### Issuing Tokens (Clients / Tests)
```php
use SlimeSystems\Tokens\Api\ApiTokenIssuer;

$token = ApiTokenIssuer::issue(
  keyId: 'kid-1',
  secret: $secret,
  rawBody: $jsonBody,
  extraClaims: ['sub' => 'orders/show'],
);

// Or bind directly to an Illuminate Request:
$token = ApiTokenIssuer::issueForRequest('kid-1', $secret, $request, ['sub' => 'system/ping']);
```

---

## 3. Firebase ID Token Verification

Validates RS256 Google Firebase ID tokens with automatic X.509 certificate caching (`Cache-Control` / `Age` TTLs):

```php
use SlimeSystems\Tokens\Firebase\FirebaseVerifier;

// Bind as a singleton in AppServiceProvider to reuse KeyCache across requests
$verifier = new FirebaseVerifier(
  projectId: config('services.firebase.project_id'),
  // Optional: issuer:, keyCache:, leewaySeconds: 30, handleResult:
);

$claims = $verifier->verify($idToken); // throws TokenException on invalid/expired/audience mismatch
$uid = $claims['sub'];
```

* In tests, inject `new KeyCache(httpFetcher: ...)` or call `$verifier->getKeyCache()->setKeys([$kid => $pem])` to avoid network calls.

---

## 4. PASETO `v4.local` State & Continuation Tokens

Encrypted symmetric tokens (`v4.local`, authenticated with optional key ID in the footer and AEAD implicit assertions). Secrets are automatically normalized to 32 bytes (raw 32-byte key or SHA-256 digest of any string).

### `OpaqueToken` (Encrypted State Payloads)
```php
use SlimeSystems\Tokens\State\OpaqueToken;

$opaque = new OpaqueToken(
  secret: ['k1' => config('app.opaque_key_v1')], // string, array map, or fn(?string $kid): ?string
  defaultKeyId: 'k1',
);

$token = $opaque->encrypt(
  payload: ['ticket' => 'tk_123', 'tenant_id' => 10],
  keyId: 'k1',
  implicitAssertion: 'system-api', // optional string|array bound via PASETO v4 AEAD
);

$claims = $opaque->decrypt($token, implicitAssertion: 'system-api');
```

### `ContinuationToken` (Stateless Pagination Cursors)
Requires a `$subject` on both `issue()` and `decode()` so a cursor issued for one endpoint cannot be replayed on another:

```php
use SlimeSystems\Tokens\State\ContinuationToken;

$cursors = new ContinuationToken(['k1' => $secret], defaultKeyId: 'k1');

$cursorToken = $cursors->issue('orders/stream', [
  'tenant_id' => 10,
  'from' => '0195...',
  'inclusive' => false,
]);

// $expectedSubject is required and must match the issued subject
$cursor = $cursors->decode($cursorToken, 'orders/stream');
```
