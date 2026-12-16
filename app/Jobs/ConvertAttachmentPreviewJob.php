<?php

namespace App\Jobs;

use App\Models\AgendaItemAttachment;
use App\Models\ChamberMedia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class ConvertAttachmentPreviewJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public readonly string $targetType,
        public readonly string $targetId,
    ) {}

    public function handle(): void
    {
        $model = match ($this->targetType) {
            'chamber_media' => ChamberMedia::query()->find($this->targetId),
            'agenda_attachment' => AgendaItemAttachment::query()->find($this->targetId),
            default => null,
        };

        if (! $model instanceof ChamberMedia && ! $model instanceof AgendaItemAttachment) {
            return;
        }

        $diskName = $model instanceof ChamberMedia
            ? $model->disk
            : ($model->disk ?? (string) config('sentria.media.disk', config('filesystems.default', 'local')));
        $storagePath = $model->storage_path;

        if (! is_string($storagePath) || $storagePath === '') {
            $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_UNAVAILABLE])->save();

            return;
        }

        $soffice = (string) config('sentria.media.soffice_bin', '/usr/bin/soffice');

        if ($soffice === '' || ! is_executable($soffice)) {
            $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_UNAVAILABLE])->save();

            return;
        }

        $disk = Storage::disk($diskName);

        if (! $disk->exists($storagePath)) {
            $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();

            return;
        }

        $tempDir = sys_get_temp_dir().'/sentria-preview-'.Str::ulid();
        @mkdir($tempDir, 0755, true);

        $extension = pathinfo($model->original_filename, PATHINFO_EXTENSION) ?: 'bin';
        $inputFile = $tempDir.'/source.'.$extension;

        try {
            $stream = $disk->readStream($storagePath);

            if ($stream === null) {
                $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();

                return;
            }

            $out = fopen($inputFile, 'wb');

            if ($out === false) {
                fclose($stream);
                $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();

                return;
            }

            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);

            $process = new Process([
                $soffice,
                '--headless',
                '--nologo',
                '--nofirststartwizard',
                '--convert-to',
                'pdf',
                '--outdir',
                $tempDir,
                $inputFile,
            ]);
            $process->setTimeout(120);
            $process->run();

            $generatedPdf = $tempDir.'/source.pdf';

            if (! $process->isSuccessful() || ! is_file($generatedPdf)) {
                Log::warning('ConvertAttachmentPreviewJob failed', [
                    'target_type' => $this->targetType,
                    'target_id' => $this->targetId,
                    'exit_code' => $process->getExitCode(),
                    'error' => $process->getErrorOutput(),
                ]);
                $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();

                return;
            }

            $previewPath = dirname($storagePath).'/preview.pdf';
            $pdfStream = fopen($generatedPdf, 'rb');

            if ($pdfStream === false) {
                $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();

                return;
            }

            $disk->writeStream($previewPath, $pdfStream);
            fclose($pdfStream);

            $model->forceFill([
                'preview_pdf_path' => $previewPath,
                'preview_status' => ChamberMedia::PREVIEW_READY,
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('ConvertAttachmentPreviewJob exception', [
                'target_type' => $this->targetType,
                'target_id' => $this->targetId,
                'message' => $exception->getMessage(),
            ]);
            $model->forceFill(['preview_status' => ChamberMedia::PREVIEW_FAILED])->save();
        } finally {
            foreach (glob($tempDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tempDir);
        }
    }
}
