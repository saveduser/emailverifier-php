# anclp/email-verifier (PHP)

High-performance domain-level email verification for PHP 8.1+, powered by the Go native shared library via PHP FFI.

> **Scope:** verifies **domain-level DNS mail routing** (syntax, domain existence, MX records, and SMTP implicit-MX A/AAAA fallback). It does **not** prove that an individual mailbox exists.

## Requirements

- PHP `>= 8.1`
- `ext-ffi` (with `ffi.enable=true` in CLI/FPM, or preloaded in `php.ini`)
- `ext-json`
- Native shared library (`libverifier-<os>-<arch>.<ext>` or `libverifier.<ext>`) placed in `php/` or `php/bin/`
- `ext-zip` (only required to run `tests/ThroughputTest.php`)

## Installation

Install via Composer (distributed from the read-only mirror repository `https://github.com/saveduser/emailverifier-php` with prebuilt multi-arch native binaries included):

```bash
composer require anclp/email-verifier
```

Or require the source files directly from the monorepo without Composer:

```php
require_once __DIR__ . '/php/src/EmailVerifier.php';
require_once __DIR__ . '/php/src/functions.php';
```

## Usage

### Object-oriented API

```php
<?php

use Anclp\EmailVerifier\EmailVerifier;

$verifier = new EmailVerifier();

// Single check (returns bool; inconclusive DNS/timeout errors map to false)
$isValid = $verifier->verifyEmail('user@example.com');

// Raw status code: 1 = valid, 0 = definitive failure, -1 = inconclusive
$code = $verifier->verifyEmailCode('user@example.com');

// Batch verification (booleans, in input order)
$emails = [
    'valid@gmail.com',
    'typo@gmailll.com',
    'fake@nonexistent-domain.invalid',
];
$booleans = $verifier->verifyEmailsBatch($emails);

// Structured results with optional tuning
$detailed = $verifier->verifyEmailsBatchDetailed($emails, [
    'workers' => 20,
    'timeoutMs' => 3000,
    'maxRetries' => 3,
    'retryDelayMs' => 100,
    'batchTimeoutMs' => 60000,
]);

// Summary counts and status histogram
$summary = $verifier->verifyEmailsBatchSummary($emails);
```

### Procedural helper API

```php
<?php

use function Anclp\EmailVerifier\verify_email;
use function Anclp\EmailVerifier\verify_email_batch;
use function Anclp\EmailVerifier\verify_email_batch_detailed;
use function Anclp\EmailVerifier\verify_email_batch_summary;

$isValid = verify_email('user@example.com');
$detailed = verify_email_batch_detailed(['user@example.com', 'bad-email']);
$summary = verify_email_batch_summary(['user@example.com', 'bad-email']);
```

## Options

Batch methods accept an optional associative array with either `camelCase` or `snake_case` keys:

| Key | Snake Case | Default | Meaning |
| --- | --- | --- | --- |
| `workers` | `workers` | `20` | Maximum concurrent domain lookups |
| `timeoutMs` | `timeout_ms` | `3000` | Single DNS lookup timeout (ms) |
| `maxRetries` | `max_retries` | `3` | Retries after first attempt (`0` disables) |
| `retryDelayMs` | `retry_delay_ms` | `100` | Base exponential backoff delay (ms) |
| `batchTimeoutMs` | `batch_timeout_ms` | `60000` | Whole-batch timeout cap (ms) |

## Building the native library locally

On Linux, build the shared library directly into `php/`:

```bash
CGO_ENABLED=1 go build -C go -o ../php/libverifier.so -buildmode=c-shared .
```

`EmailVerifier::resolveLibraryPath()` checks `libverifier-<os>-<arch>.<ext>` (and `bin/libverifier-<os>-<arch>.<ext>`) before falling back to `libverifier.<ext>`.

## Testing

Run the offline contract tests:

```bash
cd php
php tests/ContractTest.php
```

Run the throughput benchmark (defaults to 10,000 emails across 100 unique domains):

```bash
cd php
php tests/ThroughputTest.php
# or override [email_count] [unique_domains]:
php tests/ThroughputTest.php 10000 100
```
