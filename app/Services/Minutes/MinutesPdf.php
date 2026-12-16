<?php

namespace App\Services\Minutes;

use App\Models\Minutes;
use App\Models\User;
use App\Services\AI\LegislativeMinutesGenerator;
use App\Services\AI\MinutesDiscussionSummarizer;
use App\Services\Branding\BrandingService;
use App\States\Minutes\AiDraft;
use App\States\Minutes\Approval;
use App\States\Minutes\Archive;
use App\States\Minutes\FinalMinutes;
use Barryvdh\DomPDF\PDF;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MinutesPdf
{
    public function __construct(
        private readonly BrandingService $branding,
    ) {}

    public function download(Minutes $minutes): Response
    {
        $minutes->loadMissing([
            'session.presidingOfficer',
            'session.secretary',
            'preparer',
            'reviewer',
            'approver',
        ]);
        $session = $minutes->session;
        abort_unless($session !== null, 404);

        $fontDir = storage_path('fonts');

        if (! is_dir($fontDir)) {
            mkdir($fontDir, 0755, true);
        }

        /** @var PDF $pdf */
        $pdf = app('dompdf.wrapper');
        $pdf->loadView('minutes.pdf', $this->viewData($minutes));
        $pdf->setPaper('a4');
        $pdf->render();

        $this->applyPageChrome($pdf, $session->session_number);

        return $pdf->download($this->filename($session->session_number));
    }

    private function applyPageChrome(PDF $pdf, string $sessionNumber): void
    {
        $canvas = $pdf->getCanvas();
        $sessionLabel = $this->footerSessionNumber($sessionNumber);
        $lineHeight = 15.0;
        $pageOneStartY = 115.0;
        $otherPageStartY = 46.0;
        $bottomY = 775.0;
        $pageOneLines = (int) floor(($bottomY - $pageOneStartY) / $lineHeight) + 1;
        $otherPageLines = (int) floor(($bottomY - $otherPageStartY) / $lineHeight) + 1;

        $canvas->page_script(function (
            int $pageNumber,
            int $pageCount,
            Canvas $pageCanvas,
            FontMetrics $fontMetrics,
        ) use ($sessionLabel, $lineHeight, $pageOneStartY, $otherPageStartY, $bottomY, $pageOneLines, $otherPageLines): void {
            $regular = $fontMetrics->getFont('helvetica', 'normal');
            $bold = $fontMetrics->getFont('helvetica', 'bold');

            if (is_string($regular)) {
                $startY = $pageNumber === 1 ? $pageOneStartY : $otherPageStartY;
                $lineNo = $pageNumber === 1
                    ? 1
                    : 1 + $pageOneLines + (($pageNumber - 2) * $otherPageLines);

                for ($y = $startY; $y <= $bottomY; $y += $lineHeight) {
                    $label = (string) $lineNo;
                    $width = $fontMetrics->getTextWidth($label, $regular, 8);
                    $pageCanvas->text(46 - $width, $y, $label, $regular, 8, [0.22, 0.22, 0.22]);
                    $lineNo++;
                }
            }

            $footerFont = is_string($bold) ? $bold : (is_string($regular) ? $regular : null);

            if ($footerFont !== null) {
                $pageText = "Page {$pageNumber} of {$pageCount}";
                $pageWidth = $fontMetrics->getTextWidth($pageText, $footerFont, 9);
                $pageX = 547 - $pageWidth;
                $pageCanvas->text($pageX, 806, $pageText, $footerFont, 9, [0.1, 0.1, 0.1]);

                if ($sessionLabel !== '') {
                    $codeWidth = $fontMetrics->getTextWidth($sessionLabel, $footerFont, 7.5);
                    $pageCanvas->text($pageX - $codeWidth - 10, 807, $sessionLabel, $footerFont, 7.5, [0.2, 0.2, 0.2]);
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Minutes $minutes): array
    {
        $session = $minutes->session;
        abort_unless($session !== null, 404);

        $brand = $this->branding->snapshot();
        $seal = $this->sealPath($brand->logoPath);
        $when = $session->adjourned_at ?? $session->actual_start_at ?? $session->scheduled_start_at;
        $isFinalized = $minutes->status instanceof FinalMinutes || $minutes->status instanceof Archive;
        $isCertified = $isFinalized || $minutes->status instanceof Approval;

        $secretary = $session->secretary;
        $presiding = $session->presidingOfficer;

        $secretaryName = $secretary instanceof User ? $this->signatureName($secretary) : null;
        $presidingName = $presiding instanceof User ? $this->signatureName($presiding) : null;

        $preparerName = $minutes->preparer instanceof User
            && $minutes->preparer->getKey() !== $session->secretary_id
            ? $minutes->preparer->display_name
            : null;
        $reviewerName = $minutes->reviewer instanceof User
            && $minutes->reviewer->getKey() !== $session->secretary_id
            ? $minutes->reviewer->display_name
            : null;

        $certifiedAt = $minutes->finalized_at ?? $minutes->approved_at;

        return [
            'locality' => $brand->locality,
            'organization' => $brand->name,
            'sealPath' => $seal,
            'formalTitleHtml' => $this->formalTitleHtml(
                $session->title,
                $brand->name,
                $brand->locality,
                $session->venue,
                $when?->copy()->timezone(LegislativeMinutesGenerator::DISPLAY_TIMEZONE)->format('F j, Y'),
            ),
            'showDraft' => ! $isFinalized,
            'aiBanner' => $minutes->status instanceof AiDraft ? LegislativeMinutesGenerator::DRAFT_BANNER : null,
            'bodyHtml' => $this->renderBodyHtml((string) $minutes->content, $isFinalized),
            'isCertified' => $isCertified,
            'certifiedDate' => $certifiedAt?->copy()->timezone(LegislativeMinutesGenerator::DISPLAY_TIMEZONE)->format('F j, Y'),
            'secretaryName' => $secretaryName,
            'secretaryTitle' => $secretary instanceof User && is_string($secretary->position_title) && trim($secretary->position_title) !== ''
                ? trim($secretary->position_title)
                : 'Secretary to the Sanggunian',
            'presidingName' => $presidingName,
            'presidingTitle' => $presiding instanceof User && is_string($presiding->position_title) && trim($presiding->position_title) !== ''
                ? trim($presiding->position_title)
                : null,
            'preparerName' => $preparerName,
            'reviewerName' => $reviewerName,
        ];
    }

    private function formalTitleHtml(
        string $sessionTitle,
        string $organization,
        ?string $locality,
        ?string $venue,
        ?string $dateLine,
    ): string {
        $parts = [
            'MINUTES OF THE '.mb_strtoupper(trim($sessionTitle), 'UTF-8'),
        ];

        $orgUpper = mb_strtoupper(trim($organization), 'UTF-8');

        if ($orgUpper !== '') {
            $parts[] = 'OF THE '.$orgUpper;
        }

        $localityUpper = mb_strtoupper(trim((string) $locality), 'UTF-8');

        if ($localityUpper !== '' && ! str_contains($orgUpper, $localityUpper)) {
            $parts[] = 'OF '.$localityUpper;
        }

        $venueUpper = mb_strtoupper(trim((string) $venue), 'UTF-8');

        if ($venueUpper !== '') {
            $venueUpper = preg_replace('/^THE\s+/', '', $venueUpper) ?? $venueUpper;
            $parts[] = 'HELD AT THE '.$venueUpper;
        }

        if (is_string($dateLine) && trim($dateLine) !== '') {
            $parts[] = 'ON '.mb_strtoupper(trim($dateLine), 'UTF-8');
        }

        $escaped = e(implode(' ', $parts));

        return preg_replace('/\b(\d+)(ST|ND|RD|TH)\b/', '$1<sup>$2</sup>', $escaped) ?? $escaped;
    }

    private function renderBodyHtml(string $content, bool $stripAiPrefix): string
    {
        $markdown = $this->bodyMarkdown($content, $stripAiPrefix);
        $markdown = $this->convertGroupedAttendanceToHtml($markdown);

        $html = Str::markdown($markdown, [
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
        ]);

        return preg_replace('/<li>(\s*\d+(?:\.\d+)+\b)/u', '<li class="sub-item">$1', $html) ?? $html;
    }

    /**
     * The page chrome already prints the sitting title and the draft marks.
     * Drop only the generator's opening heading and banner so a finalized PDF
     * does not repeat them, and keep every later section, including discussion
     * lines under each agenda item.
     */
    private function bodyMarkdown(string $content, bool $stripAiPrefix): string
    {
        $content = preg_replace('/\A#\s+Minutes\s+—\s+.*\R+/u', '', $content) ?? $content;
        $banner = preg_quote(LegislativeMinutesGenerator::DRAFT_BANNER, '/');
        $content = preg_replace('/\A>\s*'.$banner.'\s*\R+/u', '', ltrim($content)) ?? $content;

        if ($stripAiPrefix) {
            $prefix = preg_quote(MinutesDiscussionSummarizer::PREFIX, '/');
            $content = preg_replace('/^(\s*[-*]\s+)'.$prefix.'\s*/mu', '$1', $content) ?? $content;
        }

        return ltrim($content);
    }

    /**
     * Convert `### PRESENT:` / `### ON OFFICIAL BUSINESS:` / `### EXCUSED:` / `### ABSENT:`
     * attendance blocks into aligned two-column HTML tables matching printed Sanggunian minutes.
     */
    private function convertGroupedAttendanceToHtml(string $markdown): string
    {
        return preg_replace_callback(
            '/(^##\s+Attendance\R+)(.*?)(?=^##\s+|\z)/msu',
            function (array $matches): string {
                $sectionBody = trim($matches[2]);

                if (! preg_match('/^###\s+(PRESENT|ON OFFICIAL BUSINESS|EXCUSED|ABSENT):/m', $sectionBody)) {
                    return $matches[0];
                }

                $lines = preg_split('/\R/u', $sectionBody) ?: [];
                $groups = [];
                $currentLabel = null;

                foreach ($lines as $line) {
                    $trimmed = trim($line);

                    if ($trimmed === '') {
                        continue;
                    }

                    if (preg_match('/^###\s+(.+):$/u', $trimmed, $headMatch) === 1) {
                        $currentLabel = trim($headMatch[1]).':';
                        $groups[$currentLabel] = [];

                        continue;
                    }

                    if ($currentLabel !== null && preg_match('/^[-*]\s+(.+)$/u', $trimmed, $itemMatch) === 1) {
                        $groups[$currentLabel][] = trim($itemMatch[1]);
                    }
                }

                if ($groups === []) {
                    return $matches[0];
                }

                $html = ["\n"];

                foreach ($groups as $label => $entries) {
                    if ($entries === ['None']) {
                        $html[] = '<div class="attendance-inline"><span class="attendance-label">'.e($label).'</span><span class="attendance-none">None</span></div>';

                        continue;
                    }

                    $html[] = '<div class="attendance-group">';
                    $html[] = '<div class="attendance-label">'.e($label).'</div>';
                    $html[] = '<table class="attendance-table">';

                    foreach ($entries as $entry) {
                        $parts = preg_split('/\s+(?:—|–|-)\s+/u', $entry, 2);
                        $name = trim($parts[0] ?? $entry);
                        $role = isset($parts[1]) ? '- '.trim($parts[1]) : '';

                        $html[] = '<tr><td class="att-name">'.e($name).'</td><td class="att-role">'.e($role).'</td></tr>';
                    }

                    $html[] = '</table>';
                    $html[] = '</div>';
                }

                $html[] = "\n";

                return implode("\n", $html);
            },
            $markdown,
        ) ?? $markdown;
    }

    private function signatureName(User $user): string
    {
        $raw = trim((string) ($user->display_name ?: $user->fullName()));
        $stripped = preg_replace('/^(?:Honorable|Hon\.?)\s+/i', '', $raw) ?? $raw;

        return mb_strtoupper(trim($stripped), 'UTF-8');
    }

    private function sealPath(?string $logoPath): ?string
    {
        if ($logoPath === null || $logoPath === '') {
            return null;
        }

        if (! Storage::disk('public')->exists($logoPath)) {
            return null;
        }

        $absolute = Storage::disk('public')->path($logoPath);

        return is_file($absolute) ? $absolute : null;
    }

    private function filename(string $sessionNumber): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $sessionNumber) ?: 'minutes';

        return 'minutes-'.$safe.'.pdf';
    }

    private function footerSessionNumber(string $sessionNumber): string
    {
        if (mb_strlen($sessionNumber) <= 48) {
            return $sessionNumber;
        }

        return mb_substr($sessionNumber, 0, 45).'...';
    }
}
