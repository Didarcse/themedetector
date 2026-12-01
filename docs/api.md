# Public API v1 — Website Detection

> **Status:** Implemented (Sprint 52)
> **Project:** ThemeDetectorTool v2 · **Framework:** Kernel Framework v1
> **Runtime:** PHP 8.2 · **Code style:** PSR-12 · **Analysis:** PHPStan Level MAX · **Testing:** PHPUnit 11
> **Base path:** `/api/v1` · **Schema version:** `v1`

This document is the canonical contract for the public website detection API. It
describes the endpoint, authentication, the request and response schemas, error
codes, rate limiting, caching, and the security behaviour of the outbound HTTP
boundary. Everything described here is implemented; nothing is speculative.

---

## 1. Overview

The public API exposes the existing website detection pipeline over JSON. A
single endpoint, `POST /api/v1/detect`, accepts a target URL and returns the
whitelisted detection report: detected CMS, theme, plugins, technologies, and
confidence scores.

The API is a **boundary only**. It reuses `App\Services\WebsiteReportAnalyzer` —
the exact same analyzer the web `/detect` page uses — so it inherits the Sprint 49
SSRF protection with no second HTTP client. The API never re-implements
detection, extraction, or parsing logic.

### Design principles

- **Same pipeline, new boundary.** One analyzer, two front-ends (web + API).
- **Whitelist-only responses.** The response contains only fields the schema
  explicitly lists. Raw HTML context, response headers, engine metadata, and
  error `source`/`context` are deliberately unreachable.
- **No CORS headers.** The API does not emit `Access-Control-Allow-*` headers.
  It is a server-to-server endpoint, not a browser-facing one.
- **Stateless boundary.** The controller holds no request or session state; the
  current `Request` is resolved from the container at invocation time, exactly
  like `DetectionController`.

---

## 2. Endpoint

```
POST /api/v1/detect
Content-Type: application/json
Authorization: Bearer <api-key>        (required when API_KEYS is configured)
```

Request body:

```json
{
    "url": "https://example.com"
}
```

- The `url` field is the only allowed field. **Unknown fields are rejected** so
  the API surface stays stable.
- A scheme-less host is inferred as `https://` (mirroring the web analyzer).
- The maximum URL length is **2048 characters**.
- The request body is capped at **16 KiB**. A larger body is rejected with
  `413 payload_too_large` before any processing (see §5).

### Curl example

```bash
curl -X POST https://themedetectortool.com/api/v1/detect \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer your-api-key" \
  -d '{"url":"example.com"}'
```

---

## 3. Authentication

Authentication is **Bearer-token based**. The key is read only from the
`Authorization` header; it is never accepted from the query string and never
logged.

Keys are configured through the environment (the git-ignored `.env` file):

| Variable   | Meaning                                             | Example |
|------------|-----------------------------------------------------|---------|
| `API_KEYS` | Comma-separated list of accepted keys (preferred).  | `k1,k2,k3` |
| `API_KEY`  | Single accepted key (fallback).                     | `solo-key` |

Both variables may be set; the accepted set is the union.

| Request state                                                        | Behaviour                                        |
|----------------------------------------------------------------------|--------------------------------------------------|
| `API_KEYS`/`API_KEY` **set**, `Authorization` missing                | `401 unauthorized`                                |
| `API_KEYS`/`API_KEY` **set**, `Authorization` present but invalid    | `401 unauthorized`                                |
| `API_KEYS`/`API_KEY` **set**, `Authorization: Bearer <valid key>`    | Request proceeds on the **keyed** rate-limit tier |
| No keys configured, `Authorization` missing                          | Request proceeds on the **anonymous** tier        |
| No keys configured, `Authorization` present                          | Still `401` (an invalid credential is never ignored) |

> **Open tier.** When no keys are configured the API runs open, protected only by
> the per-IP rate limit. Configure keys in production.

---

## 4. Request validation

The validator is strict and deterministic. The body is decoded with
`json_decode(..., true)` and then checked in two stages: first whether it is a
JSON object at all, then whether that object satisfies the `url` schema. This
produces four distinct classes of validation outcome:

1. **Malformed JSON** — the body cannot be decoded as JSON at all.
2. **Non-object JSON** — the body decodes to a JSON array, a scalar, or `null`.
3. **Object missing `url`** — the body is a genuine JSON object but has no
   `url` member.
4. **Object with an invalid `url`** — the object has a `url` member that fails
   one of the schema checks below.

| Condition                                               | Status | Error code          |
|---------------------------------------------------------|--------|---------------------|
| `Content-Type` is not `application/json`                | 415    | `unsupported_media_type` |
| Body is larger than 16 KiB                               | 413    | `payload_too_large` |
| Body is malformed JSON (cannot be decoded)              | 400    | `invalid_json`      |
| Body decodes to a non-object JSON value (`null`, a scalar, or a JSON array) | 422 | `body_not_object` |
| Body is an empty JSON object `{}`                       | 422    | `body_not_object`   |
| Body contains an unknown field                          | 422    | `unknown_field`     |
| Object has no `url` member                              | 422    | `url_required`      |
| `url` is not a string                                   | 422    | `url_invalid_type`  |
| `url` is empty after trimming                           | 422    | `url_empty`         |
| `url` exceeds 2048 characters                           | 422    | `url_too_long`      |
| `url` is not a valid http(s) URL                        | 422    | `url_invalid_format`|

> **Empty object vs missing `url`.** Because the body is decoded as a PHP
> array, the empty JSON object `{}` becomes an empty array, which the
> validator treats as a non-object body and rejects with `422 body_not_object`
> — not `url_required`. The `url_required` code is only produced when the body
> is a genuine object with at least one named field that lacks the `url`
> member, e.g. `{"foo":"bar"}` yields both `unknown_field` and `url_required`.

> A scheme-less value is normalised before validation (see §2) by inferring
> `https://`, mirroring the existing analyzer. Only `http` and `https` schemes
> are accepted; any other explicit scheme (`ftp`, `file`, `gopher`, ...) is
> rejected with `422 url_invalid_format` at the API boundary, before the
> detection pipeline is ever invoked.

---

## 5. Response contract

Every response is a JSON envelope with the fixed top-level shape:

```json
{
    "schemaVersion": "v1",
    "requestId": "<32 hex chars>",
    "success": true,
    "data": { ... },
    "errors": []
}
```

- `schemaVersion` is always `"v1"`.
- `requestId` is a fresh, random 32-character hex string per request. It is
  regenerated on cache hits too, so it can never leak cache state.
- On success `data` holds the report and `errors` is an empty array.
- On request/analysis failure `data` is `null` and `errors` is a list of
  `{"code": "...", "message": "..."}` objects.

### 5.1 Success response (`200`)

```json
{
    "schemaVersion": "v1",
    "requestId": "f2a1...",
    "success": true,
    "data": {
        "website": {
            "url": "https://example.com",
            "finalUrl": "https://example.com",
            "statusCode": 200
        },
        "cms": "WordPress",
        "cmsConfidence": 55,
        "theme": {
            "name": "Twenty Twenty-Five",
            "version": "1.0",
            "author": "the WordPress team"
        },
        "plugins": ["contact-form-7"],
        "technologies": [
            { "name": "WordPress", "confidence": 55 }
        ],
        "detectionConfidence": 55,
        "detectionTimeMs": 1234
    },
    "errors": []
}
```

Field semantics:

| Field                 | Type                       | Meaning |
|-----------------------|----------------------------|---------|
| `website.url`         | string                     | The normalised submitted URL. |
| `website.finalUrl`    | string                     | The final URL after redirects. |
| `website.statusCode`  | int                        | The HTTP status of the final response. |
| `cms`                 | string                     | The detected CMS, or `""` when none. |
| `cmsConfidence`       | int (0–100)                | CMS confidence. |
| `theme`               | object/null                | Extracted theme; `null` when none. |
| `theme.name`          | string                     | Theme name. |
| `theme.version`       | string/null                | Theme version. |
| `theme.author`        | string/null                | Theme author. |
| `plugins`             | list<string>               | Detected plugin names in display order. |
| `technologies`        | list<{name, confidence}>   | Detected technologies and their confidence. |
| `detectionConfidence` | int (0–100)                | Highest confidence across detection/extraction. |
| `detectionTimeMs`     | int                        | Total analysis time in milliseconds. |

### 5.2 Error response (request/validation errors)

```json
{
    "schemaVersion": "v1",
    "requestId": "f2a1...",
    "success": false,
    "data": null,
    "errors": [
        { "code": "unknown_field", "message": "Unknown field [callback] is not allowed." },
        { "code": "url_required", "message": "The \"url\" field is required." }
    ]
}
```

### 5.3 Error response (analysis errors)

Analysis failures keep **HTTP 200** and express the failure in the envelope.
Only the whitelisted codes `invalid_url` and `transport_failure` are ever
exposed; any internal code is mapped to `analysis_failed`. Error entries expose
`code` and `message` **only** — never `source` or `context`.

```json
{
    "schemaVersion": "v1",
    "requestId": "f2a1...",
    "success": false,
    "data": null,
    "errors": [
        { "code": "transport_failure", "message": "The website could not be reached. Please check the URL and try again." }
    ]
}
```

### 5.4 HTTP status summary

| Status | Meaning |
|--------|---------|
| 200    | Detection completed, or analysis failed (see §5.3). |
| 400    | Malformed JSON body. |
| 401    | Missing or invalid API key. |
| 413    | Request body exceeds the 16 KiB maximum. |
| 415    | Wrong `Content-Type`. |
| 422    | Schema/validation error. |
| 429    | Rate limit exceeded, or server busy. |

---

## 6. Rate limiting

Rate limiting is a **fixed-window counter** per identity, persisted to the local
filesystem under exclusive file locks. Identifiers are `sha256`-hashed before
they touch the filesystem, so raw API keys never appear in file names or
contents.

Two independent tiers:

| Tier        | Identity          | Default limit | Default window |
|-------------|-------------------|---------------|----------------|
| Anonymous   | Client IP         | 10            | 900 s (15 min) |
| Keyed       | Validated API key | 60            | 3600 s (1 h)   |

- **Only `REMOTE_ADDR` is trusted** for the anonymous tier; forwarded headers are
  ignored so a client cannot spoof its identity.
- The tier is chosen after authentication: keyed requests never consume the
  anonymous budget and vice-versa.
- Every rate-limited API response carries `X-RateLimit-Limit` and
  `X-RateLimit-Remaining` for the applied tier. A denied API response additionally
  carries `Retry-After` (whole seconds until the window resets).

```
X-RateLimit-Limit: 10
X-RateLimit-Remaining: 0
Retry-After: 812
```

### Authentication rejection logging limit

Authentication rejection events (`api.auth.rejected`) have their own dedicated
fixed-window limiter. It is entirely independent of the two request limiters
above: separate storage (`storage/api/auth-log-limit`), namespace
(`api-auth-log`), and environment variables. One shared per-IP budget covers
all rejection reasons (`missing_api_key`, `invalid_authorization_scheme`, and
`invalid_api_key`), so changing the reason cannot reset it. Only `REMOTE_ADDR`
is used as the identity; `X-Forwarded-For` and other client-controlled headers
are ignored.

Defaults are `API_AUTH_LOG_LIMIT=10` events per `API_AUTH_LOG_WINDOW=900`
seconds. Throttling suppresses only the log event: the request still receives
the same `401`, authentication is never bypassed, and the normal API limiters
are untouched. No rate-limit headers are added to these `401` responses. If the
limiter storage fails, the event is still attempted and the authentication
response is unchanged (logging remains fail-open).

### Web `/detect` rate limit

The public web detection form (`POST /detect`) is covered by a **separate**
per-IP fixed-window limiter that is fully isolated from the API tiers above:
its own storage directory (`storage/web/rate-limit`), namespace, and
environment variables (`WEB_DETECT_LIMIT`, default `10`; `WEB_DETECT_WINDOW`,
default `900`). The limiter identifies clients by `REMOTE_ADDR` only; it does
not inspect `X-Forwarded-For` or any other forwarded header. Behind a reverse
proxy or CDN, configure the server or proxy so `REMOTE_ADDR` represents the
intended client identity (for example, by overwriting it at the trusted edge).
Do not trust arbitrary `X-Forwarded-For` values. A limited request renders the
report page's error state with HTTP `429` and a `Retry-After` header; detection
is not executed. The web limiter does not emit `X-RateLimit-*` headers; those
apply to the API tiers above.

Both `POST /loading` and `POST /detect` also require the per-session CSRF token
in the form body (`_token`). A missing, invalid, or expired token receives a
generic `403 Forbidden` **before** the web limiter or detection runs. Web HTML
responses that carry the token are sent with `Cache-Control: no-store` and
`Vary: Cookie`. The JSON API (`POST /api/v1/detect`) is CSRF-exempt and uses API
keys instead.

### Global concurrency guard

A single host-global guard caps simultaneous expensive detections across
**both** `POST /detect` and `POST /api/v1/detect`
(`DETECT_MAX_CONCURRENT`, default `10`, valid range `1`–`64`). The legacy
`API_MAX_CONCURRENT` is accepted only as a fallback when the canonical variable
is unset. Non-positive or out-of-range integers fall back to `10`; there is no
setting that disables the guard.

The guard creates one advisory lock file per slot under `storage/workload`.
Acquisition takes the first free slot with a non-blocking `flock`, so it is
atomic, never waits, and cannot exceed the hard limit. The slot is held until
the detection finishes and released in a `finally` block. If a worker crashes,
the operating system releases its lock automatically; no TTL reclaim is used,
so a live owner's slot can never be stolen.

#### Hard deployment requirements

The concurrency guard is supported only when all of the following hold:

- `storage/workload` **must be on a local filesystem with reliable `flock`
  support**. NFS, SMB/CIFS, generic network filesystems, and unsupported FUSE
  mounts are not supported.
- Lock files **must never be deleted, replaced, rotated, or cleaned** while any
  worker may be active. Recreating a slot file creates a new inode and can turn
  one logical slot into several independently lockable files.
- All workers **must use the same absolute storage path** and compatible
  filesystem permissions, including permission for the worker identity to
  create the directory and slot files.
- **Multi-host coordination is not provided.** With N independent hosts, the
  effective cluster cap is N × `DETECT_MAX_CONCURRENT`. Horizontal scaling
  requires a shared coordination store (future work).

The guard rejects a symlinked lock directory or slot file when PHP can detect
it. PHP cannot portably make path validation atomic with `fopen`, so the
no-replacement rule above is part of the safety contract, not an optional
maintenance detail.

When every slot is busy, the API returns `429 rate_limited` with the message
"The server is busy. Try again later." The web form renders its report page
with HTTP `429` and error code `workload_limit_reached`. If the lock directory
or any slot file cannot be opened, acquisition fails closed with the same
response instead of proceeding unbounded.

---

## 7. Caching

Successful reports are cached per normalised URL:

- **TTL:** `API_CACHE_TTL` seconds (default `300`, 5 minutes). Values are used
  as configured; the 5–15 minute span is a recommended operating range, not an
  enforced limit.
- **Key:** `sha256(schemaVersion + ":" + normalisedUrl)` — no user-controlled
  value reaches the filesystem path, so path traversal is impossible.
- **Scope:** the schema version is baked into every key, so a schema change
  never serves stale-shaped data.
- **Storage:** atomic writes (unique temp file + rename) under
  `storage/cache/api`. A failed read/write degrades silently to a miss.
- Error responses are **never** cached.
- Each cache hit returns a fresh `requestId` with the same `data`.

The cache is used by the API only; the web `/detect` page never reads it.

---

## 8. SSRF protection

The API reuses the Sprint 49 SSRF protection exactly: every outbound request
(main page, theme stylesheet downloads, CMS probe fan-out) goes through HTTP
clients that enforce `App\Modules\Http\UrlHostPolicy`, which resolves the target
host and **fails closed** against loopback, link-local, and private addresses
including encoded forms (`127.0.0.1`, `127.1`, `2130706433`, `0x7f000001`,
`[::ffff:127.0.0.1]`, etc.).

The regression suite runs a real PHP built-in fixture server on `127.0.0.1` and
asserts, for every unsafe URL form, that:

1. the API returns a `200` envelope with `success: false` and
   `errors[0].code = "transport_failure"`, and
2. the fixture server's hit log stays **empty** — no request ever reaches the
   internal host.

### DNS rebinding (TD-SSRF-01)

`UrlHostPolicy::resolveDestination()` resolves a hostname once per call, validates
every answer, and hands the resulting address set to both cURL transports. No DNS
answer is cached or reused across requests or redirect hops, so a redirect back
to the same hostname is resolved and pinned again. Each hop pins that set with
`CURLOPT_RESOLVE`, keeps the original hostname for Host, SNI and TLS
verification, disables environment proxies, uses fresh non-reusable
connections, and verifies the connected peer IP and port. Both cURL transports
independently re-validate every address with the production
`PublicAddressValidator` before creating a handle, so a destination constructed
by a loopback-capable test validator is rejected by default. Redirects are
manual and each target is independently resolved, validated, and pinned. There
is no production switch that permits loopback or private destinations.

Destination construction is centralised in the final
`ProductionDestinationFactory`, which has no validator parameter and no
configuration hook. It always calls `ResolvedDestination::fromProductionPolicy()`,
which hardcodes `PublicAddressValidator::instance()`. `NativeCurlAdapter`,
`CurlFactory`, `HttpClient`, `CurlHttpClient`, `UrlHostPolicy`, and
`CurlPinning::assertPublicAddresses()` likewise expose no validator-injection
parameter. An injected DNS resolver supplies candidate addresses only; the
fixed public-address validator still rejects loopback, private, link-local,
and reserved answers. No environment variable or dependency-injection option
can weaken that policy.

The `ipLiteral` flag is checked against the host rather than trusted: a
hostname cannot be declared an IP literal to omit `CURLOPT_RESOLVE`, an IP
host cannot be declared a hostname, and a literal host must appear in the
validated address set. The stored flag is derived from the host itself.

PHP visibility is not an absolute in-process security boundary. A caller with
reflection can still bypass a private constructor, and the test-only
`Tests\Support\LoopbackDestinationFactory` does exactly that to build local
fixture destinations. That factory lives under `autoload-dev` and is never used
by production code, but the guarantee here is architectural — no production
API accepts a custom validator — not a process-level sandbox against
deliberately malicious in-process code.

IPv6 transition-address bypasses (NAT64, IPv4-translated, 6to4, Teredo,
ISATAP) are tracked separately as TD-SSRF-02 and are addressed by the address
validator; DNS pinning alone does not solve them.

`PublicAddressValidator` classifies IPv6 addresses against the current IANA
[IPv6 Special-Purpose Address Registry](https://www.iana.org/assignments/iana-ipv6-special-registry/iana-ipv6-special-registry.xhtml)
(last updated 2025-10-09). Generic candidates are accepted only inside the
IANA global-unicast range `2000::/3`; space such as `4000::/3`, the
`100::/64` discard-only block, the dummy prefix at `100:0:0:1::/64`, and
local-use NAT64 `64:ff9b:1::/48` is rejected. Prefixes whose IANA
"Globally Reachable" field is false are also rejected, including
`2001:db8::/32`, `3fff::/20`, and `5f00::/16` (SRv6 SIDs).

The parent `2001::/23` IETF Protocol Assignments entry is marked not globally
reachable "unless allowed by a more specific allocation." The validator
therefore allows only its specifically globally reachable entries (the
`2001:1::1/128`–`2001:1::3/128` anycasts, `2001:3::/32`, `2001:4:112::/48`,
`2001:20::/28`, and `2001:30::/28`) and rejects the rest of that parent
allocation; it does not blanket-block the whole `/23`.

Narrow embedded-IPv4 transition exceptions remain intentionally supported:
well-known NAT64 `64:ff9b::/96`, IPv4-mapped and IPv4-translated forms, 6to4,
Teredo, and ISATAP are accepted only when their embedded IPv4 address is
public. Deprecated IPv4-compatible IPv6 (`::/96`) is not an exception and is
rejected because it is outside `2000::/3`. The policy and pinning layers do
not fold `::/96` to dotted quad either; only IPv4-mapped IPv6 is folded, and
every canonical address is still checked by the validator. Local-use NAT64 is
not one of those exceptions either. This is a deliberate compatibility change
from the earlier permissive fallback, which accepted any unrecognised IPv6
address outside the special-case list.

---

## 9. Configuration reference

All configuration is environment-based and loaded from the git-ignored `.env`
file (existing `vlucas/phpdotenv` is used; no new dependency). Values are read
by the `bootstrap/app.php` container wiring.

| Variable               | Default | Meaning |
|------------------------|---------|---------|
| `API_KEYS`             | —       | Comma-separated accepted API keys. |
| `API_KEY`              | —       | Single accepted API key (fallback). |
| `API_ANON_LIMIT`       | `10`    | Anonymous per-IP requests per window. |
| `API_ANON_WINDOW`      | `900`   | Anonymous window in seconds. |
| `API_KEYED_LIMIT`      | `60`    | Per-key requests per window. |
| `API_KEYED_WINDOW`     | `3600`  | Keyed window in seconds. |
| `API_AUTH_LOG_LIMIT`   | `10`    | `api.auth.rejected` events per trusted client IP per window. |
| `API_AUTH_LOG_WINDOW`  | `900`   | Auth rejection logging window in seconds. |
| `API_CACHE_TTL`        | `300`   | Analysis cache TTL in seconds. |
| `DETECT_MAX_CONCURRENT` | `10`   | Host-global cap on simultaneous web + API detections (`1`–`64`). |
| `API_MAX_CONCURRENT`   | `10`    | Legacy fallback for `DETECT_MAX_CONCURRENT`; cannot disable the guard. |
| `WEB_DETECT_LIMIT`     | `10`    | Web `/detect` per-IP requests per window. |
| `WEB_DETECT_WINDOW`    | `900`   | Web `/detect` window in seconds. |
| `HTTP_MAX_RESPONSE_BYTES` | `5242880` | Outbound HTTP response-body size cap in bytes (5 MiB). Applied to every fetched resource across both HTTP clients; oversized responses fail closed as a transport failure. |
| `HTTP_MAX_HEADER_BYTES` | `65536` | Outbound HTTP response-header size cap in bytes (64 KiB). Applied per HTTP hop across both HTTP clients; oversized header regions fail closed as a transport failure. |
| `Request::DEFAULT_MAX_BODY_BYTES` (constant) | `16384` | Inbound API request-body cap in bytes (16 KiB). A fixed application constant, not environment-configurable. Oversized bodies fail closed with `413 payload_too_large` (see §4). |

Numeric rate-limit, cache, and concurrency values must be integers; invalid
non-integer values throw `InvalidArgumentException` when the affected service
is first resolved, which currently surfaces as a generic HTTP 500 on the first
request that uses that service. Concurrency values outside `1`–`64` (including
`0`) fall back to the safe default of `10` instead of disabling the guard.

An example is provided in `.env.example`.

---

## 10. Deployment limitations

- **Single host for concurrency.** `storage/workload` uses local advisory file
  locks shared by every PHP worker on the same host. It is host-global, not
  cluster-global, and multi-host coordination is not provided. The hard
  deployment requirements in the global concurrency guard section are mandatory;
  with N hosts the effective cap is still N × `DETECT_MAX_CONCURRENT`.
- **Single instance for counters/cache.** Rate-limit counters and the cache are
  local-filesystem based and accurate for one application instance only.
- **Storage directory.** The API writes under `storage/api/*` and
  `storage/cache/api`; the auth rejection logging limiter writes separate
  counters under `storage/api/auth-log-limit`. The web `/detect` limiter writes
  its counters under `storage/web/rate-limit`. The process must be able to
  create those directories.
- **No CORS.** Browsers calling the endpoint directly will be subject to
  same-origin policy; use a server-to-server client.

---

## 11. Scope and non-goals

Implemented:

- `POST /api/v1/detect` with the contract above.

Not implemented in this release:

- Additional endpoints, `GET` detection, response formats other than JSON.
- CORS headers, API-key management UI, key rotation endpoint.
- Multi-instance rate limiting or shared cache.

---

## 12. Validation

- `vendor/bin/phpunit --testsuite tests` — full suite green.
- `vendor/bin/phpstan analyse` — Level MAX, no errors over `app/` and `tests/`.
- `vendor/bin/phpcs` — PSR-12 clean.
- `composer validate --strict` and `composer audit` — clean.
