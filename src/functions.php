<?php

declare(strict_types=1);

namespace Anclp\EmailVerifier;

function default_verifier(): EmailVerifier
{
    static $instance = null;
    if ($instance === null) {
        $instance = new EmailVerifier();
    }
    return $instance;
}

function verify_email(string $email): bool
{
    return default_verifier()->verifyEmail($email);
}

function verify_email_code(string $email): int
{
    return default_verifier()->verifyEmailCode($email);
}

/**
 * @param list<string> $emails
 * @param array<string, int>|null $options
 * @return list<bool>
 */
function verify_email_batch(array $emails, ?array $options = null): array
{
    return default_verifier()->verifyEmailsBatch($emails, $options);
}

/**
 * @param list<string> $emails
 * @param array<string, int>|null $options
 * @return list<array<string, mixed>>
 */
function verify_email_batch_detailed(array $emails, ?array $options = null): array
{
    return default_verifier()->verifyEmailsBatchDetailed($emails, $options);
}

/**
 * @param list<string> $emails
 * @param array<string, int>|null $options
 * @return array<string, mixed>
 */
function verify_email_batch_summary(array $emails, ?array $options = null): array
{
    return default_verifier()->verifyEmailsBatchSummary($emails, $options);
}

/**
 * @param list<array<string, mixed>> $results
 * @return array<string, mixed>
 */
function summarize_verification(array $results): array
{
    return EmailVerifier::summarizeVerification($results);
}
