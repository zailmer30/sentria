<?php

namespace App\Http\Requests\Transcripts;

use App\Models\AgendaItem;
use App\Models\LegislativeSession;
use App\Models\SessionGuest;
use App\Models\Transcript;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CorrectTranscriptSegmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $transcript = $this->route('transcript');

        return $transcript instanceof Transcript
            && ($this->user()?->can('correct', $transcript) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:10000'],
            'speaker_id' => ['nullable', 'ulid', 'exists:users,id'],
            'speaker_guest_id' => ['nullable', 'ulid'],
            'speaker_name' => ['nullable', 'string', 'max:160'],
            'gallery' => ['sometimes', 'boolean'],
            'unassign_speaker' => ['sometimes', 'boolean'],
            'agenda_item_id' => ['sometimes', 'nullable', 'ulid'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $speakerModes = array_filter([
                $this->boolean('gallery'),
                $this->boolean('unassign_speaker'),
                $this->filled('speaker_id'),
                $this->filled('speaker_guest_id'),
                trim((string) $this->input('speaker_name', '')) !== '',
            ]);

            if (count($speakerModes) > 1) {
                $validator->errors()->add('speaker_id', __('transcripts.speaker_gallery_conflict'));

                return;
            }

            $transcript = $this->route('transcript');

            if (! $transcript instanceof Transcript) {
                return;
            }

            $session = $transcript->session ?? LegislativeSession::query()->find($transcript->session_id);

            if ($session === null) {
                return;
            }

            if ($this->filled('speaker_id')) {
                $speakerId = $this->string('speaker_id')->toString();
                $isOfficer = $speakerId === $session->presiding_officer_id || $speakerId === $session->secretary_id;

                if (! $isOfficer) {
                    $roster = $session->attendance()->pluck('user_id')->filter()->all();

                    if ($roster !== []) {
                        if (! in_array($speakerId, $roster, true)) {
                            $validator->errors()->add('speaker_id', __('transcripts.speaker_not_on_roster'));
                        }
                    } else {
                        $isSeated = User::query()
                            ->whereKey($speakerId)
                            ->where('is_seated_member', true)
                            ->exists();

                        if (! $isSeated) {
                            $validator->errors()->add('speaker_id', __('transcripts.speaker_not_on_roster'));
                        }
                    }
                }
            }

            if ($this->filled('speaker_guest_id')) {
                $guestId = $this->string('speaker_guest_id')->toString();
                $guestExists = SessionGuest::query()
                    ->where('session_id', $session->getKey())
                    ->whereKey($guestId)
                    ->exists();

                if (! $guestExists) {
                    $validator->errors()->add('speaker_guest_id', __('transcripts.guest_not_in_session'));
                }
            }

            if ($this->filled('agenda_item_id')) {
                $agendaId = $this->string('agenda_item_id')->toString();
                $itemExists = AgendaItem::query()
                    ->where('session_id', $session->getKey())
                    ->whereKey($agendaId)
                    ->exists();

                if (! $itemExists) {
                    $validator->errors()->add('agenda_item_id', __('transcripts.agenda_item_not_in_session'));
                }
            }
        });
    }
}
