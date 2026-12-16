<?php

use App\Enums\DocumentOrigin;
use App\Enums\DocumentType;
use App\Enums\UserRole;
use App\Jobs\Documents\ProcessDocumentVersionJob;
use App\Jobs\Legislation\CommitLegislationImportJob;
use App\Models\Document;
use App\Models\LegislationImportBatch;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\Models\User;
use App\Notifications\LegislationImportCompleted;
use App\Notifications\LegislationImportFailed;
use App\States\Document\Archive;
use Database\Seeders\PermissionMatrixSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed([
        RolePermissionSeeder::class,
        PermissionMatrixSeeder::class,
    ]);

    Storage::fake('local');
    Notification::fake();
    Queue::fake([ProcessDocumentVersionJob::class]);
});

function importActor(UserRole $role, string $suffix = 'import'): User
{
    return User::factory()->create([
        'email' => "{$role->value}-{$suffix}@sentria.test",
        'password' => Hash::make('password'),
        'is_active' => true,
    ])->assignRole($role->value);
}

function importCsv(string $name, string $contents): UploadedFile
{
    $path = sys_get_temp_dir().'/'.uniqid('legcsv', true).'.csv';
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, 'text/csv', UPLOAD_ERR_OK, true);
}

/**
 * @param  array<string, string>  $files
 */
function importZip(array $files): UploadedFile
{
    $path = sys_get_temp_dir().'/'.uniqid('legzip', true).'.zip';
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }

    $zip->close();

    return new UploadedFile($path, 'files.zip', 'application/zip', UPLOAD_ERR_OK, true);
}

function ordinanceCsv(string $number = '012', int $year = 2019, string $title = 'Scholarship Ordinance', string $status = 'enacted'): string
{
    return implode("\n", [
        'ordinance_number,series_year,title,status,purpose,enacted_on',
        "{$number},{$year},{$title},{$status},A scholarship program,{$year}-03-12",
        '',
    ]);
}

function resolutionCsv(string $number = '045', int $year = 2020, string $title = 'Commendation Resolution'): string
{
    return implode("\n", [
        'resolution_number,series_year,title,status,adopted_on',
        "{$number},{$year},{$title},adopted,{$year}-06-01",
        '',
    ]);
}

it('lets the secretariat preview and commit a matched historical ordinance', function (): void {
    $secretariat = importActor(UserRole::Secretariat);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', ordinanceCsv()),
            'zip' => importZip(['Ord. No. 12 s. 2019.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Legislation/Import')
            ->where('kind', 'ordinance')
            ->where('preview.counts.matched', 1)
            ->where('preview.counts.unmatched_rows', 0)
            ->where('preview.matched.0.number', '012')
            ->where('preview.matched.0.filename', 'Ord. No. 12 s. 2019.pdf')
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect(route('ordinances.import.show', $batch));

    $ordinance = Ordinance::query()->where('ordinance_number', '012')->firstOrFail();

    expect($ordinance->title)->toBe('Scholarship Ordinance')
        ->and($ordinance->status)->toBe('enacted')
        ->and($ordinance->imported_at)->not->toBeNull()
        ->and($ordinance->signedCopyIsAttached())->toBeTrue();

    $document = $ordinance->document()->firstOrFail();

    expect($document->document_type)->toBe(DocumentType::Ordinance)
        ->and($document->origin)->toBe(DocumentOrigin::Archive->value)
        ->and($document->status)->toBeInstanceOf(Archive::class)
        ->and($document->is_public)->toBeFalse()
        ->and($document->versions()->count())->toBe(1);

    Queue::assertPushed(ProcessDocumentVersionJob::class);
});

it('commits matched pairs and reports unmatched rows and files', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'partial');
    $csv = implode("\n", [
        'ordinance_number,series_year,title,status',
        '012,2019,Scholarship Ordinance,enacted',
        '013,2019,Missing File Ordinance,enacted',
        '',
    ]);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', $csv),
            'zip' => importZip([
                'Ord. No. 12 s. 2019.pdf' => "%PDF-1.4\n%%EOF",
                'IMG_0042.pdf' => "%PDF-1.4\n%%EOF",
            ]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.matched', 1)
            ->where('preview.counts.unmatched_rows', 1)
            ->where('preview.counts.unmatched_files', 1)
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect();

    expect(Ordinance::query()->count())->toBe(1)
        ->and(Ordinance::query()->where('ordinance_number', '012')->exists())->toBeTrue()
        ->and(Ordinance::query()->where('ordinance_number', '013')->exists())->toBeFalse();
});

it('skips numbers already on the register', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'dup');
    $document = Document::factory()->ofType(DocumentType::Ordinance)->create();
    Ordinance::factory()->create([
        'document_id' => $document->getKey(),
        'ordinance_number' => 'ORD-2019-012',
        'series_year' => 2019,
        'title' => 'Existing',
        'status' => 'enacted',
    ]);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', ordinanceCsv()),
            'zip' => importZip(['ORD-2019-012.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.matched', 0)
            ->where('preview.counts.duplicates', 1)
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect();

    expect(Ordinance::query()->count())->toBe(1)
        ->and(Ordinance::query()->where('title', 'Scholarship Ordinance')->exists())->toBeFalse();
});

it('imports historical resolutions the same way', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'res');

    $this->actingAs($secretariat)
        ->post(route('resolutions.import.store'), [
            'csv' => importCsv('resolutions.csv', resolutionCsv()),
            'zip' => importZip(['Resolution No. 45 s. 2020.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->post(route('resolutions.import.commit', $batch))
        ->assertRedirect();

    $resolution = Resolution::query()->where('resolution_number', '045')->firstOrFail();

    expect($resolution->status)->toBe('adopted')
        ->and($resolution->imported_at)->not->toBeNull()
        ->and($resolution->document?->document_type)->toBe(DocumentType::Resolution)
        ->and($resolution->document?->origin)->toBe(DocumentOrigin::Archive->value);
});

it('denies a board member from importing legislation', function (): void {
    $member = importActor(UserRole::BoardMember);

    $this->actingAs($member)
        ->get(route('ordinances.import.create'))
        ->assertForbidden();

    $this->actingAs($member)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', ordinanceCsv()),
            'zip' => importZip(['Ord. No. 12 s. 2019.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertForbidden();
});

it('downloads a csv template', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'template');

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.template'))
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->assertSee('ordinance_number', false);
});

it('shares import size limits with the form', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'limits');

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Legislation/Import')
            ->where('maxCsvKb', 2048)
            ->where('maxZipKb', 204800)
        );
});

it('returns to the import form when the post is larger than php allows', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'toolarge');

    $this->actingAs($secretariat)
        ->from(route('ordinances.import.create'))
        ->withServerVariables(['CONTENT_LENGTH' => 512 * 1024 * 1024])
        ->post(route('ordinances.import.store'))
        ->assertRedirect(route('ordinances.import.create'))
        ->assertSessionHas('error', 'legislation.import_too_large');
});

it('imports principal author and semicolon-separated co-authors from csv and exposes them on show', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'authors');
    $csv = implode("\n", [
        'ordinance_number,series_year,title,status,author,co_authors,enacted_on',
        '015,2018,Clean Air Ordinance,enacted,Hon. Maria Santos,"Hon. Pedro Reyes; Hon. Elena Cruz; Hon. Pedro Reyes",2018-05-10',
        '',
    ]);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', $csv),
            'zip' => importZip(['Ord. No. 15 s. 2018.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.matched.0.author', 'Hon. Maria Santos')
            ->where('preview.matched.0.co_authors', ['Hon. Pedro Reyes', 'Hon. Elena Cruz'])
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect();

    $ordinance = Ordinance::query()->where('ordinance_number', '015')->firstOrFail();
    $document = $ordinance->document()->firstOrFail();

    expect($document->external_author)->toBe('Hon. Maria Santos')
        ->and($document->co_authors)->toBe(['Hon. Pedro Reyes', 'Hon. Elena Cruz']);

    $this->actingAs($secretariat)
        ->get(route('ordinances.show', $ordinance))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('ordinance.document.author', 'Hon. Maria Santos')
            ->where('ordinance.document.co_authors', ['Hon. Pedro Reyes', 'Hon. Elena Cruz'])
        );
});

it('surfaces non-blocking year_mismatch and effectivity_before_enactment warnings in preview', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'warnings');
    $csv = implode("\n", [
        'ordinance_number,series_year,title,status,enacted_on,effectivity_date',
        '022,2017,Waterworks Ordinance,enacted,2018-01-10,2017-12-01',
        '',
    ]);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', $csv),
            'zip' => importZip(['Ord. No. 22 s. 2017.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.matched', 1)
            ->where('preview.counts.warnings', 1)
            ->where('preview.matched.0.warnings', ['year_mismatch', 'effectivity_before_enactment'])
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect();

    expect(Ordinance::query()->where('ordinance_number', '022')->exists())->toBeTrue();
});

it('allows editing rows and manually pairing unmatched pdfs before commit, and blocks updates after commit', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'editpair');
    $csv = implode("\n", [
        'ordinance_number,series_year,title,status,enacted_on',
        '031,2016,Market Code Ordinance,badstatus,2016-04-01',
        '',
    ]);

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', $csv),
            'zip' => importZip(['SCAN_9901.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.invalid', 1)
            ->where('preview.counts.unmatched_files', 1)
        );

    // Fix invalid row status & add author/co-authors inline.
    $this->actingAs($secretariat)
        ->patch(route('ordinances.import.update', $batch), [
            'line' => 2,
            'fields' => [
                'number' => '031',
                'series_year' => 2016,
                'title' => 'Revised Market Code Ordinance',
                'status' => 'enacted',
                'author' => 'Hon. Elena Cruz',
                'co_authors' => ['Hon. Luis Torres'],
            ],
        ])
        ->assertRedirect(route('ordinances.import.show', $batch));

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.invalid', 0)
            ->where('preview.counts.unmatched_rows', 1)
        );

    // Manually pair the unmatched SCAN_9901.pdf file to line 2.
    $this->actingAs($secretariat)
        ->patch(route('ordinances.import.update', $batch), [
            'line' => 2,
            'paired_entry' => 'SCAN_9901.pdf',
            'update_pairing' => true,
        ])
        ->assertRedirect(route('ordinances.import.show', $batch));

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.show', $batch))
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('preview.counts.matched', 1)
            ->where('preview.counts.unmatched_rows', 0)
            ->where('preview.counts.unmatched_files', 0)
            ->where('preview.matched.0.manually_paired', true)
            ->where('preview.matched.0.filename', 'SCAN_9901.pdf')
        );

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect();

    $ordinance = Ordinance::query()->where('ordinance_number', '031')->firstOrFail();

    expect($ordinance->title)->toBe('Revised Market Code Ordinance')
        ->and($ordinance->document?->external_author)->toBe('Hon. Elena Cruz')
        ->and($ordinance->document?->co_authors)->toBe(['Hon. Luis Torres'])
        ->and($ordinance->signedCopyIsAttached())->toBeTrue();

    // Updates after commit are rejected.
    $this->actingAs($secretariat)
        ->from(route('ordinances.import.show', $batch))
        ->patch(route('ordinances.import.update', $batch), [
            'line' => 2,
            'fields' => ['title' => 'Should Not Save'],
        ])
        ->assertRedirect(route('ordinances.import.show', $batch))
        ->assertSessionHas('error');
});

it('uploads a single historical ordinance or resolution with authors and signed pdf', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'single');

    $ordPdf = UploadedFile::fake()->createWithContent('Ord. No. 77 s. 2014.pdf', "%PDF-1.4\n%%EOF");

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.single'), [
            'file' => $ordPdf,
            'ordinance_number' => '077',
            'series_year' => 2014,
            'title' => 'Provincial Heritage Code',
            'status' => 'enacted',
            'author' => 'Hon. Maria Santos',
            'co_authors' => ['Hon. Pedro Reyes', 'Hon. Ana Gomez'],
            'enacted_on' => '2014-08-19',
            'effectivity_date' => '2014-09-05',
            'approving_authority' => 'Gov. Roberto Tan',
            'purpose' => 'Preserves provincial landmarks.',
        ])
        ->assertRedirect();

    $ordinance = Ordinance::query()->where('ordinance_number', '077')->firstOrFail();

    expect($ordinance->series_year)->toBe(2014)
        ->and($ordinance->approving_authority)->toBe('Gov. Roberto Tan')
        ->and($ordinance->imported_at)->not->toBeNull()
        ->and($ordinance->signedCopyIsAttached())->toBeTrue()
        ->and($ordinance->document?->origin)->toBe(DocumentOrigin::Archive->value)
        ->and($ordinance->document?->status)->toBeInstanceOf(Archive::class)
        ->and($ordinance->document?->external_author)->toBe('Hon. Maria Santos')
        ->and($ordinance->document?->co_authors)->toBe(['Hon. Pedro Reyes', 'Hon. Ana Gomez']);

    $resPdf = UploadedFile::fake()->createWithContent('RES-2015-019.pdf', "%PDF-1.4\n%%EOF");

    $this->actingAs($secretariat)
        ->post(route('resolutions.import.single'), [
            'file' => $resPdf,
            'resolution_number' => 'RES-2015-019',
            'series_year' => 2015,
            'title' => 'Disaster Preparedness Grant Support',
            'status' => 'adopted',
            'author' => 'Hon. Pedro Reyes',
            'co_authors' => ['Hon. Maria Santos'],
            'category' => 'authorization',
            'adopted_on' => '2015-11-02',
            'transmitted_on' => '2015-11-05',
            'transmitted_to' => 'Office of the Governor',
        ])
        ->assertRedirect();

    $resolution = Resolution::query()->where('resolution_number', 'RES-2015-019')->firstOrFail();

    expect($resolution->series_year)->toBe(2015)
        ->and($resolution->category)->toBe('authorization')
        ->and($resolution->transmitted_to)->toBe('Office of the Governor')
        ->and($resolution->imported_at)->not->toBeNull()
        ->and($resolution->signedCopyIsAttached())->toBeTrue()
        ->and($resolution->document?->external_author)->toBe('Hon. Pedro Reyes')
        ->and($resolution->document?->co_authors)->toBe(['Hon. Maria Santos']);

    // Author suggestions returned on the import page include newly archived authors.
    $this->actingAs($secretariat)
        ->get(route('ordinances.import.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('authorSuggestions', function ($suggestions): bool {
                $list = collect($suggestions)->all();

                return in_array('Hon. Maria Santos', $list, true)
                    && in_array('Hon. Pedro Reyes', $list, true)
                    && in_array('Hon. Ana Gomez', $list, true);
            })
        );
});

it('queues bulk commit, exposes live status json, notifies user on completion, and lists recent batches', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'queued');
    $member = importActor(UserRole::BoardMember, 'queued-denied');

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', ordinanceCsv()),
            'zip' => importZip(['Ord. No. 12 s. 2019.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    Queue::fake();

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect(route('ordinances.import.show', $batch))
        ->assertSessionHas('success', 'legislation.import_queued');

    Queue::assertPushed(CommitLegislationImportJob::class, fn (CommitLegislationImportJob $job): bool => $job->batchId === $batch->getKey()
        && $job->actorId === $secretariat->getKey());

    $batch->refresh();
    expect($batch->status)->toBe('queued')
        ->and($batch->total_count)->toBe(1)
        ->and($batch->processed_count)->toBe(0);

    // Editing or re-committing while queued is blocked.
    $this->actingAs($secretariat)
        ->from(route('ordinances.import.show', $batch))
        ->patch(route('ordinances.import.update', $batch), [
            'line' => 2,
            'fields' => ['title' => 'Cannot Edit While Queued'],
        ])
        ->assertRedirect(route('ordinances.import.show', $batch))
        ->assertSessionHas('error');

    $this->actingAs($secretariat)
        ->from(route('ordinances.import.show', $batch))
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect(route('ordinances.import.show', $batch))
        ->assertSessionHas('error');

    // Status JSON endpoint returns live progress and denies unauthorized users.
    $this->actingAs($member)
        ->getJson(route('ordinances.import.status', $batch))
        ->assertForbidden();

    $this->actingAs($secretariat)
        ->getJson(route('ordinances.import.status', $batch))
        ->assertOk()
        ->assertJson([
            'id' => $batch->getKey(),
            'status' => 'queued',
            'total_count' => 1,
            'processed_count' => 0,
            'progress_percent' => 0,
        ]);

    // Execute the queued job directly.
    Queue::fake([ProcessDocumentVersionJob::class]);
    app()->call([new CommitLegislationImportJob($batch->getKey(), $secretariat->getKey()), 'handle']);

    $batch->refresh();
    expect($batch->status)->toBe('committed')
        ->and($batch->processed_count)->toBe(1)
        ->and($batch->created_count)->toBe(1)
        ->and($batch->failed_count)->toBe(0)
        ->and($batch->progressPercent())->toBe(100);

    $this->actingAs($secretariat)
        ->getJson(route('ordinances.import.status', $batch))
        ->assertOk()
        ->assertJson([
            'status' => 'committed',
            'processed_count' => 1,
            'created_count' => 1,
            'progress_percent' => 100,
        ]);

    Notification::assertSentTo(
        $secretariat,
        LegislationImportCompleted::class,
        fn (LegislationImportCompleted $notification): bool => $notification->createdCount === 1
            && $notification->failedCount === 0
            && $notification->actionUrl() === route('ordinances.import.show', $batch, false),
    );

    $this->actingAs($secretariat)
        ->get(route('ordinances.import.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('recentBatches', 1)
            ->where('recentBatches.0.id', $batch->getKey())
            ->where('recentBatches.0.status', 'committed')
            ->where('recentBatches.0.progress_percent', 100)
        );
});

it('marks batch failed, notifies user, and allows retry when commit fails fatally', function (): void {
    $secretariat = importActor(UserRole::Secretariat, 'failed');

    $this->actingAs($secretariat)
        ->post(route('ordinances.import.store'), [
            'csv' => importCsv('ordinances.csv', ordinanceCsv()),
            'zip' => importZip(['Ord. No. 12 s. 2019.pdf' => "%PDF-1.4\n%%EOF"]),
        ])
        ->assertRedirect();

    $batch = LegislationImportBatch::query()->firstOrFail();

    $job = new CommitLegislationImportJob($batch->getKey(), $secretariat->getKey());
    $job->failed(new RuntimeException('Disk read timed out'));

    $batch->refresh();
    expect($batch->status)->toBe('failed')
        ->and($batch->error_message)->toBe('Disk read timed out')
        ->and($batch->finished_at)->not->toBeNull();

    Notification::assertSentTo(
        $secretariat,
        LegislationImportFailed::class,
        fn (LegislationImportFailed $notification): bool => $notification->error === 'Disk read timed out'
            && $notification->actionUrl() === route('ordinances.import.show', $batch, false),
    );

    // Retrying a failed batch succeeds and commits the record.
    $this->actingAs($secretariat)
        ->post(route('ordinances.import.commit', $batch))
        ->assertRedirect(route('ordinances.import.show', $batch));

    expect($batch->refresh()->status)->toBe('committed')
        ->and(Ordinance::query()->where('ordinance_number', '012')->exists())->toBeTrue();
});
