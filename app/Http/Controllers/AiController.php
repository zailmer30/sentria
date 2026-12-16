<?php

namespace App\Http\Controllers;

use App\Contracts\AI\RAGService;
use App\DTO\AI\RagCitation;
use App\DTO\AI\SearchFilters;
use App\Enums\DocumentType;
use App\Http\Requests\Ai\AskLegislativeAiRequest;
use App\Models\AiCitation;
use App\Models\AiConversation;
use App\Models\Document;
use App\Models\DocumentEmbedding;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\Models\User;
use App\Services\AI\LegislativeLifecycleResolver;
use App\Services\Documents\DocumentAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class AiController extends Controller
{
    public function __construct(
        private readonly RAGService $rag,
        private readonly DocumentAccessService $access,
        private readonly LegislativeLifecycleResolver $lifecycleResolver,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->requireUser($request);
        abort_unless($user->can('ai.use'), 403);

        $conversations = AiConversation::query()
            ->where('user_id', $user->getKey())
            ->where('is_archived', false)
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->limit(30)
            ->get();

        $conversationPayload = [];

        foreach ($conversations as $conversation) {
            $lastMessageAt = $conversation->last_message_at;

            $conversationPayload[] = [
                'id' => (string) $conversation->getKey(),
                'title' => $conversation->title ?? ($user->locale === 'fil'
                    ? 'Walang pamagat na pag-uusap'
                    : 'Untitled conversation'),
                'last_message_at' => $lastMessageAt instanceof Carbon
                    ? $lastMessageAt->toIso8601String()
                    : null,
                'message_count' => (int) $conversation->message_count,
            ];
        }

        return Inertia::render('Ai/Index', [
            'conversations' => $conversationPayload,
            'filter_options' => $this->buildFilterOptions($user),
            'can' => [
                'search' => $user->can('ai.search'),
                'compare' => $user->can('ai.compare'),
                'consistency' => $user->can('ai.checkConsistency'),
            ],
        ]);
    }

    public function ask(AskLegislativeAiRequest $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $validated = $request->validated();

        $documentContext = null;

        if (! empty($validated['document_slug'])) {
            $documentContext = Document::query()->where('slug', $validated['document_slug'])->first();
            abort_unless($documentContext !== null, 404);
            $this->authorize('view', $documentContext);
        }

        /** @var array<string, mixed> $rawFilters */
        $rawFilters = is_array($validated['filters'] ?? null) ? $validated['filters'] : [];
        $filters = new SearchFilters(
            focusDocumentId: $documentContext?->getKey(),
            documentType: isset($rawFilters['document_type']) ? (string) $rawFilters['document_type'] : null,
            legislativeStatus: isset($rawFilters['legislative_status']) ? (string) $rawFilters['legislative_status'] : null,
            seriesYear: isset($rawFilters['series_year']) ? (int) $rawFilters['series_year'] : null,
        );

        $result = $this->rag->ask(
            user: $user,
            question: $validated['question'],
            conversationId: $validated['conversation_id'] ?? null,
            documentContext: $documentContext,
            filters: $filters,
        );

        return response()->json([
            'conversation_id' => $result->conversationId,
            'message' => [
                'id' => $result->messageId,
                'role' => 'assistant',
                'content' => $result->content,
                'model' => $result->model,
                'insufficient_evidence' => $result->insufficientEvidence,
                'citations' => array_map(
                    static fn (RagCitation $citation): array => [
                        'id' => $citation->id,
                        'document_id' => $citation->documentId,
                        'document_slug' => $citation->documentSlug,
                        'document_title' => $citation->documentTitle,
                        'page_number' => $citation->pageNumber,
                        'section_heading' => $citation->sectionHeading,
                        'section_number' => $citation->sectionNumber,
                        'quote' => $citation->quote,
                        'similarity' => $citation->similarity,
                        'citation_number' => $citation->citationNumber,
                        'legislative_status' => $citation->legislativeStatusLabel,
                        'lifecycle_warning' => $citation->lifecycleWarning,
                        'url' => route('documents.show', $citation->documentSlug).self::citationQuery(
                            $citation->pageNumber,
                            $citation->sectionNumber,
                        ),
                    ],
                    $result->citations,
                ),
            ],
        ]);
    }

    public function show(Request $request, AiConversation $conversation): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_unless($user->can('ai.use'), 403);
        abort_unless($conversation->user_id === $user->getKey(), 403);

        $conversation->load([
            'messages.citations.document.ordinance.repealedBy',
            'messages.citations.document.ordinance.amendments',
            'messages.citations.document.resolution',
            'messages.citations.document.committee',
            'messages.citations.embedding',
        ]);

        $messagesPayload = [];

        foreach ($conversation->messages as $message) {
            $citationsPayload = [];

            foreach ($message->citations as $citation) {
                /** @var AiCitation $citation */
                $document = $citation->document;
                $embedding = $citation->embedding;
                $slug = $document?->slug;
                $sectionNumber = $embedding instanceof DocumentEmbedding ? $embedding->section_number : null;
                $sectionHeading = $embedding instanceof DocumentEmbedding ? $embedding->section_heading : null;
                $lifecycle = $document instanceof Document ? $this->lifecycleResolver->resolve($document) : null;

                $citationsPayload[] = [
                    'id' => $citation->getKey(),
                    'document_id' => $citation->document_id,
                    'document_slug' => $slug,
                    'document_title' => $document?->title,
                    'page_number' => $citation->page_number,
                    'section_heading' => $sectionHeading,
                    'section_number' => $sectionNumber,
                    'quote' => $citation->quote,
                    'similarity' => $citation->similarity,
                    'citation_number' => $lifecycle?->citationNumber,
                    'legislative_status' => $lifecycle?->statusLabel,
                    'lifecycle_warning' => $lifecycle?->warning,
                    'url' => $slug !== null
                        ? route('documents.show', $slug).self::citationQuery($citation->page_number, $sectionNumber)
                        : null,
                ];
            }

            $messagesPayload[] = [
                'id' => $message->getKey(),
                'role' => $message->role,
                'content' => $message->content,
                'created_at' => $message->created_at?->toIso8601String(),
                'citations' => $citationsPayload,
            ];
        }

        return response()->json([
            'conversation' => [
                'id' => $conversation->getKey(),
                'title' => $conversation->title,
                'messages' => $messagesPayload,
            ],
        ]);
    }

    public function destroy(Request $request, AiConversation $conversation): JsonResponse
    {
        $user = $this->requireUser($request);
        abort_unless($user->can('ai.use'), 403);
        abort_unless($conversation->user_id === $user->getKey(), 403);

        $conversation->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array{
     *     document_types: list<array{value: string, label: string}>,
     *     years: list<int>,
     *     documents: list<array{slug: string, title: string, reference_number: string|null}>,
     * }
     */
    private function buildFilterOptions(User $user): array
    {
        $documentTypes = array_map(
            static fn (DocumentType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ],
            DocumentType::cases(),
        );

        $ordYears = Ordinance::query()->distinct()->pluck('series_year')->all();
        $resYears = Resolution::query()->distinct()->pluck('series_year')->all();
        $years = array_values(array_unique(array_map('intval', [...$ordYears, ...$resYears])));
        rsort($years);

        if ($years === []) {
            $years = [(int) now()->year];
        }

        $documents = $user->can('documents.view')
            ? array_values(Document::query()
                ->tap(fn ($builder) => $this->access->scopeVisibleTo($builder, $user))
                ->latest('updated_at')
                ->limit(50)
                ->get(['id', 'slug', 'title', 'reference_number'])
                ->map(static fn (Document $doc): array => [
                    'slug' => (string) $doc->slug,
                    'title' => (string) $doc->title,
                    'reference_number' => $doc->reference_number,
                ])
                ->all())
            : [];

        return [
            'document_types' => array_values($documentTypes),
            'years' => $years,
            'documents' => $documents,
        ];
    }

    private static function citationQuery(?int $pageNumber, ?string $sectionNumber): string
    {
        $params = [];

        if ($pageNumber !== null) {
            $params['page'] = $pageNumber;
        }

        if ($sectionNumber !== null && $sectionNumber !== '') {
            $params['section'] = $sectionNumber;
        }

        return $params === [] ? '' : '?'.http_build_query($params);
    }
}
