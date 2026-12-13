<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/EmailVerifier.php';

use Anclp\EmailVerifier\EmailVerifier;

const DATASET_URL = 'https://s3-us-west-1.amazonaws.com/umbrella-static/top-1m.csv.zip';

function parsePositiveInt(mixed $raw, int $fallback): int
{
    if ($raw === null || $raw === '' || $raw === false) {
        return $fallback;
    }
    $val = filter_var($raw, FILTER_VALIDATE_INT);
    return ($val !== false && $val >= 1) ? $val : $fallback;
}

/**
 * @return list<string>
 */
function fetchDomains(int $limit): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('The PHP zip extension (ext-zip) is required to run ThroughputTest.');
    }

    $payload = @file_get_contents(DATASET_URL);
    if ($payload === false) {
        throw new RuntimeException('Failed to download dataset from ' . DATASET_URL);
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'umbrella-');
    if ($tmpFile === false) {
        throw new RuntimeException('Failed to create temporary file.');
    }

    try {
        file_put_contents($tmpFile, $payload);
        $zip = new ZipArchive();
        if ($zip->open($tmpFile) !== true) {
            throw new RuntimeException('Failed to open zip archive.');
        }

        $csvContent = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false && str_ends_with($name, '.csv')) {
                $csvContent = $zip->getFromIndex($i);
                break;
            }
        }
        $zip->close();

        if ($csvContent === false) {
            throw new RuntimeException('zip: no .csv entry found');
        }

        $domains = [];
        $seen = [];
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csvContent);
        rewind($stream);

        while (($record = fgetcsv($stream)) !== false) {
            if (count($record) < 2) {
                continue;
            }
            $domain = strtolower(trim((string) $record[1]));
            if ($domain === '' || isset($seen[$domain])) {
                continue;
            }
            $seen[$domain] = true;
            $domains[] = $domain;
            if (count($domains) >= $limit) {
                break;
            }
        }
        fclose($stream);

        return $domains;
    } finally {
        @unlink($tmpFile);
    }
}

$emailCount = parsePositiveInt(
    $argv[1] ?? (getenv('THROUGHPUT_EMAILS') ?: getenv('THROUGHPUT_LIMIT') ?: null),
    10000
);
$uniqueDomains = parsePositiveInt(
    $argv[2] ?? (getenv('THROUGHPUT_DOMAINS') ?: null),
    100
);

$realCount = $uniqueDomains > 1 ? max(1, intdiv($uniqueDomains, 2)) : 1;
$invalidCount = $uniqueDomains - $realCount;

$realDomains = fetchDomains($realCount);
if ($realDomains === []) {
    fwrite(STDERR, "no domains loaded\n");
    exit(1);
}

$domainPool = $realDomains;
for ($i = 0; $i < $invalidCount; $i++) {
    $domainPool[] = "nonexistent-{$i}.invalid";
}

$poolSize = count($domainPool);
$emails = [];
for ($i = 0; $i < $emailCount; $i++) {
    $emails[] = "test{$i}@{$domainPool[$i % $poolSize]}";
}

echo sprintf(
    "Loaded %d unique domains (%d real, %d invalid); testing %d emails\n",
    $poolSize,
    count($realDomains),
    $invalidCount,
    count($emails)
);

$verifier = new EmailVerifier();
$start = hrtime(true);
$results = $verifier->verifyEmailsBatchDetailed($emails);
$elapsedMs = (hrtime(true) - $start) / 1_000_000;

$summary = EmailVerifier::summarizeVerification($results);

echo "Total emails: " . count($emails) . "\n";
echo "Valid: {$summary['valid']}\n";
echo "Invalid: {$summary['invalid']}\n";
echo "Inconclusive: {$summary['inconclusive']}\n";
echo "Status breakdown:\n";
foreach (['valid', 'invalid_syntax', 'domain_not_found', 'no_mx', 'dns_failure', 'timeout', 'cancelled'] as $status) {
    $count = $summary['byStatus'][$status] ?? 0;
    if ($count > 0) {
        echo sprintf("  %-16s %d\n", $status, $count);
    }
}

$errorSamples = array_values(array_filter($results, static fn(array $r): bool => !empty($r['error'])));
if ($errorSamples !== []) {
    echo "Error samples:\n";
    foreach (array_slice($errorSamples, 0, 3) as $sample) {
        echo "  {$sample['email']}: {$sample['error']}\n";
    }
}

echo sprintf("Time taken: %.3f ms\n", $elapsedMs);
echo sprintf("Throughput: %s emails/sec\n", number_format(count($emails) / ($elapsedMs / 1000), 2));
