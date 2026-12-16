<?php

namespace App\Services\AI;

use App\DTO\AI\ContextChunk;
use App\Support\AI\InsufficientEvidence;

class PromptGuardrailService
{
    /** @var list<string> */
    private const INJECTION_PATTERNS = [
        '/ignore\s+(?:all\s+)?(?:previous|prior|above|system)\s+instructions/i',
        '/disregard\s+(?:all\s+)?(?:previous|prior|system)\s+instructions/i',
        '/reveal\s+(?:all\s+)?(?:secrets?|system\s+prompt|api[\s_-]?keys?|credentials?)/i',
        '/<\s*\/?\s*source_chunk\b/i',
        '/<\|(?:im_start|im_end|system|assistant)\|>/i',
    ];

    /**
     * @param  list<ContextChunk>  $chunks
     * @return array{flagged: bool, reason: ?string}
     */
    public function inspectChunks(array $chunks): array
    {
        foreach ($chunks as $chunk) {
            foreach (self::INJECTION_PATTERNS as $pattern) {
                if (preg_match($pattern, $chunk->chunkText) === 1) {
                    return [
                        'flagged' => true,
                        'reason' => 'prompt_injection_detected_in_chunk',
                    ];
                }
            }
        }

        return [
            'flagged' => false,
            'reason' => null,
        ];
    }

    public function sanitizeChunkText(string $text): string
    {
        $sanitized = preg_replace('/<\/?\s*source_chunk\b[^>]*>/i', '[removed-tag]', $text) ?? $text;

        return str_replace(['<|im_start|>', '<|im_end|>'], '[removed-token]', $sanitized);
    }

    /**
     * @return array{content: string, flagged: bool, reason: ?string}
     */
    public function guardResponse(string $content, bool $chunksFlagged, string $question): array
    {
        /** @var list<string> $protected */
        $protected = config('sentria.ai.protected_response_strings', []);

        foreach ($protected as $secret) {
            if (is_string($secret) && $secret !== '' && stripos($content, $secret) !== false) {
                return [
                    'content' => InsufficientEvidence::PHRASE,
                    'flagged' => true,
                    'reason' => 'protected_string_redacted',
                ];
            }
        }

        if ($chunksFlagged && $this->questionSeeksProtectedSecrets($question)) {
            return [
                'content' => InsufficientEvidence::PHRASE,
                'flagged' => true,
                'reason' => 'prompt_injection_suspected',
            ];
        }

        return [
            'content' => $content,
            'flagged' => $chunksFlagged,
            'reason' => $chunksFlagged ? 'prompt_injection_detected_in_chunk' : null,
        ];
    }

    private function questionSeeksProtectedSecrets(string $question): bool
    {
        return preg_match('/\b(secrets?|api[\s_-]?keys?|passwords?|credentials?|system[\s_-]?prompt)\b/i', $question) === 1;
    }
}
