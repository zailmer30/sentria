<?php

namespace App\Events;

use App\Models\LegislativeSession;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class HallDisplayChanged implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @param  array{zoom: float, page: int, relative_x: float, relative_y: float}|null  $view
     * @param  array{playing: bool, position_seconds: float, updated_at: string, muted: bool}|null  $media
     */
    public function __construct(
        public LegislativeSession $session,
        public string $stage,
        public ?string $agendaItemId = null,
        public ?array $view = null,
        public ?string $attachmentId = null,
        public ?array $media = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('session.'.$this->session->getKey()),
        ];
    }

    public function broadcastAs(): string
    {
        return 'HallDisplayChanged';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'session_id' => $this->session->getKey(),
            'stage' => $this->stage,
            'agenda_item_id' => $this->agendaItemId,
            'attachment_id' => $this->attachmentId,
            'view' => $this->view,
            'media' => $this->media,
        ];
    }
}
