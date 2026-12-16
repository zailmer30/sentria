<?php

use App\Contracts\AI\ChatCompletionService;
use App\DTO\AI\ChatMessage;
use App\DTO\AI\ChatResult;
use App\Services\AI\PromptLoader;
use App\Services\AI\QueryRewriterService;

it('passes through turn-1 questions unchanged without calling chat completion', function (): void {
    $calls = 0;

    $fakeChat = new class($calls) implements ChatCompletionService
    {
        public function __construct(public int &$calls) {}

        public function complete(string $system, array $messages, array $options = []): ChatResult
        {
            $this->calls++;

            return new ChatResult('unused', 'test', 1, 1);
        }

        public function modelName(): string
        {
            return 'test';
        }
    };

    $rewriter = new QueryRewriterService($fakeChat, app(PromptLoader::class));
    $result = $rewriter->rewrite('What is the curfew hour?', []);

    expect($result)->toBe('What is the curfew hour?')
        ->and($calls)->toBe(0);
});

it('rewrites follow-up questions on turn 2+ using recent history', function (): void {
    $fakeChat = new class implements ChatCompletionService
    {
        public function complete(string $system, array $messages, array $options = []): ChatResult
        {
            expect($options['mode'] ?? null)->toBe('rewrite');

            return new ChatResult('penalties under Ordinance No. 2025-014 curfew', 'test', 5, 6);
        }

        public function modelName(): string
        {
            return 'test';
        }
    };

    $rewriter = new QueryRewriterService($fakeChat, app(PromptLoader::class));
    $history = [
        new ChatMessage('user', 'Tell me about Ordinance No. 2025-014 on youth curfew.'),
        new ChatMessage('assistant', 'Ordinance No. 2025-014 sets curfew hours from 10 PM to 4 AM [1].'),
    ];

    $result = $rewriter->rewrite('What are its penalties?', $history);

    expect($result)->toBe('penalties under Ordinance No. 2025-014 curfew');
});
