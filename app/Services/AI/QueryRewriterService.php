<?php

namespace App\Services\AI;

use App\Contracts\AI\ChatCompletionService;
use App\DTO\AI\ChatMessage;
use App\Models\Document;
use Illuminate\Support\Str;
use Throwable;

class QueryRewriterService
{
    public function __construct(
        private readonly ChatCompletionService $chat,
        private readonly PromptLoader $prompts,
    ) {}

    /**
     * @param  list<ChatMessage>  $history
     */
    public function rewrite(string $question, array $history, ?Document $focusDocument = null): string
    {
        $question = trim($question);

        if ($question === '' || $history === [] || ! config('sentria.ai.query_rewrite_enabled', true)) {
            return $question;
        }

        $recent = array_slice($history, -4);

        if ($this->chat instanceof HashChatCompletionService) {
            return $this->heuristicRewrite($question, $recent, $focusDocument);
        }

        $lines = [];

        if ($focusDocument !== null) {
            $lines[] = "Focus document: {$focusDocument->title}"
                .($focusDocument->reference_number ? " ({$focusDocument->reference_number})" : '');
        }

        $lines[] = 'Conversation history:';
        foreach ($recent as $message) {
            $content = Str::limit(trim($message->content), 400, '…');
            $lines[] = strtoupper($message->role).": {$content}";
        }

        $lines[] = '';
        $lines[] = "Latest follow-up question: {$question}";

        try {
            $system = $this->prompts->load('query_rewrite_system');
            $result = $this->chat->complete(
                $system,
                [new ChatMessage('user', implode("\n", $lines))],
                ['mode' => 'rewrite', 'temperature' => 0.0],
            );

            $rewritten = trim(strip_tags($result->content), " \t\n\r\0\x0B\"'");

            if ($rewritten === '' || mb_strlen($rewritten, 'UTF-8') > 500) {
                return $question;
            }

            return $rewritten;
        } catch (Throwable) {
            return $this->heuristicRewrite($question, $recent, $focusDocument);
        }
    }

    /**
     * @param  list<ChatMessage>  $recent
     */
    private function heuristicRewrite(string $question, array $recent, ?Document $focusDocument): string
    {
        if (preg_match('/\b(?:Ordinance|Resolution)\s+(?:No\.?\s*)?[A-Z0-9-]+/i', $question) === 1) {
            return $question;
        }

        $previousUser = null;

        foreach (array_reverse($recent) as $message) {
            if ($message->role === 'user' && trim($message->content) !== '') {
                $previousUser = trim($message->content);
                break;
            }
        }

        $parts = [];

        if ($focusDocument !== null) {
            $parts[] = $focusDocument->title;
        } elseif ($previousUser !== null) {
            $parts[] = Str::limit($previousUser, 180, '');
        }

        $parts[] = $question;

        return trim(implode(' ', array_unique(array_filter($parts))));
    }
}
