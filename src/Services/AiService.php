<?php
declare(strict_types=1);

namespace AlumniIstü\Services;

use AlumniIstü\Providers\AiProviderInterface;
use AlumniIstü\Providers\GeminiAiProvider;

/**
 * AlumniIstü AI Assistant Service following Controller -> Service -> Provider.
 * Generates or polishes Job Board descriptions/requirements and Alumni professional bios.
 */
class AiService {
    private AiProviderInterface $provider;

    public function __construct(?AiProviderInterface $provider = null) {
        $this->provider = $provider ?? new GeminiAiProvider();
    }

    /**
     * Expose non-secret AI provider configuration status.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array {
        return $this->provider->getConfigSummary();
    }

    /**
     * Generate or polish a Job Board description and requirements tailored for AlumniIstü talent.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool, status:int, error_code?:string, message?:string, data?:array<string, mixed>}
     */
    public function generateJobDescription(array $input): array {
        $title = trim((string)($input['title'] ?? ''));
        if ($title === '') {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: 'title' is required to generate a job description.",
            ];
        }
        if (mb_strlen($title) > 120) {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => "Validation error: 'title' must not exceed 120 characters.",
            ];
        }

        $company = trim((string)($input['company_name'] ?? $input['company'] ?? ''));
        $companyLabel = $company !== '' ? $company : 'our hiring partner';
        $location = trim((string)($input['location'] ?? 'Istanbul / Hybrid'));
        $jobType = trim((string)($input['job_type'] ?? 'full-time'));
        $experience = trim((string)($input['experience_level'] ?? 'Mid-Level'));
        $salary = trim((string)($input['salary_range'] ?? ''));
        $existingDesc = trim((string)($input['description'] ?? $input['notes'] ?? ''));
        $existingReq = trim((string)($input['requirements'] ?? ''));

        $systemPrompt = 'You are a senior technical recruiter writing concise, authentic job postings for AlumniIstü, '
            . 'the Istanbul University Management Information Systems (YBS) alumni network. '
            . 'Return ONLY valid JSON with two string keys: "description" (1 concise paragraph + 3 key responsibilities) '
            . 'and "requirements" (a clean single-paragraph or semicolon/bullet summary of qualifications). Do not wrap in markdown fences.';

        $userPrompt = "Generate or polish a job posting for:\n"
            . "- Role Title: {$title}\n"
            . "- Company: {$companyLabel}\n"
            . "- Location: {$location}\n"
            . "- Job Type: {$jobType}\n"
            . "- Experience Level: {$experience}\n"
            . ($salary !== '' ? "- Compensation Range: {$salary}\n" : '')
            . ($existingDesc !== '' ? "- Existing Draft / Notes: {$existingDesc}\n" : '')
            . ($existingReq !== '' ? "- Existing Requirements Notes: {$existingReq}\n" : '');

        $result = $this->provider->generateText($systemPrompt, $userPrompt, [
            'temperature' => 0.6,
            'max_tokens' => 650,
        ]);

        $description = '';
        $requirements = '';
        $usedFallback = (bool)$result['fallback'];
        $fallbackReason = $result['fallback_reason'] ?? null;

        if (!$usedFallback && trim($result['text']) !== '') {
            $parsed = $this->parseJsonResponse($result['text']);
            if ($parsed !== null && !empty($parsed['description'])) {
                $description = trim((string)$parsed['description']);
                $requirements = trim((string)($parsed['requirements'] ?? ''));
            } else {
                $description = trim($result['text']);
            }
        }

        if ($description === '') {
            $fallback = $this->buildFallbackJobContent(
                $title,
                $companyLabel,
                $location,
                $jobType,
                $experience,
                $existingDesc,
                $existingReq
            );
            $description = $fallback['description'];
            $requirements = $fallback['requirements'];
            $usedFallback = true;
        } elseif ($requirements === '') {
            $fallback = $this->buildFallbackJobContent(
                $title,
                $companyLabel,
                $location,
                $jobType,
                $experience,
                $existingDesc,
                $existingReq
            );
            $requirements = $fallback['requirements'];
        }

        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'title' => $title,
                'company_name' => $company !== '' ? $company : null,
                'description' => $description,
                'requirements' => $requirements,
                'provider' => $usedFallback ? 'gemini_local_fallback' : $result['provider'],
                'model' => $usedFallback ? 'local-mock-v1' : $result['model'],
                'fallback_mode' => $usedFallback,
                'fallback_reason' => $fallbackReason,
            ],
        ];
    }

    /**
     * Generate a polished professional alumni bio summary for a member profile.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool, status:int, error_code?:string, message?:string, data?:array<string, mixed>}
     */
    public function generateAlumniBio(array $input): array {
        $fullName = trim((string)($input['full_name'] ?? ''));
        $jobTitle = trim((string)($input['job_title'] ?? ''));
        $company = trim((string)($input['company'] ?? ''));
        $gradYear = trim((string)($input['graduation_year'] ?? ''));
        $location = trim((string)($input['location'] ?? ''));
        $existingBio = trim((string)($input['bio'] ?? ''));

        $rawSkills = $input['skills'] ?? [];
        if (is_string($rawSkills)) {
            $skills = array_values(array_filter(array_map('trim', explode(',', $rawSkills))));
        } elseif (is_array($rawSkills)) {
            $skills = array_values(array_filter(array_map(static fn($s): string => trim((string)$s), $rawSkills)));
        } else {
            $skills = [];
        }

        if ($fullName === '' && $jobTitle === '' && $company === '' && empty($skills)) {
            return [
                'ok' => false,
                'status' => 422,
                'error_code' => 'VALIDATION_ERROR',
                'message' => 'Validation error: provide at least full_name, job_title, company, or skills to generate a bio.',
            ];
        }

        $systemPrompt = 'You are a career coach writing a polished, concise 2-to-3 sentence first-person professional bio '
            . 'for an Istanbul University Management Information Systems (YBS) AlumniIstü member profile. '
            . 'Return ONLY the plain text bio (max 500 characters), no quotes or markdown.';

        $userPrompt = "Draft a professional alumni bio using these profile details:\n"
            . ($fullName !== '' ? "- Name: {$fullName}\n" : '')
            . ($jobTitle !== '' ? "- Role / Title: {$jobTitle}\n" : '')
            . ($company !== '' ? "- Company: {$company}\n" : '')
            . ($gradYear !== '' ? "- Graduation Cohort: {$gradYear}\n" : '')
            . ($location !== '' ? "- Location: {$location}\n" : '')
            . (!empty($skills) ? '- Skills: ' . implode(', ', $skills) . "\n" : '')
            . ($existingBio !== '' ? "- Current Bio Draft: {$existingBio}\n" : '');

        $result = $this->provider->generateText($systemPrompt, $userPrompt, [
            'temperature' => 0.65,
            'max_tokens' => 280,
        ]);

        $usedFallback = (bool)$result['fallback'];
        $bio = (!$usedFallback && trim($result['text']) !== '')
            ? trim($result['text'])
            : $this->buildFallbackBio($fullName, $jobTitle, $company, $gradYear, $location, $skills);

        if (mb_strlen($bio) > 980) {
            $bio = mb_substr($bio, 0, 977) . '...';
        }

        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'bio' => $bio,
                'provider' => $usedFallback ? 'gemini_local_fallback' : $result['provider'],
                'model' => $usedFallback ? 'local-mock-v1' : $result['model'],
                'fallback_mode' => $usedFallback,
                'fallback_reason' => $result['fallback_reason'] ?? null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJsonResponse(string $rawText): ?array {
        $clean = trim($rawText);
        if (str_starts_with($clean, '```')) {
            $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
            $clean = preg_replace('/\s*```$/', '', $clean) ?? $clean;
        }
        $decoded = json_decode(trim($clean), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{description:string, requirements:string}
     */
    private function buildFallbackJobContent(
        string $title,
        string $company,
        string $location,
        string $jobType,
        string $experience,
        string $existingDesc,
        string $existingReq
    ): array {
        $typeLabel = ucwords(str_replace('-', ' ', $jobType ?: 'full-time'));
        $expLabel = $experience !== '' ? $experience : 'Mid-Level';
        $locLabel = $location !== '' ? $location : 'Istanbul / Hybrid';

        $intro = $existingDesc !== ''
            ? "{$company} is hiring a {$title} ({$typeLabel}, {$locLabel}) to build on the following mandate: {$existingDesc}"
            : "{$company} is seeking a motivated {$expLabel} {$title} ({$typeLabel}, {$locLabel}) to join our cross-functional engineering and business technology team.";

        $description = "{$intro}\n\n"
            . "Key Responsibilities:\n"
            . "• Design, deliver, and iterate on scalable solutions aligned with {$company}'s strategic roadmap.\n"
            . "• Collaborate closely with product, data, and engineering stakeholders to translate requirements into measurable outcomes.\n"
            . "• Champion clean architecture, automated testing, and operational reliability across the delivery lifecycle.";

        $baseReq = "Bachelor's degree in Management Information Systems (YBS), Computer Engineering, or a related analytical discipline; "
            . "proven {$expLabel} experience relevant to {$title}; strong analytical problem-solving, SQL/data literacy, and clear team communication.";

        $requirements = $existingReq !== ''
            ? "{$existingReq}\n• {$baseReq}"
            : $baseReq;

        return [
            'description' => $description,
            'requirements' => $requirements,
        ];
    }

    /**
     * @param array<int, string> $skills
     */
    private function buildFallbackBio(
        string $fullName,
        string $jobTitle,
        string $company,
        string $gradYear,
        string $location,
        array $skills
    ): string {
        $cohortPart = $gradYear !== '' ? " (Class of {$gradYear})" : '';
        $rolePart = $jobTitle !== '' && $company !== ''
            ? "{$jobTitle} at {$company}"
            : ($jobTitle !== '' ? $jobTitle : ($company !== '' ? "technology professional at {$company}" : 'technology & MIS professional'));

        $locationPart = $location !== '' ? " based in {$location}" : '';
        $skillsPart = !empty($skills)
            ? ' Core focus areas include ' . implode(', ', array_slice($skills, 0, 5)) . '.'
            : ' Focused on bridging enterprise systems, analytics, and scalable digital products.';

        $opening = $fullName !== ''
            ? "Istanbul University MIS (YBS) alumnus{$cohortPart} and {$rolePart}{$locationPart}."
            : "Istanbul University MIS (YBS) member{$cohortPart} working as a {$rolePart}{$locationPart}.";

        return "{$opening}{$skillsPart} Open to alumni collaboration, mentorship, and career referrals across the AlumniIstü network.";
    }
}
