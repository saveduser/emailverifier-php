<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/EmailVerifier.php';
require_once __DIR__ . '/../src/functions.php';

use Anclp\EmailVerifier\EmailVerifier;
use function Anclp\EmailVerifier\summarize_verification;
use function Anclp\EmailVerifier\verify_email;
use function Anclp\EmailVerifier\verify_email_batch;
use function Anclp\EmailVerifier\verify_email_batch_detailed;
use function Anclp\EmailVerifier\verify_email_batch_summary;
use function Anclp\EmailVerifier\verify_email_code;

function assertSameValue(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $prefix = $message !== '' ? "{$message}: " : '';
        throw new RuntimeException(
            $prefix . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

$localVectorsPath = __DIR__ . '/vectors.json';
$monorepoVectorsPath = dirname(__DIR__, 2) . '/contract_tests/vectors.json';
$vectorsPath = is_file($localVectorsPath) ? $localVectorsPath : $monorepoVectorsPath;
if (!is_file($vectorsPath)) {
    throw new RuntimeException("Contract vectors not found at {$localVectorsPath} or {$monorepoVectorsPath}");
}
$vectors = json_decode((string) file_get_contents($vectorsPath), true, 512, JSON_THROW_ON_ERROR);

$verifier = new EmailVerifier();

$tests = [
    'single verification returns boolean and raw code' => static function () use ($verifier, $vectors): void {
        foreach ($vectors['singleInvalidSyntax'] as $invalid) {
            assertSameValue(false, $verifier->verifyEmail($invalid), "verifyEmail({$invalid})");
            assertSameValue(0, $verifier->verifyEmailCode($invalid), "verifyEmailCode({$invalid})");
            assertSameValue(false, verify_email($invalid), "verify_email({$invalid})");
            assertSameValue(0, verify_email_code($invalid), "verify_email_code({$invalid})");
        }
    },
    'empty batch returns empty array' => static function () use ($verifier): void {
        assertSameValue([], $verifier->verifyEmailsBatch([]));
        assertSameValue([], $verifier->verifyEmailsBatchDetailed([]));
        assertSameValue([], verify_email_batch([]));
        assertSameValue([], verify_email_batch_detailed([]));
    },
    'invalid syntax batch preserves order and schema with and without options' => static function () use ($verifier, $vectors): void {
        $inputs = $vectors['invalidSyntaxBatch'];
        $snakeOptions = [
            'workers' => 2,
            'timeout_ms' => 500,
            'max_retries' => 0,
            'retry_delay_ms' => 10,
            'batch_timeout_ms' => 5000,
        ];

        foreach ([null, $vectors['batchOptions'], $snakeOptions] as $opts) {
            $booleans = $verifier->verifyEmailsBatch($inputs, $opts);
            assertSameValue(array_fill(0, count($inputs), false), $booleans);
            assertSameValue($booleans, verify_email_batch($inputs, $opts));

            $detailed = $verifier->verifyEmailsBatchDetailed($inputs, $opts);
            assertSameValue(count($inputs), count($detailed));

            foreach ($detailed as $idx => $item) {
                assertSameValue($inputs[$idx], $item['email']);
                assertSameValue(false, $item['isSyntaxValid']);
                assertSameValue(false, $item['domainExists']);
                assertSameValue(false, $item['hasMXRecords']);
                assertSameValue(false, $item['isValid']);
                assertSameValue('invalid_syntax', $item['status']);
            }

            $expectedSummary = [
                'total' => count($inputs),
                'valid' => 0,
                'invalid' => count($inputs),
                'inconclusive' => 0,
                'byStatus' => ['invalid_syntax' => count($inputs)],
            ];
            assertSameValue($expectedSummary, $verifier->verifyEmailsBatchSummary($inputs, $opts));
            assertSameValue($expectedSummary, verify_email_batch_summary($inputs, $opts));
        }
    },
    'summarizeVerification aggregates all statuses consistently' => static function () use ($vectors): void {
        $summary = EmailVerifier::summarizeVerification($vectors['summarySample']['results']);
        assertSameValue($vectors['summarySample']['expectedSummary'], $summary);
        assertSameValue($vectors['summarySample']['expectedSummary'], summarize_verification($vectors['summarySample']['results']));
    },
    'invalid options throw InvalidArgumentException' => static function () use ($verifier): void {
        $threw = false;
        try {
            $verifier->verifyEmailsBatch(['bad'], [0 => 'invalid-key']);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        assertSameValue(true, $threw, 'Expected InvalidArgumentException for positional options array');
    },
];

$failures = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "PASS: {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        fwrite(STDERR, "FAIL: {$name}: {$e->getMessage()}\n");
    }
}

echo sprintf("Ran %d tests (%d failed)\n", count($tests), $failures);
exit($failures > 0 ? 1 : 0);
