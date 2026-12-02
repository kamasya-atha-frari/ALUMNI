<?php
declare(strict_types=1);

/**
 * Automated Verification Suite for External Service Integrations:
 * 1. Controller -> Service -> Provider architectural boundary checks
 * 2. MailService (test email, welcome email, password reset email, error handling)
 * 3. PasswordResetService (token generation, expiry, password update, single-use invalidation)
 * 4. AiService + GeminiAiProvider (local fallback mode, mocked live HTTP JSON response, bio & job drafts)
 */

$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'AlumniIstü\\';
    $baseDir = __DIR__ . '/../src/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }
    $file = $baseDir . str_replace('\\', '/', substr($class, $len)) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

use AlumniIstü\Providers\GeminiAiProvider;
use AlumniIstü\Providers\MailProviderInterface;
use AlumniIstü\Services\AiService;
use AlumniIstü\Services\AuthService;
use AlumniIstü\Services\CaptchaService;
use AlumniIstü\Services\MailService;
use AlumniIstü\Services\PasswordResetService;
use AlumniIstü\Services\TokenService;

$passed = 0;
$total = 0;

function assertExt(bool $condition, string $label): void {
    global $passed, $total;
    $total++;
    if ($condition) {
        $passed++;
        echo "  \033[32m✔ PASS\033[0m {$label}\n";
    } else {
        echo "  \033[31m✖ FAIL\033[0m {$label}\n";
    }
}

echo "\n\033[1;35m=== External Services (Mailtrap + Password Reset + AI) Verification Suite ===\033[0m\n\n";

// -------------------------------------------------------------------------
// 1. Architectural Boundary Check (Controllers never reference PHPMailer/Mailtrap directly)
// -------------------------------------------------------------------------
echo "1. Controller -> Service -> Provider Boundary Checks:\n";

$controllerFiles = glob(__DIR__ . '/../src/Controllers/*.php') ?: [];
$leakFound = false;
foreach ($controllerFiles as $file) {
    $src = (string)file_get_contents($file);
    if (str_contains($src, 'PHPMailer') || str_contains($src, 'MailtrapProvider') || str_contains($src, 'GeminiAiProvider')) {
        $leakFound = true;
    }
}
assertExt(!$leakFound, "No Controller directly references PHPMailer, MailtrapProvider, or GeminiAiProvider");

// -------------------------------------------------------------------------
// 2. MailService with Mock MailProviderInterface
// -------------------------------------------------------------------------
echo "\n2. MailService (Test, Welcome, Password Reset & Failure Handling):\n";

class InMemoryMailProvider implements MailProviderInterface {
    /** @var array<int, array<string, string>> */
    public array $sent = [];
    public bool $shouldFail = false;

    public function send(string $to, string $subject, string $htmlBody, ?string $textBody = null): bool {
        if ($this->shouldFail) {
            throw new \RuntimeException('Simulated SMTP 535 Authentication credentials invalid');
        }
        $this->sent[] = [
            'to' => $to,
            'subject' => $subject,
            'html' => $htmlBody,
            'text' => (string)($textBody ?? ''),
        ];
        return true;
    }

    public function getProviderName(): string {
        return 'in_memory_mock_smtp';
    }

    public function getConfigSummary(): array {
        return [
            'provider' => $this->getProviderName(),
            'ready' => !$this->shouldFail,
        ];
    }
}

$mockMailProvider = new InMemoryMailProvider();
$mailService = new MailService($mockMailProvider);

$badTest = $mailService->sendTestEmail('not-an-email', 'Sub', 'Msg');
assertExt(!$badTest['ok'] && $badTest['status'] === 422, "sendTestEmail rejects invalid email (HTTP 422)");

$okTest = $mailService->sendTestEmail('admin@alumniistu.local', 'SMTP Check', 'Hello Mailtrap!');
assertExt($okTest['ok'] && count($mockMailProvider->sent) === 1, "sendTestEmail delivers via MailProviderInterface");
assertExt(str_contains($mockMailProvider->sent[0]['html'], 'Hello Mailtrap!'), "sendTestEmail renders branded HTML body");

$okWelcome = $mailService->sendWelcomeEmail('new.grad@ogr.iu.edu.tr', 'Zeynep Yilmaz');
assertExt($okWelcome['ok'] && count($mockMailProvider->sent) === 2, "sendWelcomeEmail dispatches welcome message");
assertExt(str_contains($mockMailProvider->sent[1]['html'], 'Zeynep Yilmaz'), "sendWelcomeEmail personalizes recipient name");

$mockMailProvider->shouldFail = true;
$failedSend = $mailService->sendTestEmail('admin@alumniistu.local', 'Fail Test', 'Body');
assertExt(!$failedSend['ok'] && str_contains((string)($failedSend['smtp_error'] ?? ''), '535'), "MailService gracefully catches SMTP errors and surfaces smtp_error details");
$mockMailProvider->shouldFail = false;

// -------------------------------------------------------------------------
// 3. PasswordResetService End-to-End Flow
// -------------------------------------------------------------------------
echo "\n3. PasswordResetService (Token Generation, Expiry, Reset & Single-Use Invalidation):\n";

$tmp = bin2hex(random_bytes(6));
$captchaStore = sys_get_temp_dir() . "/ext_cap_{$tmp}.json";
$userStore = sys_get_temp_dir() . "/ext_usr_{$tmp}.json";
$revokedStore = sys_get_temp_dir() . "/ext_rev_{$tmp}.json";
$resetStore = sys_get_temp_dir() . "/ext_rst_{$tmp}.json";

$captchaService = new CaptchaService($captchaStore);
$tokenService = new TokenService($revokedStore);
$authService = new AuthService($userStore, $tokenService);
$resetService = new PasswordResetService($authService, $mailService, $resetStore);

$capId = 'cap_reset_' . $tmp;
$captchaService->storeKnownChallenge($capId, 'RST123', 300);
$testEmail = "reset_{$tmp}@ogr.iu.edu.tr";
$reg = $authService->register([
    'username' => "resetuser_{$tmp}",
    'email' => $testEmail,
    'password' => 'OldPass2026!',
    'full_name' => 'Reset Tester',
    'role' => 'alumni',
    'captcha_id' => $capId,
    'captcha_answer' => 'RST123',
], $captchaService);
assertExt($reg['ok'] === true, "Test user created for password reset verification");

$reqRes = $resetService->requestReset($testEmail, 'http://localhost:8080');
assertExt($reqRes['ok'] === true && ($reqRes['data']['email_sent'] ?? false) === true, "requestReset generates token and sends reset link email");

$lastEmail = end($mockMailProvider->sent);
preg_match('/token=([a-f0-9]{64})/i', (string)($lastEmail['text'] ?? ''), $matches);
$extractedToken = $matches[1] ?? '';
assertExt(strlen($extractedToken) === 64, "Reset email contains a 64-char cryptographically random hex token");

$verifyOk = $resetService->verifyToken($extractedToken);
assertExt($verifyOk['valid'] === true && ($verifyOk['email'] ?? '') === $testEmail, "verifyToken confirms valid token and email");

$expiredToken = bin2hex(random_bytes(32));
$resetService->storeKnownToken('expired@ogr.iu.edu.tr', $expiredToken, -120);
$verifyExp = $resetService->verifyToken($expiredToken);
assertExt(!$verifyExp['valid'] && ($verifyExp['error_code'] ?? '') === 'RESET_TOKEN_EXPIRED', "verifyToken rejects expired token (HTTP 410 RESET_TOKEN_EXPIRED)");

$resetRes = $resetService->resetPassword($extractedToken, 'NewSecure2026!', 'NewSecure2026!');
assertExt($resetRes['ok'] === true, "resetPassword hashes and updates user password");

$reuseRes = $resetService->verifyToken($extractedToken);
assertExt(!$reuseRes['valid'], "Used password reset token is immediately deleted/invalidated");

$oldLogin = $authService->login($testEmail, 'OldPass2026!');
$newLogin = $authService->login($testEmail, 'NewSecure2026!');
assertExt(!$oldLogin['ok'] && $newLogin['ok'], "Old password fails and new password authenticates successfully");

// -------------------------------------------------------------------------
// 4. AI Service + GeminiAiProvider (Local Fallback & Mocked Live API)
// -------------------------------------------------------------------------
echo "\n4. AI Assistant Service (Fallback Mode & Mocked Live Gemini Response):\n";

$fallbackAiProvider = new GeminiAiProvider(['api_key' => '']);
$fallbackAiService = new AiService($fallbackAiProvider);

$badJobAi = $fallbackAiService->generateJobDescription(['title' => '']);
assertExt(!$badJobAi['ok'] && $badJobAi['status'] === 422, "AiService validates required job title (HTTP 422)");

$fallbackJob = $fallbackAiService->generateJobDescription([
    'title' => 'Backend PHP Engineer',
    'company_name' => 'Trendyol Group',
    'location' => 'Istanbul / Hybrid',
    'job_type' => 'full-time',
]);
assertExt(
    $fallbackJob['ok'] === true
    && ($fallbackJob['data']['fallback_mode'] ?? false) === true
    && str_contains((string)$fallbackJob['data']['description'], 'Backend PHP Engineer'),
    "AiService generates structured Job Board draft safely in local fallback mode when AI_API_KEY is empty"
);

$fallbackBio = $fallbackAiService->generateAlumniBio([
    'full_name' => 'Emre Arslan',
    'job_title' => 'Lead Data Engineer',
    'company' => 'Turkcell Tech',
    'graduation_year' => 2023,
    'skills' => ['Python', 'SQL', 'Spark'],
]);
assertExt(
    $fallbackBio['ok'] === true && str_contains((string)$fallbackBio['data']['bio'], 'Lead Data Engineer'),
    "AiService generates Alumni Bio summary safely in local fallback mode"
);

$liveAiProvider = new GeminiAiProvider(
    ['api_key' => 'test-live-key', 'model' => 'gemini-2.0-flash'],
    static function (string $method, string $url, array $payload, array $headers): array {
        return [
            'ok' => true,
            'status' => 200,
            'body' => [
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => json_encode([
                                    'description' => 'Build resilient PHP 8.2 APIs powering Istanbul University alumni career pipelines.',
                                    'requirements' => 'PHP 8.2, MySQL 8.0, Docker, REST API design.',
                                ])],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
);
$liveAiService = new AiService($liveAiProvider);
$liveJob = $liveAiService->generateJobDescription(['title' => 'Senior PHP Architect', 'company_name' => 'AlumniIstü']);
assertExt(
    $liveJob['ok'] === true
    && ($liveJob['data']['fallback_mode'] ?? true) === false
    && str_contains((string)$liveJob['data']['description'], 'PHP 8.2 APIs'),
    "AiService parses structured JSON response from live GeminiAiProvider"
);

// Cleanup temp stores
foreach ([$captchaStore, $userStore, $revokedStore, $resetStore] as $f) {
    if (file_exists($f)) {
        @unlink($f);
    }
}

echo "\n\033[1;36mResult: {$passed}/{$total} assertions passed.\033[0m\n\n";
exit($passed === $total ? 0 : 1);
