<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\ChamberMediaController;
use App\Models\AgendaItem;
use App\Models\AgendaItemAttachment;
use App\Models\ChamberMedia;
use App\Models\LegislativeSession;
use App\Services\Sessions\AgendaAttachmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class AgendaAttachmentController extends Controller
{
    public function __construct(
        private readonly AgendaAttachmentService $attachments,
    ) {}

    public function store(Request $request, LegislativeSession $session, AgendaItem $agendaItem): RedirectResponse
    {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);
        $this->authorize('create', AgendaItem::class);

        $user = $this->requireUser($request);
        $maxKb = (int) config('sentria.media.max_kilobytes', 256000);

        $validated = $request->validate([
            'chamber_media_id' => ['nullable', 'ulid', 'exists:chamber_media,id', 'required_without:file'],
            'file' => ['nullable', 'file', 'max:'.$maxKb, 'required_without:chamber_media_id'],
            'title' => ['nullable', 'string', 'max:255'],
            'save_to_library' => ['sometimes', 'boolean'],
            'auto_attach_category' => ['nullable', 'string', 'in:convocation'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        if (! empty($validated['chamber_media_id'])) {
            $media = ChamberMedia::query()->find($validated['chamber_media_id']);
            abort_unless($media instanceof ChamberMedia, 404);

            $this->attachments->attachFromLibrary(
                $session,
                $agendaItem,
                $media,
                $validated['title'] ?? null,
                $user,
            );
        } else {
            /** @var UploadedFile $file */
            $file = $request->file('file');

            $this->attachments->attachUploadedFile(
                $session,
                $agendaItem,
                $file,
                [
                    'title' => $validated['title'] ?? null,
                    'save_to_library' => (bool) ($validated['save_to_library'] ?? false),
                    'auto_attach_category' => $validated['auto_attach_category'] ?? null,
                    'duration_seconds' => $validated['duration_seconds'] ?? null,
                ],
                $user,
            );
        }

        return back()->with('success', 'sessions.attachments.added');
    }

    public function update(
        Request $request,
        LegislativeSession $session,
        AgendaItem $agendaItem,
        AgendaItemAttachment $attachment,
    ): RedirectResponse {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);
        abort_unless($attachment->agenda_item_id === $agendaItem->getKey(), 404);
        $this->authorize('update', $agendaItem);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
        ]);

        $this->attachments->rename($attachment, $validated['title'], $this->requireUser($request));

        return back()->with('success', 'sessions.attachments.updated');
    }

    public function reorder(Request $request, LegislativeSession $session, AgendaItem $agendaItem): RedirectResponse
    {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);
        $this->authorize('reorder', AgendaItem::class);

        /** @var list<string> $orderedIds */
        $orderedIds = $request->validate([
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['required', 'ulid'],
        ])['ordered_ids'];

        $this->attachments->reorder($agendaItem, $orderedIds);

        return back()->with('success', 'sessions.attachments.reordered');
    }

    public function destroy(
        Request $request,
        LegislativeSession $session,
        AgendaItem $agendaItem,
        AgendaItemAttachment $attachment,
    ): RedirectResponse {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);
        abort_unless($attachment->agenda_item_id === $agendaItem->getKey(), 404);
        $this->authorize('delete', $agendaItem);

        $this->attachments->delete($session, $attachment, $this->requireUser($request));

        return back()->with('success', 'sessions.attachments.deleted');
    }

    public function stream(
        Request $request,
        LegislativeSession $session,
        AgendaItem $agendaItem,
        AgendaItemAttachment $attachment,
    ): HttpResponse {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);
        abort_unless($attachment->agenda_item_id === $agendaItem->getKey(), 404);
        $this->authorize('view', $session);

        $attachment->loadMissing('chamberMedia');

        $wantPreview = $request->query('variant') === 'preview';
        $wantDownload = $request->boolean('download');

        $diskName = $attachment->resolvedDisk();
        $path = $wantPreview ? $attachment->resolvedPreviewPdfPath() : $attachment->resolvedStoragePath();
        $mimeType = $wantPreview ? 'application/pdf' : $attachment->mime_type;
        $filename = $wantPreview
            ? (pathinfo($attachment->original_filename, PATHINFO_FILENAME) ?: 'preview').'.pdf'
            : $attachment->original_filename;

        abort_unless(is_string($path) && $path !== '', 404);

        $disk = Storage::disk($diskName);
        abort_unless($disk->exists($path), 404);

        return ChamberMediaController::streamFromDisk($diskName, $path, $mimeType, $filename, $wantDownload);
    }
}
