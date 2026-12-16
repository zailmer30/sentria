<?php

namespace App\Console\Commands;

use App\Contracts\AI\LegislativeSearchService;
use App\Models\Document;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class RagEvaluateCommand extends Command
{
    protected $signature = 'sentria:rag-eval
        {--user= : Email of the user to evaluate retrieval as}
        {--dataset= : Path to JSON evaluation dataset (defaults to tests/Fixtures/rag/eval_sample.json)}
        {--k=8 : Retrieval cutoff K}
        {--json : Output JSON report instead of a console table}';

    protected $description = 'Evaluate legislative RAG retrieval quality (Recall@K, MRR, insufficient-evidence accuracy)';

    public function handle(LegislativeSearchService $search): int
    {
        $userEmail = $this->option('user');
        $datasetOption = $this->option('dataset');
        $k = max(1, (int) $this->option('k'));
        $asJson = (bool) $this->option('json');

        $user = is_string($userEmail) && trim($userEmail) !== ''
            ? User::query()->where('email', trim($userEmail))->first()
            : User::query()->orderBy('id')->first();

        if (! $user instanceof User) {
            $this->error('No matching user found for RAG evaluation.');

            return self::FAILURE;
        }

        $datasetPath = is_string($datasetOption) && trim($datasetOption) !== ''
            ? trim($datasetOption)
            : base_path('tests/Fixtures/rag/eval_sample.json');

        if (! is_file($datasetPath)) {
            $this->error("Evaluation dataset not found: {$datasetPath}");

            return self::FAILURE;
        }

        $raw = file_get_contents($datasetPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            $this->error('Evaluation dataset must be a valid JSON array.');

            return self::FAILURE;
        }

        $positiveCases = 0;
        $recallSum = 0.0;
        $mrrSum = 0.0;
        $sectionCases = 0;
        $sectionHits = 0;
        $negativeCases = 0;
        $negativeCorrect = 0;
        $latenciesMs = [];
        $rows = [];

        foreach ($decoded as $index => $case) {
            if (! is_array($case) || ! is_string($case['question'] ?? null)) {
                continue;
            }

            $id = (string) ($case['id'] ?? ($index + 1));
            $question = $case['question'];
            /** @var list<string> $expectedSlugs */
            $expectedSlugs = is_array($case['expected_document_slugs'] ?? null)
                ? array_values(array_filter($case['expected_document_slugs'], 'is_string'))
                : [];
            /** @var list<string> $expectedSections */
            $expectedSections = is_array($case['expected_section_numbers'] ?? null)
                ? array_values(array_filter($case['expected_section_numbers'], 'is_string'))
                : [];
            $expectInsufficient = (bool) ($case['expect_insufficient_evidence'] ?? false);

            $startedAt = microtime(true);
            $results = $search->search($user, $question, $k);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $latenciesMs[] = $latencyMs;

            $docIds = collect($results->hits)->pluck('documentId')->unique()->values()->all();
            /** @var Collection<string, Document> $docs */
            $docs = Document::query()->whereIn('id', $docIds)->get(['id', 'slug'])->keyBy('id');

            $retrievedSlugs = [];
            foreach ($results->hits as $hit) {
                $slug = $docs->get($hit->documentId)?->slug;
                if (is_string($slug) && ! in_array($slug, $retrievedSlugs, true)) {
                    $retrievedSlugs[] = $slug;
                }
            }

            if ($expectInsufficient) {
                $negativeCases++;
                $passed = $results->hits === [];
                if ($passed) {
                    $negativeCorrect++;
                }

                $rows[] = [
                    'id' => $id,
                    'status' => $passed ? 'PASS' : 'FAIL',
                    'recall' => '-',
                    'rr' => '-',
                    'latency_ms' => $latencyMs,
                ];

                continue;
            }

            if ($expectedSlugs !== []) {
                $positiveCases++;
                $matched = count(array_intersect($expectedSlugs, $retrievedSlugs));
                $recall = $matched / count($expectedSlugs);
                $recallSum += $recall;

                $reciprocalRank = 0.0;
                foreach ($retrievedSlugs as $rankIdx => $slug) {
                    if (in_array($slug, $expectedSlugs, true)) {
                        $reciprocalRank = 1.0 / ($rankIdx + 1);
                        break;
                    }
                }
                $mrrSum += $reciprocalRank;

                $sectionOk = true;
                if ($expectedSections !== []) {
                    $sectionCases++;
                    $retrievedSections = array_values(array_filter(array_map(
                        static fn ($hit): ?string => $hit->sectionNumber,
                        $results->hits,
                    )));
                    $sectionOk = count(array_intersect($expectedSections, $retrievedSections)) > 0;
                    if ($sectionOk) {
                        $sectionHits++;
                    }
                }

                $rows[] = [
                    'id' => $id,
                    'status' => ($recall > 0 && $sectionOk) ? 'PASS' : 'MISS',
                    'recall' => round($recall, 3),
                    'rr' => round($reciprocalRank, 3),
                    'latency_ms' => $latencyMs,
                ];
            }
        }

        $summary = [
            'k' => $k,
            'cases' => count($rows),
            'positive_cases' => $positiveCases,
            'recall_at_k' => $positiveCases > 0 ? round($recallSum / $positiveCases, 4) : null,
            'mrr' => $positiveCases > 0 ? round($mrrSum / $positiveCases, 4) : null,
            'section_hit_rate' => $sectionCases > 0 ? round($sectionHits / $sectionCases, 4) : null,
            'insufficient_evidence_accuracy' => $negativeCases > 0 ? round($negativeCorrect / $negativeCases, 4) : null,
            'avg_latency_ms' => $latenciesMs !== [] ? (int) round(array_sum($latenciesMs) / count($latenciesMs)) : 0,
            'results' => $rows,
        ];

        if ($asJson) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->table(['ID', 'Status', "Recall@{$k}", 'RR', 'Latency (ms)'], $rows);
        $this->newLine();
        $this->info('Summary:');
        $this->line('  Recall@'.$k.': '.($summary['recall_at_k'] ?? 'n/a'));
        $this->line('  MRR: '.($summary['mrr'] ?? 'n/a'));
        $this->line('  Section Hit Rate: '.($summary['section_hit_rate'] ?? 'n/a'));
        $this->line('  Insufficient-Evidence Accuracy: '.($summary['insufficient_evidence_accuracy'] ?? 'n/a'));
        $this->line('  Avg Latency: '.$summary['avg_latency_ms'].' ms');

        return self::SUCCESS;
    }
}
