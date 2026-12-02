<?php
declare(strict_types=1);

namespace AlumniIstü\Providers;

use AlumniIstü\Core\Env;

/**
 * HTTP-based Google Gemini AI Provider using native PHP cURL (with stream fallback).
 * Reads AI_API_KEY and AI_MODEL from .env. When AI_API_KEY is empty or the remote API
 * is unreachable, gracefully falls back to a deterministic local mock mode so endpoints
 * and UI buttons remain 100% testable in local Docker environments.
 */
class GeminiAiProvider implements AiProviderInterface {
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private string $apiKey;
    private string $model;

    /** @var callable|null Optional HTTP requester override for unit testing */
    private $httpRequester;

    /**
     * @param array<string, mixed> $overrides Optional config overrides for tests
     */
    public function __construct(array $overrides = [], ?callable $httpRequester = null) {
        $this->apiKey = trim((string)($overrides['api_key'] ?? Env::get('AI_API_KEY', '')));
        $this->model = trim((string)($overrides['model'] ?? Env::get('AI_MODEL', 'gemini-2.0-flash')));
        if ($this->model === '') {
            $this->model = 'gemini-2.0-flash';
        }
        $this->httpRequester = $httpRequester;
    }

    public function getProviderName(): string {
        return 'gemini_api';
    }

    public function isConfigured(): bool {
        return $this->apiKey !== '';
    }

    public function getConfigSummary(): array {
        return [
            'provider' => $this->getProviderName(),
            'model' => $this->model,
            'api_key_configured' => $this->isConfigured(),
            'mode' => $this->isConfigured() ? 'live' : 'local_fallback',
        ];
    }

    public function generateText(string $systemPrompt, string $userPrompt, array $options = []): array {
        if (!$this->isConfigured()) {
            return [
                'ok' => true,
                'text' => '',
                'provider' => 'gemini_local_fallback',
                'model' => 'local-mock-v1',
                'fallback' => true,
                'fallback_reason' => 'AI_API_KEY is not configured in .env; using local fallback generator.',
            ];
        }

        $url = self::API_BASE . rawurlencode($this->model) . ':generateContent';
        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $userPrompt]],
                ],
            ],
            'generationConfig' => [
                'temperature' => (float)($options['temperature'] ?? 0.65),
                'maxOutputTokens' => (int)($options['max_tokens'] ?? 700),
            ],
        ];

        $response = $this->httpPostJson($url, $payload, [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $this->apiKey,
        ]);

        if (!$response['ok'] || !is_array($response['body'])) {
            $reason = $response['error'] ?? ('Gemini API returned HTTP ' . (int)($response['status'] ?? 0));
            error_log('GeminiAiProvider fallback triggered: ' . $reason);

            return [
                'ok' => true,
                'text' => '',
                'provider' => 'gemini_local_fallback',
                'model' => 'local-mock-v1',
                'fallback' => true,
                'fallback_reason' => $reason,
            ];
        }

        $text = trim((string)($response['body']['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        if ($text === '') {
            return [
                'ok' => true,
                'text' => '',
                'provider' => 'gemini_local_fallback',
                'model' => 'local-mock-v1',
                'fallback' => true,
                'fallback_reason' => 'Gemini API returned an empty completion; switched to local fallback.',
            ];
        }

        return [
            'ok' => true,
            'text' => $text,
            'provider' => $this->getProviderName(),
            'model' => $this->model,
            'fallback' => false,
            'fallback_reason' => null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array{ok:bool, status:int, body:?array<string, mixed>, error?:string}
     */
    private function httpPostJson(string $url, array $payload, array $headers): array {
        if ($this->httpRequester !== null) {
            return ($this->httpRequester)('POST', $url, $payload, $headers);
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($jsonBody)) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'Failed to encode JSON payload.'];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($raw === false) {
                return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'cURL error: ' . $curlErr];
            }

            $decoded = json_decode((string)$raw, true);
            $apiErr = is_array($decoded) ? ($decoded['error']['message'] ?? null) : null;
            return [
                'ok' => $status >= 200 && $status < 300 && is_array($decoded),
                'status' => $status,
                'body' => is_array($decoded) ? $decoded : null,
                'error' => is_string($apiErr) ? $apiErr : null,
            ];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $jsonBody,
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])) {
            if (preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $status = (int)$m[1];
            }
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return [
            'ok' => $status >= 200 && $status < 300 && is_array($decoded),
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : null,
            'error' => ($status >= 200 && $status < 300) ? null : "HTTP {$status}",
        ];
    }
}
