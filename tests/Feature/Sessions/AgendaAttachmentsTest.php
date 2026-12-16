<?php

use App\Enums\UserRole;
use App\Events\HallDisplayChanged;
use App\Events\HallDisplayMediaControlChanged;
use App\Models\AgendaItemAttachment;
use App\Models\ChamberMedia;
use App\Models\LegislativeSession;
use App\Models\User;
use App\Services\Sessions\AgendaService;
use Database\Seeders\PermissionMatrixSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->seed([
        RolePermissionSeeder::class,
        PermissionMatrixSeeder::class,
    ]);
    Storage::fake('local');
    config()->set('sentria.media.disk', 'local');
});

function attachmentActor(UserRole $role, string $suffix): User
{
    return User::factory()->create([
        'email' => "attachments-{$suffix}@sentria.test",
        'password' => Hash::make('password'),
        'is_active' => true,
    ])->assignRole($role->value);
}

it('stores reusable chamber media and auto-attaches invocation defaults to new sessions', function (): void {
    $secretariat = attachmentActor(UserRole::Secretariat, 'library');

    $video = UploadedFile::fake()->create('national-anthem.mp4', 512, 'video/mp4');
    $creed = UploadedFile::fake()->image('councilors-creed.png', 800, 600);

    $this->actingAs($secretariat)
        ->post(route('settings.chamber-media.store'), [
            'file' => $video,
            'title' => 'National Anthem',
            'auto_attach_category' => 'convocation',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'settings.chamber_media.created');

    $this->actingAs($secretariat)
        ->post(route('settings.chamber-media.store'), [
            'file' => $creed,
            'title' => "Councilors' Creed",
            'auto_attach_category' => 'convocation',
        ])
        ->assertRedirect();

    expect(ChamberMedia::query()->count())->toBe(2);

    $session = LegislativeSession::factory()->create([
        'type' => 'regular',
        'scheduled_start_at' => '2026-10-01 09:00:00',
    ]);
    app(AgendaService::class)->prepareStandardTemplate($session);

    $invocation = $session->agendaItems()->where('category', 'convocation')->firstOrFail();
    $attached = $invocation->attachments()->orderBy('position')->get();

    expect($attached)->toHaveCount(2)
        ->and($attached[0]->title)->toBe('National Anthem')
        ->and($attached[0]->media_kind)->toBe(ChamberMedia::KIND_VIDEO)
        ->and($attached[1]->title)->toBe("Councilors' Creed")
        ->and($attached[1]->media_kind)->toBe(ChamberMedia::KIND_IMAGE);
});

it('attaches, renames, reorders, streams, and deletes attachments on any agenda item', function (): void {
    $secretariat = attachmentActor(UserRole::Secretariat, 'crud');
    $member = attachmentActor(UserRole::BoardMember, 'viewer');

    $session = LegislativeSession::factory()->create([
        'type' => 'regular',
        'scheduled_start_at' => '2026-10-08 09:00:00',
    ]);
    app(AgendaService::class)->prepareStandardTemplate($session);

    $infoItem = $session->agendaItems()->where('category', 'committee-information')->firstOrFail();

    $photo = UploadedFile::fake()->image('site-photo.png', 400, 300);
    $pdf = UploadedFile::fake()->create('trial-balance.pdf', 120, 'application/pdf');

    // Upload with save_to_library enabled
    $this->actingAs($secretariat)
        ->post(route('sessions.agenda.attachments.store', [$session, $infoItem]), [
            'file' => $photo,
            'title' => 'Project Site Photo',
            'save_to_library' => true,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'sessions.attachments.added');

    // Direct upload without saving to library
    $this->actingAs($secretariat)
        ->post(route('sessions.agenda.attachments.store', [$session, $infoItem]), [
            'file' => $pdf,
            'title' => 'Monthly Trial Balance',
        ])
        ->assertRedirect();

    $attachments = $infoItem->attachments()->orderBy('position')->get();
    expect($attachments)->toHaveCount(2)
        ->and($attachments[0]->chamber_media_id)->not->toBeNull()
        ->and($attachments[1]->chamber_media_id)->toBeNull();

    // Rename
    $this->actingAs($secretariat)
        ->put(route('sessions.agenda.attachments.update', [$session, $infoItem, $attachments[0]]), [
            'title' => 'Updated Site Photo',
        ])
        ->assertRedirect();

    expect($attachments[0]->fresh()->title)->toBe('Updated Site Photo');

    // Reorder
    $this->actingAs($secretariat)
        ->post(route('sessions.agenda.attachments.reorder', [$session, $infoItem]), [
            'ordered_ids' => [$attachments[1]->getKey(), $attachments[0]->getKey()],
        ])
        ->assertRedirect();

    expect($infoItem->attachments()->orderBy('position')->pluck('id')->all())
        ->toBe([$attachments[1]->getKey(), $attachments[0]->getKey()]);

    // Stream authorized for board member
    $this->actingAs($member)
        ->get(route('sessions.agenda.attachments.stream', [$session, $infoItem, $attachments[0]]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    // Delete linked attachment preserves library item
    $libraryId = $attachments[0]->chamber_media_id;
    $this->actingAs($secretariat)
        ->delete(route('sessions.agenda.attachments.destroy', [$session, $infoItem, $attachments[0]]))
        ->assertRedirect();

    expect(AgendaItemAttachment::query()->find($attachments[0]->getKey()))->toBeNull()
        ->and(ChamberMedia::query()->find($libraryId))->not->toBeNull();
});

it('projects attachments to the hall display and broadcasts synced media controls', function (): void {
    Event::fake([HallDisplayChanged::class, HallDisplayMediaControlChanged::class]);

    $secretariat = attachmentActor(UserRole::Secretariat, 'hall');
    $session = LegislativeSession::factory()->create([
        'type' => 'regular',
        'scheduled_start_at' => '2026-10-15 09:00:00',
    ]);
    app(AgendaService::class)->prepareStandardTemplate($session);

    $invocation = $session->agendaItems()->where('category', 'convocation')->firstOrFail();

    $video = UploadedFile::fake()->create('opening-prayer.mp4', 256, 'video/mp4');
    $this->actingAs($secretariat)
        ->post(route('sessions.agenda.attachments.store', [$session, $invocation]), [
            'file' => $video,
            'title' => 'Opening Prayer',
        ])
        ->assertRedirect();

    $attachment = $invocation->attachments()->firstOrFail();

    $this->actingAs($secretariat)
        ->post(route('sessions.hall.attachment', $session), [
            'agenda_item_id' => $invocation->getKey(),
            'attachment_id' => $attachment->getKey(),
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'sessions.hall.attachment_projected');

    $session->refresh();
    $state = $session->hallDisplayState();

    expect($state['stage'])->toBe('attachment')
        ->and($state['agenda_item_id'])->toBe($invocation->getKey())
        ->and($state['attachment_id'])->toBe($attachment->getKey())
        ->and($state['media']['playing'])->toBeFalse();

    Event::assertDispatched(HallDisplayChanged::class);

    $this->actingAs($secretariat)
        ->postJson(route('sessions.hall.media', $session), [
            'playing' => true,
            'position_seconds' => 12.5,
            'muted' => false,
        ])
        ->assertOk()
        ->assertJsonPath('media.playing', true)
        ->assertJsonPath('media.position_seconds', 12.5);

    Event::assertDispatched(HallDisplayMediaControlChanged::class);
});
