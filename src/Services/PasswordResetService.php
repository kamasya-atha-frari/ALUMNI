<?php
declare(strict_types=1);

namespace AlumniIstü\Services;

use AlumniIstü\Core\Database;
use AlumniIstü\Core\Env;
use PDO;

/**
 * Password Reset Workflow Service.
 * Manages cryptographically secure single-use reset tokens (`password_resets` table with auto-DDL
 * and standby JSON fallback), collaborates with AuthService for user lookup/password hashing,
 * and delegates email delivery to MailService (Controller -> Service -> Provider).
 */
class PasswordResetService {
    private const TOKEN_TTL_SECONDS = 3600; // 1 hour

    private static bool $schemaChecked = false;
    private AuthService $authService;
    private MailService $mailService;
    private string $fallbackStorePath;

    public function __construct(
        ?AuthService $authService = null,
        ?MailService $mailService = null,
        ?string $fallbackStorePath = null
    ) {
        $this->authService = $authService ?? new AuthService();
        $this->mailService = $mailService ?? new MailService();
        $this->fallbackStorePath = $fallbackStorePath
            ?? (sys_get_temp_dir() . '/alumni_istu_password_resets.json');
    }

    /**
     * Initiate a password reset request for the given email.
     * Generates a 64-char hex token (32 random bytes), stores it with a 1-hour expiration,
     * and dispatches the reset link via MailService.
     *
     * @return array{ok:bool, status:int, message:string, error_code?:string, data?:array<string, mixed>}
     */
    public function requestReset(string $email, ?string $baseUrl = null): array {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: a valid 'email' address is required.",
            ];
        }

        $user = $this->authService->findByEmail($cleanEmail);

        // Always return a privacy-preserving success response even if email does not match
        // so attackers cannot enumerate registered emails.
        if ($user === null) {
            return [
                'ok' => true,
                'status' => 200,
                'message' => 'If an account with that email exists, a password reset link has been sent.',
                'data' => [
                    'email' => $cleanEmail,
                    'email_sent' => false,
                    'expires_in_seconds' => self::TOKEN_TTL_SECONDS,
                ],
            ];
        }

        if (isset($user['is_active']) && !$user['is_active']) {
            return [
                'ok' => false,
                'status' => 403,
                'error_code' => 'ACCOUNT_INACTIVE',
                'message' => 'This account is currently inactive. Please contact an administrator.',
            ];
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::TOKEN_TTL_SECONDS);

        $this->storeToken($cleanEmail, $token, $expiresAt);

        $resolvedBaseUrl = rtrim($baseUrl ?: $this->resolveBaseUrl(), '/');
        $resetLink = "{$resolvedBaseUrl}/reset-password?token=" . urlencode($token);

        $mailResult = $this->mailService->sendPasswordResetEmail(
            $cleanEmail,
            (string)($user['full_name'] ?? $user['username'] ?? 'AlumniIstü Member'),
            $resetLink
        );

        return [
            'ok' => true,
            'status' => 200,
            'message' => $mailResult['ok']
                ? 'Password reset instructions have been sent to your email address.'
                : 'A password reset token was generated, but SMTP delivery failed. Please check Mailtrap settings in .env.',
            'data' => [
                'email' => $cleanEmail,
                'email_sent' => (bool)$mailResult['ok'],
                'mail_error' => $mailResult['ok'] ? null : ($mailResult['smtp_error'] ?? $mailResult['message'] ?? null),
                'expires_at' => $expiresAt,
                'expires_in_seconds' => self::TOKEN_TTL_SECONDS,
            ],
        ];
    }

    /**
     * Validate whether a reset token exists and has not expired.
     *
     * @return array{valid:bool, status:int, error_code?:string, message:string, email?:string, expires_at?:string}
     */
    public function verifyToken(string $token): array {
        $cleanToken = trim($token);
        if ($cleanToken === '' || !preg_match('/^[a-f0-9]{64}$/i', $cleanToken)) {
            return [
                'valid' => false,
                'status' => 422,
                'error_code' => 'RESET_TOKEN_INVALID',
                'message' => 'Invalid password reset token format.',
            ];
        }

        $record = $this->findTokenRecord($cleanToken);
        if ($record === null) {
            return [
                'valid' => false,
                'status' => 404,
                'error_code' => 'RESET_TOKEN_NOT_FOUND',
                'message' => 'This password reset link is invalid or has already been used.',
            ];
        }

        $expiresTs = strtotime((string)$record['expires_at'] . ' UTC');
        if ($expiresTs === false || $expiresTs < time()) {
            $this->deleteToken($cleanToken);
            return [
                'valid' => false,
                'status' => 410,
                'error_code' => 'RESET_TOKEN_EXPIRED',
                'message' => 'This password reset link has expired. Please request a new one.',
            ];
        }

        return [
            'valid' => true,
            'status' => 200,
            'message' => 'Reset token is valid.',
            'email' => (string)$record['email'],
            'expires_at' => (string)$record['expires_at'],
        ];
    }

    /**
     * Validate reset token and password policy, hash and update user's password,
     * and permanently delete/invalidate the used token.
     *
     * @return array{ok:bool, status:int, error_code?:string, message:string, errors?:array<string, string>}
     */
    public function resetPassword(string $token, string $newPassword, ?string $passwordConfirmation = null): array {
        $errors = [];

        if (trim($token) === '') {
            $errors['token'] = "Validation error: 'token' is required.";
        }

        if ($newPassword === '') {
            $errors['password'] = "Validation error: 'password' is required.";
        } elseif (strlen($newPassword) < 8 || strlen($newPassword) > 128) {
            $errors['password'] = "Validation error: 'password' must be between 8 and 128 characters.";
        } elseif (!preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/\d/', $newPassword)) {
            $errors['password'] = "Validation error: 'password' must contain at least one letter and one number.";
        }

        if ($passwordConfirmation !== null && $passwordConfirmation !== '' && $passwordConfirmation !== $newPassword) {
            $errors['password_confirmation'] = "Validation error: 'password_confirmation' does not match 'password'.";
        }

        if (!empty($errors)) {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => (string)reset($errors),
                'errors' => $errors,
            ];
        }

        $check = $this->verifyToken($token);
        if (!$check['valid']) {
            return [
                'ok' => false,
                'status' => $check['status'],
                'error_code' => $check['error_code'] ?? 'RESET_TOKEN_INVALID',
                'message' => $check['message'],
            ];
        }

        $email = (string)$check['email'];
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $updated = $this->authService->updatePasswordByEmail($email, $passwordHash);
        if (!$updated) {
            return [
                'ok' => false,
                'status' => 404,
                'error_code' => 'USER_NOT_FOUND',
                'message' => 'No user account was found for this reset token.',
            ];
        }

        // Invalidate the used token and any older tokens issued for this email
        $this->deleteTokensForEmail($email);

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'Your password has been reset successfully. You can now sign in with your new password.',
        ];
    }

    /**
     * Store a known token directly (useful for automated unit tests).
     */
    public function storeKnownToken(string $email, string $token, int $ttlSeconds = self::TOKEN_TTL_SECONDS): void {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);
        $this->storeToken(strtolower(trim($email)), $token, $expiresAt);
    }

    private function storeToken(string $email, string $token, string $expiresAt): void {
        $pdo = $this->getReadyPdo();
        if ($pdo) {
            try {
                $del = $pdo->prepare('DELETE FROM password_resets WHERE LOWER(email) = :email');
                $del->execute(['email' => $email]);

                $stmt = $pdo->prepare('
                    INSERT INTO password_resets (email, token, expires_at)
                    VALUES (:email, :token, :expires_at)
                ');
                $stmt->execute([
                    'email' => $email,
                    'token' => $token,
                    'expires_at' => $expiresAt,
                ]);
                return;
            } catch (\Throwable $e) {
                // Fall through to standby JSON store
            }
        }

        $store = $this->readFallbackStore();
        $store = array_values(array_filter(
            $store,
            static fn(array $r): bool => strtolower((string)($r['email'] ?? '')) !== $email
        ));
        $store[] = [
            'id' => count($store) + 1,
            'email' => $email,
            'token' => $token,
            'expires_at' => $expiresAt,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];
        $this->writeFallbackStore($store);
    }

    private function findTokenRecord(string $token): ?array {
        $pdo = $this->getReadyPdo();
        if ($pdo) {
            try {
                $stmt = $pdo->prepare('
                    SELECT id, email, token, expires_at, created_at
                    FROM password_resets
                    WHERE token = :token
                    LIMIT 1
                ');
                $stmt->execute(['token' => $token]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                return $row ?: null;
            } catch (\Throwable $e) {
                // Fall through to standby store
            }
        }

        foreach ($this->readFallbackStore() as $item) {
            if (hash_equals((string)($item['token'] ?? ''), $token)) {
                return $item;
            }
        }
        return null;
    }

    private function deleteToken(string $token): void {
        $pdo = $this->getReadyPdo();
        if ($pdo) {
            try {
                $stmt = $pdo->prepare('DELETE FROM password_resets WHERE token = :token');
                $stmt->execute(['token' => $token]);
                return;
            } catch (\Throwable $e) {
                // Fall through
            }
        }

        $store = array_values(array_filter(
            $this->readFallbackStore(),
            static fn(array $r): bool => !hash_equals((string)($r['token'] ?? ''), $token)
        ));
        $this->writeFallbackStore($store);
    }

    private function deleteTokensForEmail(string $email): void {
        $cleanEmail = strtolower(trim($email));
        $pdo = $this->getReadyPdo();
        if ($pdo) {
            try {
                $stmt = $pdo->prepare('DELETE FROM password_resets WHERE LOWER(email) = :email');
                $stmt->execute(['email' => $cleanEmail]);
                return;
            } catch (\Throwable $e) {
                // Fall through
            }
        }

        $store = array_values(array_filter(
            $this->readFallbackStore(),
            static fn(array $r): bool => strtolower((string)($r['email'] ?? '')) !== $cleanEmail
        ));
        $this->writeFallbackStore($store);
    }

    private function resolveBaseUrl(): string {
        $appUrl = trim((string)Env::get('APP_URL', ''));
        if ($appUrl !== '') {
            return rtrim($appUrl, '/');
        }

        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            return "{$scheme}://{$host}";
        }

        $port = trim((string)Env::get('APP_PORT', '8080'));
        return "http://localhost:{$port}";
    }

    private function getReadyPdo(): ?PDO {
        $pdo = Database::getConnection();
        if (!$pdo) {
            return null;
        }
        if (!self::$schemaChecked) {
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS password_resets (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        email VARCHAR(150) NOT NULL,
                        token VARCHAR(128) NOT NULL UNIQUE,
                        expires_at DATETIME NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_password_resets_email (email),
                        INDEX idx_password_resets_expires (expires_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");
                self::$schemaChecked = true;
            } catch (\Throwable $e) {
                return null;
            }
        }
        return $pdo;
    }

    private function readFallbackStore(): array {
        if (!file_exists($this->fallbackStorePath)) {
            return [];
        }
        $raw = @file_get_contents($this->fallbackStorePath);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function writeFallbackStore(array $store): void {
        @file_put_contents(
            $this->fallbackStorePath,
            json_encode($store, JSON_PRETTY_PRINT),
            LOCK_EX
        );
    }
}
