<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\GameSession;
use App\Services\StatsCompilerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function __construct(private readonly StatsCompilerService $stats) {}

    /**
     * GET / : KPIs, charts, top games, hourly distribution and the cover library.
     *
     * View data: kpis, series, top_games, hourly, library, range, periods, ranges, timezone.
     */
    public function index(ReportFilterRequest $request): View
    {
        $user = $request->user();

        return view('dashboard', [
            ...$this->stats->dashboard($user, $request->range()),
            'range' => $request->range(),
            'ranges' => StatsCompilerService::RANGES,
            'periods' => StatsCompilerService::PERIODS,
            'timezone' => $user->preferredTimezone(),
        ]);
    }

    /**
     * GET /stats/series?range=7d|30d|90d|1y&game_id= : chart data for range switching.
     */
    public function series(ReportFilterRequest $request): JsonResponse
    {
        return response()->json(
            $this->stats->playtimeSeries($request->user(), $request->range(), $request->gameId())
        );
    }

    /**
     * GET /recap?period=week|month|year|all : all-games recap card data.
     */
    public function recap(ReportFilterRequest $request): JsonResponse
    {
        return response()->json(
            $this->stats->compileRecap($request->user(), $request->period(), $request->gameId())
        );
    }

    /**
     * GET /reports?from=Y-m-d&to=Y-m-d&game_id= : compiled summary for the on-demand panel
     * (no per-session rows; use export for those).
     */
    public function report(ReportFilterRequest $request): JsonResponse
    {
        return response()->json(
            $this->stats->compileReport($request->user(), $request->fromDate(), $request->toDate(), $request->gameId(), withSessions: false)
        );
    }

    /**
     * GET /reports/export?format=csv|json&from=&to=&game_id= : file download.
     * CSV streams one row per session; JSON contains the full compiled report.
     */
    public function export(ReportFilterRequest $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        $name = 'playtime-'.collect([$request->fromDate() ?? 'all', $request->toDate()])->filter()->implode('_to_')
            .'-'.now($user->preferredTimezone())->format('Ymd-His');

        if ($request->exportFormat() === 'json') {
            $report = $this->stats->compileReport($user, $request->fromDate(), $request->toDate(), $request->gameId());

            return response()->json($report, 200, [
                'Content-Disposition' => 'attachment; filename="'.$name.'.json"',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        $query = $this->stats->reportSessionsQuery($user, $request->fromDate(), $request->toDate(), $request->gameId());
        $tz = $user->preferredTimezone();

        return response()->streamDownload(function () use ($query, $tz) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['session_uuid', 'game', 'game_slug', 'executable', 'date', 'started_at', 'ended_at', 'duration_seconds', 'duration'], escape: '');

            $query->lazy(500)->each(function (GameSession $session) use ($out, $tz) {
                fputcsv($out, array_map(
                    fn ($v) => is_string($v) ? self::csvSafe($v) : $v,
                    array_values($this->stats->sessionRow($session, $tz))
                ), escape: '');
            });

            fclose($out);
        }, Str::slug($name).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Neutralise spreadsheet formula injection from user-supplied game titles.
     */
    private static function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
