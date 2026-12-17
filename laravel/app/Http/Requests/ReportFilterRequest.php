<?php

namespace App\Http\Requests;

use App\Services\StatsCompilerService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared filters for report, series and recap endpoints. All fields are optional.
 */
class ReportFilterRequest extends FormRequest
{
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
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'game_id' => ['nullable', 'integer', 'exists:games,id'],
            'range' => ['nullable', Rule::in(StatsCompilerService::RANGES)],
            'period' => ['nullable', Rule::in(StatsCompilerService::PERIODS)],
            'format' => ['nullable', Rule::in(['csv', 'json'])],
        ];
    }

    public function fromDate(): ?string
    {
        return $this->validated('from');
    }

    public function toDate(): ?string
    {
        return $this->validated('to');
    }

    public function gameId(): ?int
    {
        $id = $this->validated('game_id');

        return $id !== null ? (int) $id : null;
    }

    public function range(): string
    {
        return $this->validated('range') ?? '30d';
    }

    public function period(): string
    {
        return $this->validated('period') ?? 'year';
    }

    public function exportFormat(): string
    {
        return $this->validated('format') ?? 'csv';
    }
}
