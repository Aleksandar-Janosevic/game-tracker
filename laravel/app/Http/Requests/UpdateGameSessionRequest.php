<?php

namespace App\Http\Requests;

use App\Models\GameSession;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * New start and end for one of the user's own sessions, as wall-clock minutes in the user's time zone.
 */
class UpdateGameSessionRequest extends FormRequest
{
    /** What <input type="datetime-local"> sends. */
    public const INPUT_FORMAT = 'Y-m-d\TH:i';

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
            'started_at' => ['bail', 'required', 'date_format:'.self::INPUT_FORMAT],
            'ended_at' => [
                'bail', 'required', 'date_format:'.self::INPUT_FORMAT,
                function (string $attribute, mixed $value, Closure $fail) {
                    if ($this->validator->errors()->has('started_at') || ! $this->timesChanged()) {
                        return;
                    }

                    $seconds = $this->startedAt()->diffInSeconds($this->endedAt());

                    if ($seconds <= 0) {
                        $fail('The end must be after the start.');
                    } elseif ($this->endedAt()->isFuture()) {
                        $fail('The end can\'t be in the future.');
                    } elseif ($seconds > StoreGameSessionRequest::MAX_DURATION_SECONDS) {
                        $fail('A session can\'t be longer than 7 days.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'started_at.required' => 'Enter a start date and time.',
            'started_at.date_format' => 'Enter a start date and time.',
            'ended_at.required' => 'Enter an end date and time.',
            'ended_at.date_format' => 'Enter an end date and time.',
        ];
    }

    public function timesChanged(): bool
    {
        return ! $this->isUntouched('started_at') || ! $this->isUntouched('ended_at');
    }

    public function startedAt(): Carbon
    {
        return $this->resolve('started_at');
    }

    public function endedAt(): Carbon
    {
        return $this->resolve('ended_at');
    }

    /**
     * An untouched time comes from the recorded one, because a wall-clock time can mean two
     * moments on the day the clocks go back.
     */
    private function resolve(string $field): Carbon
    {
        return $this->isUntouched($field)
            ? $this->recorded($field)->startOfMinute()->utc()
            : Carbon::createFromFormat('!'.self::INPUT_FORMAT, $this->input($field), $this->user()->preferredTimezone())->utc();
    }

    private function isUntouched(string $field): bool
    {
        return $this->recorded($field)->format(self::INPUT_FORMAT) === $this->input($field);
    }

    /**
     * The stored time in the user's time zone.
     */
    private function recorded(string $field): Carbon
    {
        /** @var GameSession $session */
        $session = $this->route('gameSession');

        return $session->{$field}->copy()->setTimezone($this->user()->preferredTimezone());
    }
}
