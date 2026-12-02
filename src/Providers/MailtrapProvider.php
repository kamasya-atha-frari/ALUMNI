<?php
declare(strict_types=1);

namespace AlumniIstü\Providers;

use AlumniIstü\Core\Env;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Mailtrap SMTP Provider backed by PHPMailer.
 * Reads SMTP configuration from .env (MAIL_HOST, MAIL_PORT, MAIL_USERNAME,
 * MAIL_PASSWORD, MAIL_ENCRYPTION, MAIL_FROM_ADDRESS, MAIL_FROM_NAME).
 */
class MailtrapProvider implements MailProviderInterface {
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private string $encryption;
    private string $fromAddress;
    private string $fromName;
    private ?string $lastError = null;

    /**
     * @param array<string, mixed> $overrides Optional config overrides for tests
     */
    public function __construct(array $overrides = []) {
        $this->host = trim((string)($overrides['host'] ?? Env::get('MAIL_HOST', 'sandbox.smtp.mailtrap.io')));
        $this->port = (int)($overrides['port'] ?? Env::get('MAIL_PORT', 2525));
        if ($this->port <= 0) {
            $this->port = 2525;
        }
        $this->username = trim((string)($overrides['username'] ?? Env::get('MAIL_USERNAME', '')));
        $this->password = trim((string)($overrides['password'] ?? Env::get('MAIL_PASSWORD', '')));
        $this->encryption = strtolower(trim((string)($overrides['encryption'] ?? Env::get('MAIL_ENCRYPTION', 'tls'))));
        $this->fromAddress = trim((string)($overrides['from_address'] ?? Env::get('MAIL_FROM_ADDRESS', 'noreply@alumniistu.local')));
        if ($this->fromAddress === '') {
            $this->fromAddress = 'noreply@alumniistu.local';
        }
        $this->fromName = trim((string)($overrides['from_name'] ?? Env::get('MAIL_FROM_NAME', 'AlumniIstü')));
        if ($this->fromName === '') {
            $this->fromName = 'AlumniIstü';
        }
    }

    public function getProviderName(): string {
        return 'mailtrap_smtp';
    }

    public function isConfigured(): bool {
        return $this->host !== '' && $this->username !== '' && $this->password !== '';
    }

    public function isPhpMailerAvailable(): bool {
        return class_exists(PHPMailer::class);
    }

    public function getLastError(): ?string {
        return $this->lastError;
    }

    public function getConfigSummary(): array {
        return [
            'provider' => $this->getProviderName(),
            'host' => $this->host,
            'port' => $this->port,
            'encryption' => $this->encryption !== '' ? $this->encryption : 'auto',
            'from_address' => $this->fromAddress,
            'from_name' => $this->fromName,
            'credentials_configured' => $this->isConfigured(),
            'phpmailer_installed' => $this->isPhpMailerAvailable(),
            'ready' => $this->isConfigured() && $this->isPhpMailerAvailable(),
        ];
    }

    public function send(string $to, string $subject, string $htmlBody, ?string $textBody = null): bool {
        $this->lastError = null;
        $recipient = trim($to);

        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $this->lastError = "Invalid recipient email address: '{$to}'.";
            throw new \RuntimeException($this->lastError);
        }

        if (!$this->isPhpMailerAvailable()) {
            $this->lastError = 'PHPMailer is not installed. Run "docker compose exec app composer install" or rebuild with "docker compose up --build".';
            throw new \RuntimeException($this->lastError);
        }

        if (!$this->isConfigured()) {
            $this->lastError = 'Mailtrap SMTP credentials are missing. Populate MAIL_USERNAME and MAIL_PASSWORD in your .env file.';
            throw new \RuntimeException($this->lastError);
        }

        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host = $this->host;
            $mail->SMTPAuth = true;
            $mail->Username = $this->username;
            $mail->Password = $this->password;
            $mail->Port = $this->port;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->Timeout = 10;

            if (in_array($this->encryption, ['ssl', 'smtps'], true)) {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif (in_array($this->encryption, ['tls', 'starttls'], true)) {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            $mail->setFrom($this->fromAddress, $this->fromName);
            $mail->addAddress($recipient);

            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $htmlBody;
            $mail->AltBody = $textBody !== null && trim($textBody) !== ''
                ? $textBody
                : trim(preg_replace('/\s+/', ' ', strip_tags($htmlBody)) ?? '');

            return $mail->send();
        } catch (PHPMailerException|\Throwable $e) {
            $detail = trim($mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage());
            $this->lastError = "SMTP delivery failed ({$this->host}:{$this->port}): {$detail}";
            throw new \RuntimeException($this->lastError, 0, $e);
        }
    }
}
