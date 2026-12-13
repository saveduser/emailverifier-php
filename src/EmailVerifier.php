<?php

declare(strict_types=1);

namespace Anclp\EmailVerifier;

use FFI;
use FFI\CData;
use FFI\Exception as FFIException;
use InvalidArgumentException;
use RuntimeException;

final class EmailVerifier
{
    /**
     * Statuses that mean "we could not decide", as opposed to "definitely invalid".
     *
     * @var list<string>
     */
    public const INCONCLUSIVE_STATUSES = ['dns_failure', 'timeout', 'cancelled'];

    private const OPTION_KEY_MAP = [
        'workers' => 'workers',
        'timeoutMs' => 'timeoutMs',
        'timeout_ms' => 'timeoutMs',
        'maxRetries' => 'maxRetries',
        'max_retries' => 'maxRetries',
        'retryDelayMs' => 'retryDelayMs',
        'retry_delay_ms' => 'retryDelayMs',
        'batchTimeoutMs' => 'batchTimeoutMs',
        'batch_timeout_ms' => 'batchTimeoutMs',
        'checkDisposable' => 'checkDisposable',
        'check_disposable' => 'checkDisposable',
        'disposableDomains' => 'disposableDomains',
        'disposable_domains' => 'disposableDomains',
    ];

    private FFI $ffi;
    private bool $hasOptionsExport;
    private bool $hasFreeCString;

    public function __construct(?string $libraryPath = null)
    {
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('The PHP FFI extension (ext-ffi) is required.');
        }

        $resolvedPath = $libraryPath ?? self::resolveLibraryPath();
        if (!is_file($resolvedPath)) {
            throw new RuntimeException("Native library not found at: {$resolvedPath}");
        }

        $baseDeclarations = <<<'C'
            int Verify(const char *cEmail);
            void *VerifyBatch(const char *cJsonEmails);
        C;

        // Try binding current symbols first, falling back gracefully for older builds.
        $candidates = [
            [
                'code' => $baseDeclarations . "\nvoid *VerifyBatchWithOptions(const char *cJsonEmails, const char *cJsonOptions);\nvoid FreeCString(void *ptr);",
                'hasOptions' => true,
                'hasFreeCString' => true,
            ],
            [
                'code' => $baseDeclarations . "\nvoid FreeCString(void *ptr);",
                'hasOptions' => false,
                'hasFreeCString' => true,
            ],
            [
                'code' => $baseDeclarations . "\nvoid FreeResult(void *ptr);",
                'hasOptions' => false,
                'hasFreeCString' => false,
            ],
        ];

        $lastException = null;
        foreach ($candidates as $candidate) {
            try {
                $this->ffi = FFI::cdef($candidate['code'], $resolvedPath);
                $this->hasOptionsExport = $candidate['hasOptions'];
                $this->hasFreeCString = $candidate['hasFreeCString'];
                return;
            } catch (FFIException $e) {
                $lastException = $e;
            }
        }

        throw new RuntimeException(
            "Failed to load native library at {$resolvedPath}: " . ($lastException?->getMessage() ?? 'unknown error'),
            0,
            $lastException
        );
    }

    public static function resolveLibraryPath(): string
    {
        $baseDir = dirname(__DIR__);
        $osName = match (PHP_OS_FAMILY) {
            'Windows' => 'windows',
            'Darwin' => 'darwin',
            default => 'linux',
        };
        $ext = match ($osName) {
            'windows' => 'dll',
            'darwin' => 'dylib',
            default => 'so',
        };

        $machine = strtolower(php_uname('m'));
        $archName = match ($machine) {
            'x86_64', 'amd64' => 'x64',
            'arm64', 'aarch64' => 'arm64',
            default => $machine,
        };

        $candidates = [
            "{$baseDir}/libverifier-{$osName}-{$archName}.{$ext}",
            "{$baseDir}/bin/libverifier-{$osName}-{$archName}.{$ext}",
            "{$baseDir}/libverifier.{$ext}",
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException(
            "Native library not found for {$osName}-{$archName}. Looked in:\n  - "
            . implode("\n  - ", $candidates)
        );
    }

    /**
     * Return true only when domain-level verification passed.
     * Inconclusive results (-1) map to false; use verifyEmailCode() to inspect raw codes.
     */
    public function verifyEmail(string $email): bool
    {
        return $this->ffi->Verify($email) === 1;
    }

    /**
     * Return raw native status code: 1 valid, 0 definitive invalid, -1 inconclusive.
     */
    public function verifyEmailCode(string $email): int
    {
        return (int) $this->ffi->Verify($email);
    }

    /**
     * Return domain-level validity for each address, preserving input order.
     *
     * @param list<string> $emails
     * @param array<string, int>|null $options
     * @return list<bool>
     */
    public function verifyEmailsBatch(array $emails, ?array $options = null): array
    {
        return array_map(
            static fn(array $result): bool => (bool) ($result['isValid'] ?? false),
            $this->verifyEmailsBatchDetailed($emails, $options)
        );
    }

    /**
     * Return structured verification results for each address.
     *
     * @param list<string> $emails
     * @param array<string, int>|null $options
     * @return list<array<string, mixed>>
     */
    public function verifyEmailsBatchDetailed(array $emails, ?array $options = null): array
    {
        $payload = json_encode(array_values($emails), JSON_THROW_ON_ERROR);
        $normalizedOptions = self::normalizeBatchOptions($options);

        if ($normalizedOptions === null) {
            $ptr = $this->ffi->VerifyBatch($payload);
        } else {
            if (!$this->hasOptionsExport) {
                throw new RuntimeException(
                    'Loaded native library does not export VerifyBatchWithOptions; rebuild libverifier to pass options.'
                );
            }
            $optionsPayload = json_encode($normalizedOptions, JSON_THROW_ON_ERROR);
            $ptr = $this->ffi->VerifyBatchWithOptions($payload, $optionsPayload);
        }

        if ($ptr === null || FFI::isNull($ptr)) {
            throw new RuntimeException('VerifyBatch returned a null pointer.');
        }

        try {
            $raw = FFI::string($this->ffi->cast('char *', $ptr));
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new RuntimeException('VerifyBatch did not return a JSON array.');
            }
            return $decoded;
        } finally {
            $this->freeNativeString($ptr);
        }
    }

    /**
     * Verify a batch and return totals plus a status histogram.
     *
     * @param list<string> $emails
     * @param array<string, int>|null $options
     * @return array<string, mixed>
     */
    public function verifyEmailsBatchSummary(array $emails, ?array $options = null): array
    {
        return self::summarizeVerification($this->verifyEmailsBatchDetailed($emails, $options));
    }

    /**
     * Aggregate detailed results into totals and a status histogram.
     *
     * @param list<array<string, mixed>> $results
     * @return array<string, mixed>
     */
    public static function summarizeVerification(array $results): array
    {
        $byStatus = [];
        $valid = 0;

        foreach ($results as $result) {
            $status = (string) ($result['status'] ?? '');
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            if (!empty($result['isValid'])) {
                $valid++;
            }
        }

        $inconclusive = 0;
        foreach (self::INCONCLUSIVE_STATUSES as $status) {
            $inconclusive += $byStatus[$status] ?? 0;
        }

        $total = count($results);
        return [
            'total' => $total,
            'valid' => $valid,
            'invalid' => $total - $valid,
            'inconclusive' => $inconclusive,
            'byStatus' => $byStatus,
        ];
    }

    /**
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>|null
     */
    private static function normalizeBatchOptions(?array $options): ?array
    {
        if ($options === null || $options === []) {
            return null;
        }

        $normalized = [];
        foreach ($options as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Batch options must be an associative array with string keys.');
            }
            if ($value === null || !isset(self::OPTION_KEY_MAP[$key])) {
                continue;
            }
            $mapped = self::OPTION_KEY_MAP[$key];
            if ($mapped === 'checkDisposable') {
                if (!is_bool($value)) {
                    throw new InvalidArgumentException("Option '{$key}' must be a boolean.");
                }
                $normalized[$mapped] = $value;
            } elseif ($mapped === 'disposableDomains') {
                if (!is_array($value)) {
                    throw new InvalidArgumentException("Option '{$key}' must be an array of strings.");
                }
                $normalized[$mapped] = array_values(array_map('strval', $value));
            } else {
                if (!is_int($value)) {
                    throw new InvalidArgumentException("Option '{$key}' must be an integer.");
                }
                $normalized[$mapped] = $value;
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    private function freeNativeString(CData $ptr): void
    {
        if ($this->hasFreeCString) {
            $this->ffi->FreeCString($ptr);
            return;
        }
        $this->ffi->FreeResult($ptr);
    }
}
