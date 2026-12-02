<?php
declare(strict_types=1);

namespace AlumniIstü\Controllers;

use AlumniIstü\Core\Response;
use AlumniIstü\Services\AiService;

/**
 * AI Assistant API Controller following Controller -> AiService -> AiProviderInterface.
 * Never calls cURL or external AI APIs directly.
 */
class AiApiController {
    private AiService $aiService;

    public function __construct(?AiService $aiService = null) {
        $this->aiService = $aiService ?? new AiService();
    }

    /**
     * GET /api/v1/ai/status
     * Return non-secret AI provider configuration readiness.
     */
    public function status(): void {
        Response::json([
            'status' => 'success',
            'data' => $this->aiService->getStatus(),
        ], 200);
    }

    /**
     * POST /api/v1/ai/job-description
     * Generate or polish Job Board description & requirements from posting context.
     */
    public function generateJobDescription(): void {
        $input = $this->getRequestPayload();
        $result = $this->aiService->generateJobDescription($input);

        if (!$result['ok']) {
            Response::json([
                'status' => 'error',
                'code' => $result['status'],
                'error_code' => $result['error_code'] ?? 'AI_GENERATION_FAILED',
                'message' => $result['message'] ?? 'Failed to generate job description.',
            ], $result['status']);
            return;
        }

        Response::json([
            'status' => 'success',
            'message' => !empty($result['data']['fallback_mode'])
                ? 'Job description generated using local AI fallback mode.'
                : 'Job description generated successfully via Gemini AI.',
            'data' => $result['data'],
        ], 200);
    }

    /**
     * POST /api/v1/ai/alumni-bio
     * Generate a polished professional bio summary for an AlumniIstü profile.
     */
    public function generateAlumniBio(): void {
        $input = $this->getRequestPayload();
        $result = $this->aiService->generateAlumniBio($input);

        if (!$result['ok']) {
            Response::json([
                'status' => 'error',
                'code' => $result['status'],
                'error_code' => $result['error_code'] ?? 'AI_GENERATION_FAILED',
                'message' => $result['message'] ?? 'Failed to generate alumni bio.',
            ], $result['status']);
            return;
        }

        Response::json([
            'status' => 'success',
            'message' => !empty($result['data']['fallback_mode'])
                ? 'Alumni bio generated using local AI fallback mode.'
                : 'Alumni bio generated successfully via Gemini AI.',
            'data' => $result['data'],
        ], 200);
    }

    private function getRequestPayload(): array {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $_POST;
    }
}
