<?php
declare(strict_types=1);

namespace AlumniIstü\Providers;

/**
 * Contract for outbound email delivery providers (e.g., Mailtrap SMTP, SendGrid, SES).
 * Services depend exclusively on this interface to decouple domain logic from transport SDKs.
 */
interface MailProviderInterface {
    /**
     * Deliver an email message to a recipient.
     *
     * @throws \RuntimeException When configuration is missing or transport delivery fails.
     */
    public function send(string $to, string $subject, string $htmlBody, ?string $textBody = null): bool;

    /**
     * Human-readable provider identifier (e.g., "mailtrap_smtp").
     */
    public function getProviderName(): string;

    /**
     * Safe, non-secret configuration diagnostics for admin health checks.
     *
     * @return array<string, mixed>
     */
    public function getConfigSummary(): array;
}
