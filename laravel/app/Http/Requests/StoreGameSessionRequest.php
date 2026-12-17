<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class StoreGameSessionRequest extends FormRequest
{
    /** Longest single session the API accepts: 7 days. */
    public const MAX_DURATION_SECONDS = 604800;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'session_uuid' => ['required', 'uuid'],
            'executable' => ['required', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after_or_equal:started_at', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String()],
            'duration_seconds' => ['required', 'integer', 'min:0', 'max:'.self::MAX_DURATION_SECONDS],
        ];
    }

    public function startedAt(): Carbon
    {
        return Carbon::parse($this->input('started_at'))->utc();
    }

    public function endedAt(): Carbon
    {
        return Carbon::parse($this->input('ended_at'))->utc();
    }

    /**
     * The reported duration, never longer than the wall-clock span it claims to cover.
     */
    public function durationSeconds(): int
    {
        $span = max(0, (int) $this->startedAt()->diffInSeconds($this->endedAt(), true));

        return min((int) $this->input('duration_seconds'), $span);
    }
}
