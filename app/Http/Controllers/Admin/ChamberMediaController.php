<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgendaItem;
use App\Models\ChamberMedia;
use App\Models\User;
use App\Services\Sessions\ChamberMediaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class ChamberMediaController extends Controller
{
    public function __construct(
        private readonly ChamberMediaService $media,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        $items = ChamberMedia::query()
            ->with('uploader')
            ->orderBy('default_position')
            ->orderBy('created_at')
            ->get()
            ->map(fn (ChamberMedia $item): array => self::serialize($item))
            ->values()
            ->all();

        return Inertia::render('Admin/Settings/ChamberMedia', [
            'media_items' => $items,
            'max_kilobytes' => (int) config('sentria.media.max_kilobytes', 256000),
            'soffice_available' => $this->sofficeAvailable(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        $maxKb = (int) config('sentria.media.max_kilobytes', 256000);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKb],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'auto_attach_category' => ['nullable', 'string', 'in:convocation'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        $this->media->store($file, [
            'title' => $validated['title'] ?? null,
            'description' => $validated['description'] ?? null,
            'auto_attach_category' => $validated['auto_attach_category'] ?? null,
            'duration_seconds' => $validated['duration_seconds'] ?? null,
        ], $user);

        return back()->with('success', 'settings.chamber_media.created');
    }

    public function update(Request $request, ChamberMedia $chamberMedia): RedirectResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'auto_attach_category' => ['nullable', 'string', 'in:convocation'],
        ]);

        $this->media->update($chamberMedia, $validated, $user);

        return back()->with('success', 'settings.chamber_media.updated');
    }

    public function reorder(Request $request): RedirectResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        /** @var list<string> $orderedIds */
        $orderedIds = $request->validate([
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['required', 'ulid'],
        ])['ordered_ids'];

        $this->media->reorder($orderedIds);

        return back()->with('success', 'settings.chamber_media.reordered');
    }

    public function destroy(Request $request, ChamberMedia $chamberMedia): RedirectResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        $this->media->delete($chamberMedia, $user);

        return back()->with('success', 'settings.chamber_media.deleted');
    }

    public function stream(Request $request, ChamberMedia $chamberMedia): HttpResponse
    {
        $user = $this->requireUser($request);
        $this->authorizeManage($user);

        $wantPreview = $request->query('variant') === 'preview';
        $wantDownload = $request->boolean('download');

        $path = $wantPreview ? $chamberMedia->preview_pdf_path : $chamberMedia->storage_path;
        $mimeType = $wantPreview ? 'application/pdf' : $chamberMedia->mime_type;
        $filename = $wantPreview
            ? (pathinfo($chamberMedia->original_filename, PATHINFO_FILENAME) ?: 'preview').'.pdf'
            : $chamberMedia->original_filename;

        abort_unless(is_string($path) && $path !== '', 404);

        $disk = Storage::disk($chamberMedia->disk);
        abort_unless($disk->exists($path), 404);

        return self::streamFromDisk($chamberMedia->disk, $path, $mimeType, $filename, $wantDownload);
    }

    /**
     * @return array<string, mixed>
     */
    public static function serialize(ChamberMedia $item): array
    {
        $streamUrl = route('settings.chamber-media.stream', ['chamberMedia' => $item->getKey()], false);
        $previewUrl = $item->media_kind === ChamberMedia::KIND_PDF
            ? $streamUrl
            : ($item->hasPdfPreview() ? $streamUrl.'?variant=preview' : null);

        return [
            'id' => $item->getKey(),
            'title' => $item->title,
            'description' => $item->description,
            'media_kind' => $item->media_kind,
            'original_filename' => $item->original_filename,
            'mime_type' => $item->mime_type,
            'file_size' => $item->file_size,
            'duration_seconds' => $item->duration_seconds,
            'preview_status' => $item->preview_status,
            'can_project' => $item->canProjectOnHall(),
            'auto_attach_category' => $item->auto_attach_category,
            'default_position' => $item->default_position,
            'uploaded_by_name' => $item->relationLoaded('uploader') ? $item->uploader?->display_name : null,
            'stream_url' => $streamUrl,
            'preview_url' => $previewUrl,
            'download_url' => $streamUrl.'?download=1',
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }

    public static function streamFromDisk(
        string $diskName,
        string $path,
        string $mimeType,
        string $filename,
        bool $download = false,
    ): HttpResponse {
        $disk = Storage::disk($diskName);
        $disposition = $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE;

        if (config("filesystems.disks.{$diskName}.driver") === 'local') {
            $fullPath = $disk->path($path);
            abort_unless(is_file($fullPath), 404);

            $response = new BinaryFileResponse($fullPath);
            $response->headers->set('Content-Type', $mimeType);
            $response->headers->set('Cache-Control', 'private, max-age=3600');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->setContentDisposition($disposition, $filename, preg_replace('/[^\x20-\x7E]/', '_', $filename) ?: 'file');

            return $response;
        }

        if ($download) {
            return $disk->download($path, $filename, [
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $disk->response($path, $filename, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeManage(User $user): void
    {
        abort_unless(
            $user->can('settings.viewAny')
            || $user->can('settings.chamber')
            || $user->can('create', AgendaItem::class),
            403,
        );
    }

    private function sofficeAvailable(): bool
    {
        $bin = (string) config('sentria.media.soffice_bin', '/usr/bin/soffice');

        return $bin !== '' && is_executable($bin);
    }
}
