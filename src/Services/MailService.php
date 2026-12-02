<?php
declare(strict_types=1);

namespace AlumniIstü\Services;

use AlumniIstü\Providers\MailProviderInterface;
use AlumniIstü\Providers\MailtrapProvider;

/**
 * Domain Mail Service following the Controller -> Service -> Provider architecture.
 * Composes branded AlumniIstü HTML/text templates and delegates transport to a MailProviderInterface.
 */
class MailService {
    private MailProviderInterface $provider;

    public function __construct(?MailProviderInterface $provider = null) {
        $this->provider = $provider ?? new MailtrapProvider();
    }

    /**
     * Expose non-secret SMTP configuration diagnostics for the Admin Panel.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array {
        return $this->provider->getConfigSummary();
    }

    /**
     * Send an administrative SMTP connectivity test email.
     *
     * @return array{ok:bool, status:int, message:string, error_code?:string, smtp_error?:string, data?:array<string, mixed>}
     */
    public function sendTestEmail(string $to, string $subject, string $message): array {
        $cleanTo = trim($to);
        $cleanSubject = trim($subject);
        $cleanMessage = trim($message);

        if ($cleanTo === '' || !filter_var($cleanTo, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: a valid recipient email ('to') is required.",
            ];
        }
        if ($cleanSubject === '') {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: 'subject' is required.",
            ];
        }
        if ($cleanMessage === '') {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: 'message' body is required.",
            ];
        }

        $safeMessageHtml = nl2br($this->escape($cleanMessage));
        $bodyHtml = <<<HTML
<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:#F4EDE0;">
    This is a live SMTP verification message triggered from the <strong>AlumniIstü Admin Control Plane</strong>.
</p>
<div style="background:#0f1a30;border:1px solid rgba(244,237,224,0.16);border-radius:12px;padding:18px 20px;margin:18px 0;color:#F4EDE0;font-size:14px;line-height:1.65;">
    {$safeMessageHtml}
</div>
<p style="margin:16px 0 0;font-size:12px;color:rgba(244,237,224,0.65);">
    Dispatched via <strong style="color:#FF6B58;">{$this->escape($this->provider->getProviderName())}</strong> at {$this->escape(gmdate('Y-m-d H:i:s'))} UTC.
</p>
HTML;

        $html = $this->renderBrandedTemplate('Admin SMTP Test Delivery', $cleanSubject, $bodyHtml);
        $text = "AlumniIstü Admin SMTP Test\n\nSubject: {$cleanSubject}\n\n{$cleanMessage}\n\nSent via {$this->provider->getProviderName()} at " . gmdate('c');

        return $this->dispatch($cleanTo, $cleanSubject, $html, $text, 'admin_test');
    }

    /**
     * Send an automated welcome email upon new user registration.
     *
     * @return array{ok:bool, status:int, message:string, error_code?:string, smtp_error?:string, data?:array<string, mixed>}
     */
    public function sendWelcomeEmail(string $to, string $name): array {
        $cleanTo = trim($to);
        $cleanName = trim($name) !== '' ? trim($name) : 'AlumniIstü Member';
        $subject = 'Welcome to AlumniIstü — Istanbul University MIS Network';

        $safeName = $this->escape($cleanName);
        $bodyHtml = <<<HTML
<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#F4EDE0;">
    Hello <strong>{$safeName}</strong>,
</p>
<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:rgba(244,237,224,0.85);">
    Welcome to <strong>AlumniIstü</strong> — the Intelligent Alumni Career Graph &amp; Engagement Network for Istanbul University Management Information Systems (YBS).
</p>
<div style="background:#0f1a30;border:1px solid rgba(244,237,224,0.14);border-radius:12px;padding:18px 20px;margin:20px 0;">
    <p style="margin:0 0 10px;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:#FF6B58;font-weight:600;">
        What you can do next
    </p>
    <ul style="margin:0;padding-left:18px;color:rgba(244,237,224,0.85);font-size:14px;line-height:1.7;">
        <li>Complete your alumni bio, skills, and social links on <strong>My Profile</strong>.</li>
        <li>Explore graduate career pathways across the <strong>Alumni Directory</strong>.</li>
        <li>Discover referrals and publish openings on the <strong>Executive Job Board</strong>.</li>
    </ul>
</div>
<p style="margin:16px 0 0;font-size:13px;color:rgba(244,237,224,0.68);">
    We're glad to have you in the Istanbul University MIS community.
</p>
HTML;

        $html = $this->renderBrandedTemplate('Account Confirmed', 'Welcome to AlumniIstü', $bodyHtml);
        $text = "Hello {$cleanName},\n\nWelcome to AlumniIstü — the Istanbul University MIS Alumni Network!\n\nComplete your profile, explore the Alumni Directory, and discover referrals on the Job Board.\n\n— AlumniIstü Team";

        return $this->dispatch($cleanTo, $subject, $html, $text, 'welcome');
    }

    /**
     * Send a password reset email containing a single-use, time-limited reset link.
     *
     * @return array{ok:bool, status:int, message:string, error_code?:string, smtp_error?:string, data?:array<string, mixed>}
     */
    public function sendPasswordResetEmail(string $to, string $name, string $resetLink): array {
        $cleanTo = trim($to);
        $cleanName = trim($name) !== '' ? trim($name) : 'AlumniIstü Member';
        $cleanLink = trim($resetLink);
        $subject = 'Reset Your AlumniIstü Password';

        $safeName = $this->escape($cleanName);
        $safeLink = $this->escape($cleanLink);

        $bodyHtml = <<<HTML
<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#F4EDE0;">
    Hello <strong>{$safeName}</strong>,
</p>
<p style="margin:0 0 18px;font-size:15px;line-height:1.65;color:rgba(244,237,224,0.85);">
    We received a request to reset the password for your <strong>AlumniIstü</strong> account. Click the button below to choose a new password:
</p>
<div style="text-align:center;margin:26px 0;">
    <a href="{$safeLink}" style="display:inline-block;background-color:#FF6B58;color:#F4EDE0;text-decoration:none;font-weight:600;font-size:14px;padding:13px 28px;border-radius:32px;">
        Reset Password
    </a>
</div>
<div style="background:#0f1a30;border:1px solid rgba(244,237,224,0.14);border-radius:12px;padding:14px 16px;margin:18px 0;">
    <p style="margin:0 0 6px;font-size:12px;color:rgba(244,237,224,0.65);">
        Or paste this link into your browser:
    </p>
    <p style="margin:0;font-family:monospace;font-size:12px;word-break:break-all;color:#FF6B58;">
        {$safeLink}
    </p>
</div>
<p style="margin:16px 0 0;font-size:12px;line-height:1.6;color:rgba(244,237,224,0.62);">
    This reset link expires in <strong>1 hour</strong> and can only be used once. If you did not request a password reset, you can safely ignore this email.
</p>
HTML;

        $html = $this->renderBrandedTemplate('Security Notice', 'Password Reset Request', $bodyHtml);
        $text = "Hello {$cleanName},\n\nWe received a request to reset your AlumniIstü password.\n\nUse this link within 1 hour to set a new password:\n{$cleanLink}\n\nIf you did not request this, you can safely ignore this message.";

        return $this->dispatch($cleanTo, $subject, $html, $text, 'password_reset');
    }

    /**
     * Dispatch via the injected MailProviderInterface and log any failure cleanly.
     *
     * @return array{ok:bool, status:int, message:string, error_code?:string, smtp_error?:string, data?:array<string, mixed>}
     */
    private function dispatch(string $to, string $subject, string $html, string $text, string $category): array {
        try {
            $sent = $this->provider->send($to, $subject, $html, $text);
            if (!$sent) {
                throw new \RuntimeException('Mail provider returned false without an exception.');
            }

            return [
                'ok' => true,
                'status' => 200,
                'message' => "Email delivered successfully to {$to}.",
                'data' => [
                    'to' => $to,
                    'subject' => $subject,
                    'category' => $category,
                    'provider' => $this->provider->getProviderName(),
                    'sent_at' => gmdate('c'),
                ],
            ];
        } catch (\Throwable $e) {
            $this->logMailFailure($category, $to, $subject, $e->getMessage());

            return [
                'ok' => false,
                'status' => 502,
                'error_code' => 'MAIL_DELIVERY_FAILED',
                'message' => 'Email delivery failed via ' . $this->provider->getProviderName() . '.',
                'smtp_error' => $e->getMessage(),
                'data' => [
                    'to' => $to,
                    'subject' => $subject,
                    'category' => $category,
                    'provider' => $this->provider->getProviderName(),
                ],
            ];
        }
    }

    private function renderBrandedTemplate(string $badge, string $heading, string $bodyHtml): string {
        $safeBadge = $this->escape($badge);
        $safeHeading = $this->escape($heading);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{$safeHeading} • AlumniIstü</title>
</head>
<body style="margin:0;padding:0;background-color:#14213D;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#F4EDE0;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#14213D;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background-color:#1c2a4a;border:1px solid rgba(244,237,224,0.14);border-radius:16px;overflow:hidden;">
                    <tr>
                        <td style="padding:26px 32px;background-color:#0f1a30;border-bottom:1px solid rgba(244,237,224,0.10);">
                            <span style="display:inline-block;padding:4px 12px;border-radius:999px;background:rgba(255,107,88,0.16);border:1px solid rgba(255,107,88,0.45);color:#FF6B58;font-size:11px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;">
                                {$safeBadge}
                            </span>
                            <h1 style="margin:12px 0 4px;font-family:Georgia,'Times New Roman',serif;font-weight:400;font-size:26px;color:#F4EDE0;">
                                {$safeHeading}
                            </h1>
                            <p style="margin:0;font-size:12px;color:rgba(244,237,224,0.55);">
                                AlumniIstü • Istanbul University MIS (YBS)
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px 32px;">
                            {$bodyHtml}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 32px;background-color:#0f1a30;border-top:1px solid rgba(244,237,224,0.10);text-align:center;font-size:11px;color:rgba(244,237,224,0.50);">
                            © 2026 AlumniIstü • Istanbul University Faculty of Economics — Management Information Systems
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }

    private function logMailFailure(string $category, string $to, string $subject, string $error): void {
        $logFile = dirname(__DIR__, 2) . '/logs/error.logs';
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }

        $entry = sprintf(
            "[%s] [MAIL:%s] [Provider:%s] To: %s | Subject: %s\nError: %s\n%s\n",
            gmdate('Y-m-d H:i:s'),
            strtoupper($category),
            $this->provider->getProviderName(),
            $to,
            $subject,
            $error,
            str_repeat('-', 80)
        );

        @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
        error_log("MailService [{$category}] failed for {$to}: {$error}");
    }

    private function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
