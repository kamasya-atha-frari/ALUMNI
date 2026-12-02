<?php
declare(strict_types=1);

namespace AlumniIstü\Providers;

/**
 * Contract for external Generative AI providers (e.g., Google Gemini, OpenAI).
 * Services depend exclusively on this interface so providers can be swapped or mocked cleanly.
 */
interface AiProviderInterface {
    /**
     * Generate text from a system instruction and user prompt.
     *
     * @param array<string, mixed> $options Optional generation parameters (temperature, max_tokens, context)
     * @return array{ok:bool, text:string, provider:string, model:string, fallback:bool, fallback_reason?:?string}
     */
    public function generateText(string $systemPrompt, string $userPrompt, array $options = []): array;

    /**
     * Human-readable provider identifier (e.g., "gemini_api").
     */
    public function getProviderName(): string;

    /**
     * Whether a live API key is configured in the environment.
     */
    public function isConfigured(): bool;

    /**
     * Safe, non-secret provider diagnostics.
     *
     * @return array<string, mixed>
     */
    public function getConfigSummary(): array;
}
