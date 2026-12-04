<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DailyActivation;
use App\Models\DailyCctvSetup;
use App\Models\DailyComplaint;
use App\Models\DailyGamas;
use App\Models\DailyNocUpdate;
use App\Models\Dismantle;
use App\Models\Location;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\Olt;
use App\Models\ReportTicket;
use App\Models\User;
use App\Services\Gamas\GamasStatsService;
use App\Support\ComplaintSla;
use App\Support\ReportStatus;
use App\Support\TicketStatus;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function navBadges(): JsonResponse
    {
        $today = today();

        return response()->json([
            'nav_badges' => [
                'monitoring' => 0,
                'input_harian' => DailyComplaint::whereDate('report_date', $today)
                    ->whereIn('status', [ReportStatus::ON_PROGRESS, ReportStatus::WAITING_CONFIRMATION])
                    ->count(),
                'gamas' => DailyGamas::whereDate('report_date', $today)
                    ->where('status', ReportStatus::ON_PROGRESS)
                    ->count(),
                'activations' => DailyActivation::whereDate('report_date', $today)
                    ->where('status', ReportStatus::ON_PROGRESS)
                    ->count()
                    + DailyCctvSetup::whereDate('report_date', $today)
                        ->where('status', ReportStatus::ON_PROGRESS)
                        ->count(),
                'dismantles' => Dismantle::whereIn('status', ['Pending', 'On-Progress'])->count(),
            ],
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $period = $request->string('period', 'day')->toString();
        if (! in_array($period, ['day', 'week', 'month', 'year', 'custom'], true)) {
            $period = 'day';
        }

        $anchor = Carbon::parse($request->string('date', now()->toDateString())->toString())
            ->timezone(config('app.timezone'));

        if ($period === 'custom') {
            $from = Carbon::parse($request->string('from', $anchor->toDateString())->toString())
                ->timezone(config('app.timezone'))
                ->startOfDay();
            $to = Carbon::parse($request->string('to', $from->toDateString())->toString())
                ->timezone(config('app.timezone'))
                ->endOfDay();
            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }
        } else {
            [$from, $to] = $this->periodRange($period, $anchor);
        }

        $userId = $request->integer('user_id', 0) ?: null;
        $shift = $request->integer('shift', 0) ?: null;
        if ($shift !== null && ! in_array($shift, [1, 2, 3], true)) {
            $shift = null;
        }
        $odcName = trim($request->string('odc_name')->toString()) ?: null;
        $complaintOdcName = trim($request->string('complaint_odc_name')->toString()) ?: null;
        $clientShareSource = strtolower(trim($request->string('client_share_source')->toString()));
        if (! in_array($clientShareSource, ['all', 'complaint', 'ticket'], true)) {
            $clientShareSource = 'all';
        }
        $periodDays = max(1, $from->diffInDays($to) + 1);

        $summary = $this->summaryForRange($from, $to, $userId, $odcName);
        $nocPerformance = $this->nocPerformance($from, $to, $periodDays, $odcName);
        if ($userId) {
            $nocPerformance = array_values(array_filter(
                $nocPerformance,
                fn ($row) => (int) $row['user_id'] === $userId,
            ));
        }

        $categoryKpis = $this->categoryKpis($summary, $nocPerformance);
        $specialists = $this->specialistBadges($nocPerformance);
        $odcStats = $this->odcPerformance($from, $to, $periodDays, $odcName);
        $charts = $this->buildCharts($summary, $nocPerformance, $odcStats);
        $complaintClientShare = $this->complaintClientShare($from, $to, $complaintOdcName, $clientShareSource);
        $complaintPerformance = $this->complaintPerformance($from, $to, $userId, $odcName, $shift);
        $gamasSummary = $this->gamasSummary($from, $to);

        return response()->json([
            'period' => [
                'type' => $period,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'label' => $period === 'custom'
                    ? $from->translatedFormat('d M Y').' – '.$to->translatedFormat('d M Y')
                    : $this->periodLabel($period, $from, $to),
                'days' => $periodDays,
            ],
            'summary' => $summary,
            'category_kpis' => $categoryKpis,
            'kpis' => $categoryKpis,
            'specialists' => $specialists,
            'noc_performance' => $nocPerformance,
            'odc_stats' => $odcStats,
            'complaint_client_share' => $complaintClientShare,
            'complaint_performance' => $complaintPerformance,
            'ticket_summary' => $this->ticketSummary($from, $to, $odcName),
            'gamas_summary' => $gamasSummary,
            'charts' => $charts,
            'heatmap' => $this->weeklyHeatmap($to, $userId, $odcName),
            'recent_activities' => $this->recentActivities(),
            'noc_users' => User::role(['noc', 'administrator', 'teknisi'])
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->values(),
            'nav_badges' => [
                'monitoring' => 0,
                'input_harian' => DailyComplaint::whereDate('report_date', today())
                    ->whereIn('status', [ReportStatus::ON_PROGRESS, ReportStatus::WAITING_CONFIRMATION])
                    ->count(),
                'gamas' => DailyGamas::whereDate('report_date', today())
                    ->where('status', ReportStatus::ON_PROGRESS)
                    ->count(),
                'activations' => DailyActivation::whereDate('report_date', today())
                    ->where('status', ReportStatus::ON_PROGRESS)
                    ->count()
                    + DailyCctvSetup::whereDate('report_date', today())
                        ->where('status', ReportStatus::ON_PROGRESS)
                        ->count(),
                'dismantles' => Dismantle::whereIn('status', ['Pending', 'On-Progress'])->count(),
            ],
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function periodRange(string $period, Carbon $anchor): array
    {
        return match ($period) {
            'week' => [$anchor->copy()->startOfWeek(), $anchor->copy()->endOfWeek()],
            'month' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
            'year' => [$anchor->copy()->startOfYear(), $anchor->copy()->endOfYear()],
            default => [$anchor->copy()->startOfDay(), $anchor->copy()->endOfDay()],
        };
    }

    protected function periodLabel(string $period, Carbon $from, Carbon $to): string
    {
        return match ($period) {
            'week' => 'Minggu '.$from->translatedFormat('d M').' – '.$to->translatedFormat('d M Y'),
            'month' => $from->translatedFormat('F Y'),
            'year' => $from->translatedFormat('Y'),
            default => $from->translatedFormat('l, d F Y'),
        };
    }

    /** @return array<string, int> */
    protected function summaryForRange(Carbon $from, Carbon $to, ?int $userId, ?string $odcName = null): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $activations = DailyActivation::query()
            ->whereBetween('report_date', [$fromDate, $toDate]);

        $complaints = DailyComplaint::query()
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));

        $cctv = DailyCctvSetup::query()
            ->whereBetween('report_date', [$fromDate, $toDate]);

        $nocUpdates = DailyNocUpdate::query()
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));

        $tickets = ReportTicket::query()
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));

        // Aktivasi & CCTV dipetakan ke ODC lewat OLT/ODP/nama pelanggan (sama seperti statistik ODC).
        $oltMap = $this->oltNameToOdcMap();
        $odpMap = $this->odpNameToOdcMap();
        $customerMap = $this->customerNameToOdcMap();

        $activationCounts = $odcName
            ? $this->dailySummaryByOdc(
                DailyActivation::class,
                function ($row) use ($oltMap, $odpMap) {
                    $oltKey = $this->normalizeLookupName((string) ($row->olt_name ?? ''));
                    $odpKey = $this->normalizeLookupName((string) ($row->odp_name ?? ''));

                    return ($oltKey !== '' && isset($oltMap[$oltKey]))
                        ? $oltMap[$oltKey]
                        : (($odpKey !== '' && isset($odpMap[$odpKey])) ? $odpMap[$odpKey] : 'Tanpa ODC');
                },
                $from,
                $to,
                $userId,
                $odcName,
                ['olt_name', 'odp_name'],
            )
            : null;

        $cctvCounts = $odcName
            ? $this->dailySummaryByOdc(
                DailyCctvSetup::class,
                function ($row) use ($customerMap) {
                    $key = $this->normalizeLookupName((string) ($row->customer_name ?? ''));

                    return ($key !== '' && isset($customerMap[$key])) ? $customerMap[$key] : 'Tanpa ODC';
                },
                $from,
                $to,
                $userId,
                $odcName,
                ['customer_name'],
            )
            : null;

        return [
            'activations' => $odcName
                ? (int) ($activationCounts['value'] ?? 0)
                : (clone $activations)
                    ->when($userId, fn ($q) => $q->where('created_by', $userId))
                    ->count(),
            'activations_open' => $odcName
                ? (int) ($activationCounts['open'] ?? 0)
                : DailyActivation::query()
                    ->whereBetween('report_date', [$fromDate, $toDate])
                    ->where(function ($q) {
                        $q->whereNull('status')
                            ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                    })
                    ->when($userId, fn ($q) => $q->where('created_by', $userId))
                    ->count(),
            'activations_open_all' => $odcName
                ? (int) ($activationCounts['open_all'] ?? 0)
                : DailyActivation::query()
                    ->whereDate('report_date', '<=', $toDate)
                    ->where(function ($q) {
                        $q->whereNull('status')
                            ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                    })
                    ->when($userId, fn ($q) => $q->where('created_by', $userId))
                    ->count(),
            'activations_clear' => $odcName
                ? (int) ($activationCounts['clear'] ?? 0)
                : $this->countClearsInRange(DailyActivation::class, $from, $to, $userId),
            'complaints' => (clone $complaints)
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'complaints_open' => $this->countComplaintOpens($fromDate, $toDate, $userId, $odcName),
            'complaints_open_all' => $this->countComplaintOpens(null, $toDate, $userId, $odcName),
            'complaints_clear' => $this->complaintClearLikeRows($from, $to, $odcName)
                ->filter(fn (DailyComplaint $row) => $userId === null
                    || in_array($userId, $this->complaintClearActors($row), true))
                ->count(),
            'dismantles' => $this->countDismantleOpenedInRange($from, $to, $userId, $odcName),
            'dismantles_open' => $this->countDismantleOpens($fromDate, $toDate, $userId, $odcName),
            'dismantles_open_all' => $this->countDismantleOpensUpTo($toDate, $userId, $odcName),
            'dismantles_clear' => $this->countDismantleClears($from, $to, $userId, $odcName),
            'cctv' => $odcName
                ? (int) ($cctvCounts['value'] ?? 0)
                : (clone $cctv)
                    ->when($userId, fn ($q) => $q->where('created_by', $userId))
                    ->count(),
            'cctv_open' => $odcName
                ? (int) ($cctvCounts['open'] ?? 0)
                : $this->countOpensInRange(DailyCctvSetup::class, $fromDate, $toDate, $userId),
            'cctv_open_all' => $odcName
                ? (int) ($cctvCounts['open_all'] ?? 0)
                : $this->countOpensUpTo(DailyCctvSetup::class, $toDate, $userId),
            'cctv_clear' => $odcName
                ? (int) ($cctvCounts['clear'] ?? 0)
                : $this->countClearsInRange(DailyCctvSetup::class, $from, $to, $userId),
            'tickets' => (clone $tickets)
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'tickets_open' => ReportTicket::query()
                ->where('status', 'On-Progress')
                ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                    $q->whereBetween('opened_at', [$fromDate, $toDate])
                        ->orWhere(function ($q2) use ($from, $to) {
                            $q2->whereNull('opened_at')
                                ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                        });
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'tickets_open_all' => ReportTicket::query()
                ->where('status', 'On-Progress')
                ->where(function ($q) use ($to, $toDate) {
                    $q->whereDate('opened_at', '<=', $toDate)
                        ->orWhere('created_at', '<=', $to->copy()->endOfDay());
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'tickets_clear' => ReportTicket::query()
                ->whereNotNull('cleared_by')
                ->whereIn('status', ['Clear', 'Closed'])
                ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                    $q->whereBetween('cleared_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                        ->orWhere(function ($q2) use ($fromDate, $toDate) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('closed_at', [$fromDate, $toDate]);
                        });
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
                ->count(),
            'noc_updates' => (clone $nocUpdates)
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'noc_updates_open' => $this->countOpensInRange(DailyNocUpdate::class, $fromDate, $toDate, $userId, $odcName),
            'noc_updates_open_all' => $this->countOpensUpTo(DailyNocUpdate::class, $toDate, $userId, $odcName),
            'noc_updates_clear' => $this->countClearsInRange(DailyNocUpdate::class, $from, $to, $userId, $odcName),
            'gamas' => DailyGamas::query()
                ->whereBetween('report_date', [$fromDate, $toDate])
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->count(),
            'gamas_open' => $this->countOpensInRange(DailyGamas::class, $fromDate, $toDate, $userId, $odcName),
            'gamas_open_all' => $this->countOpensUpTo(DailyGamas::class, $toDate, $userId, $odcName),
            'gamas_clear' => $this->countClearsInRange(DailyGamas::class, $from, $to, $userId, $odcName),
        ];
    }

    /**
     * Widget Statistik Gamas (modul terpisah dari komplain).
     *
     * @return array{summary: array{total: int, open_all: int, clear: int}, by_kind: list<array<string, mixed>>, by_odc: list<array<string, mixed>>}
     */
    protected function gamasSummary(Carbon $from, Carbon $to): array
    {
        return app(GamasStatsService::class)->forRange($from->toDateString(), $to->toDateString());
    }

    /**
     * Ringkasan aktivasi/CCTV untuk satu ODC (dipetakan dari nama OLT/ODP/pelanggan).
     * Input & On-Progress period-based; On-Progress kumulatif (`open_all`) dan Clear memakai aturan
     * yang sama dengan summaryForRange tanpa filter ODC.
     *
     * @param  class-string  $modelClass
     * @param  callable(object): string  $resolveOdcName
     * @param  list<string>  $lookupColumns
     * @return array{value: int, open: int, open_all: int, clear: int}
     */
    protected function dailySummaryByOdc(
        string $modelClass,
        callable $resolveOdcName,
        Carbon $from,
        Carbon $to,
        ?int $userId,
        string $odcName,
        array $lookupColumns = [],
    ): array {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();

        $counts = ['value' => 0, 'open' => 0, 'open_all' => 0, 'clear' => 0];

        $rows = $modelClass::query()
            ->select(array_merge(['status', 'report_date', 'created_by', 'cleared_by', 'cleared_at'], $lookupColumns))
            ->where(function ($q) use ($toDate, $fromStart, $toEnd) {
                $q->whereDate('report_date', '<=', $toDate)
                    ->orWhereBetween('cleared_at', [$fromStart, $toEnd]);
            })
            ->cursor();

        foreach ($rows as $row) {
            if ($resolveOdcName($row) !== $odcName) {
                continue;
            }

            $reportDate = $row->report_date?->toDateString();
            $inPeriod = $reportDate !== null && $reportDate >= $fromDate && $reportDate <= $toDate;
            $upToTo = $reportDate !== null && $reportDate <= $toDate;
            $isClear = ReportStatus::isClear($row->status);
            $createdByMe = $userId === null || ($row->created_by !== null && (int) $row->created_by === $userId);
            $clearedByMe = $userId === null || ($row->cleared_by !== null && (int) $row->cleared_by === $userId);

            if ($createdByMe) {
                if ($inPeriod) {
                    $counts['value']++;
                    if (! $isClear) {
                        $counts['open']++;
                    }
                }
                if ($upToTo && ! $isClear) {
                    $counts['open_all']++;
                }
            }

            if ($clearedByMe && $isClear) {
                if ($row->cleared_at !== null) {
                    if ($row->cleared_at->between($fromStart, $toEnd)) {
                        $counts['clear']++;
                    }
                } elseif ($inPeriod) {
                    $counts['clear']++;
                }
            }
        }

        return $counts;
    }

    /** @return array<int, array<string, mixed>> */
    protected function nocPerformance(Carbon $from, Carbon $to, int $periodDays = 1, ?string $odcName = null): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $activationClears = $odcName
            ? collect()
            : $this->groupClears(DailyActivation::class, $fromDate, $toDate);
        $complaintClears = $this->groupComplaintClears($from, $to, $odcName);
        $dismantleClears = $this->groupDismantleClears($fromDate, $toDate, $odcName);
        $cctvClears = $odcName
            ? collect()
            : $this->groupClears(DailyCctvSetup::class, $fromDate, $toDate);
        $cctvInputs = $odcName
            ? collect()
            : $this->groupInputs(DailyCctvSetup::class, $fromDate, $toDate);
        $nocClears = $this->groupClears(DailyNocUpdate::class, $fromDate, $toDate, $odcName);
        $gamasClears = $this->groupClears(DailyGamas::class, $fromDate, $toDate, $odcName);

        $activationOpens = $odcName
            ? collect()
            : $this->groupOpens(DailyActivation::class, $fromDate, $toDate);
        $complaintOpens = $this->groupComplaintOpens($fromDate, $toDate, $odcName);
        $dismantleOpens = $this->groupDismantleOpens($fromDate, $toDate, $odcName);
        $cctvOpens = $odcName
            ? collect()
            : $this->groupOpens(DailyCctvSetup::class, $fromDate, $toDate);
        $nocOpens = $this->groupOpens(DailyNocUpdate::class, $fromDate, $toDate, $odcName);
        $gamasOpens = $this->groupOpens(DailyGamas::class, $fromDate, $toDate, $odcName);

        $ticketClears = ReportTicket::query()
            ->select('cleared_by', DB::raw('COUNT(*) as total'))
            ->whereNotNull('cleared_by')
            ->whereIn('status', ['Clear', 'Closed'])
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('closed_at', [$fromDate, $toDate]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('cleared_by')
            ->get()
            ->keyBy('cleared_by');

        // Poin open tiket diberikan ke pembuat (created_by) dan tetap dihitung meski tiket sudah di-Clear.
        $ticketOpens = ReportTicket::query()
            ->select('created_by', DB::raw('COUNT(*) as total'))
            ->whereNotNull('created_by')
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere('status', '!=', TicketStatus::CANCELLED);
            })
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('created_by')
            ->get()
            ->keyBy('created_by');

        $activationInputs = $odcName
            ? collect()
            : $this->groupInputs(DailyActivation::class, $fromDate, $toDate);
        $complaintInputs = $this->groupInputs(DailyComplaint::class, $fromDate, $toDate, $odcName);
        $dismantleInputs = $this->groupDismantleInputs($fromDate, $toDate, $odcName);
        $gamasInputs = $this->groupInputs(DailyGamas::class, $fromDate, $toDate, $odcName);

        $userIds = collect([
            $activationClears, $complaintClears, $dismantleClears, $ticketClears, $cctvClears, $cctvInputs, $nocClears, $gamasClears,
            $activationInputs, $complaintInputs, $dismantleInputs, $gamasInputs,
            $activationOpens, $complaintOpens, $ticketOpens, $dismantleOpens, $cctvOpens, $nocOpens, $gamasOpens,
        ])
            ->flatMap(fn ($rows) => $rows->keys())
            ->unique()
            ->filter()
            ->values();

        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name'])->keyBy('id');

        $rows = $userIds
            ->map(function ($id) use (
                $users,
                $activationClears,
                $complaintClears,
                $dismantleClears,
                $ticketClears,
                $ticketOpens,
                $cctvClears,
                $cctvInputs,
                $nocClears,
                $gamasClears,
                $activationInputs,
                $complaintInputs,
                $dismantleInputs,
                $gamasInputs,
                $activationOpens,
                $complaintOpens,
                $dismantleOpens,
                $cctvOpens,
                $nocOpens,
                $gamasOpens,
                $periodDays,
            ) {
                $activationsClear = (int) ($activationClears->get($id)?->total ?? 0);
                $complaintsClear = (int) ($complaintClears->get($id)?->total ?? 0);
                $dismantlesClear = (int) ($dismantleClears->get($id)?->total ?? 0);
                $ticketsClear = (int) ($ticketClears->get($id)?->total ?? 0);
                $activationsOpen = (int) ($activationOpens->get($id)?->total ?? 0);
                $complaintsOpen = (int) ($complaintOpens->get($id)?->total ?? 0);
                $ticketsOpen = (int) ($ticketOpens->get($id)?->total ?? 0);
                $dismantlesOpen = (int) ($dismantleOpens->get($id)?->total ?? 0);
                $cctvOpen = (int) ($cctvOpens->get($id)?->total ?? 0);
                $cctvClear = (int) ($cctvClears->get($id)?->total ?? 0);
                $nocClear = (int) ($nocClears->get($id)?->total ?? 0);
                $nocOpen = (int) ($nocOpens->get($id)?->total ?? 0);
                $gamasClear = (int) ($gamasClears->get($id)?->total ?? 0);
                $gamasOpen = (int) ($gamasOpens->get($id)?->total ?? 0);
                $cctv = max($cctvClear, (int) ($cctvInputs->get($id)?->total ?? 0));
                $total = $activationsClear + $complaintsClear + $dismantlesClear + $ticketsClear + $cctvClear + $nocClear + $gamasClear
                    + $activationsOpen + $complaintsOpen + $ticketsOpen + $dismantlesOpen + $cctvOpen + $nocOpen + $gamasOpen;

                return [
                    'user_id' => (int) $id,
                    'name' => $users->get($id)?->name ?? 'User #'.$id,
                    'activations' => (int) ($activationInputs->get($id)?->total ?? 0),
                    'activations_open' => $activationsOpen,
                    'activations_clear' => $activationsClear,
                    'complaints' => (int) ($complaintInputs->get($id)?->total ?? 0),
                    'complaints_open' => $complaintsOpen,
                    'complaints_clear' => $complaintsClear,
                    'dismantles' => (int) ($dismantleInputs->get($id)?->total ?? 0),
                    'dismantles_open' => $dismantlesOpen,
                    'dismantles_clear' => $dismantlesClear,
                    'tickets_open' => $ticketsOpen,
                    'tickets_clear' => $ticketsClear,
                    'cctv' => $cctv,
                    'cctv_open' => $cctvOpen,
                    'cctv_clear' => $cctvClear,
                    'noc_updates_open' => $nocOpen,
                    'noc_updates_clear' => $nocClear,
                    'gamas' => (int) ($gamasInputs->get($id)?->total ?? 0),
                    'gamas_open' => $gamasOpen,
                    'gamas_clear' => $gamasClear,
                    'total' => $total,
                    'avg_per_day' => round($total / max(1, $periodDays), 2),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $grandTotal = max(1, (int) $rows->sum('total'));

        return $rows
            ->map(function (array $row) use ($grandTotal) {
                $row['contribution_pct'] = round(($row['total'] / $grandTotal) * 100, 1);

                return $row;
            })
            ->all();
    }

    /**
     * Performa penanganan komplain per petugas NOC (alur baru: On-Progress →
     * Menunggu Konfirmasi → Clear, dengan auto-clear 30 menit).
     *
     * - `total` / `open` (On-Progress + Menunggu Konfirmasi): komplain input dalam periode (report_date).
     * - `open_all` / `in_progress` / `waiting` kartu atas: kumulatif (report_date ≤ sampai), belum Clear.
     * - durasi rata-rata & kategori performa: komplain yang di-Clear dalam periode (cleared_at).
     *
     * @return array{summary: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    protected function ticketSummary(Carbon $from, Carbon $to, ?string $odcName = null): array
    {
        $query = ReportTicket::query()
            ->whereDate('opened_at', '>=', $from->toDateString())
            ->whereDate('opened_at', '<=', $to->toDateString())
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));

        $tickets = (clone $query)->get(['source', 'status']);
        $counts = (clone $query)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $countStatus = fn (string $status): int => (int) ($counts[$status] ?? 0);

        return [
            'total' => $tickets->count(),
            'direct' => $tickets->filter(fn ($t) => $t->source !== 'complaint')->count(),
            'from_complaint' => $tickets->filter(fn ($t) => $t->source === 'complaint')->count(),
            'open' => $countStatus(TicketStatus::OPEN),
            'assigned' => $countStatus(TicketStatus::ASSIGNED),
            'on_site' => $countStatus(TicketStatus::ON_SITE),
            'in_progress' => $countStatus(TicketStatus::IN_PROGRESS),
            'completed' => $countStatus(TicketStatus::COMPLETED),
            'clear' => $countStatus(TicketStatus::LEGACY_CLEAR) + $countStatus(TicketStatus::LEGACY_CLOSED),
            'close' => $countStatus(TicketStatus::LEGACY_CLEAR) + $countStatus(TicketStatus::LEGACY_CLOSED),
            'cancelled' => $countStatus(TicketStatus::CANCELLED),
            'active' => $countStatus(TicketStatus::LEGACY_ON_PROGRESS),
            'finished' => $countStatus(TicketStatus::LEGACY_CLEAR) + $countStatus(TicketStatus::LEGACY_CLOSED),
        ];
    }

    protected function complaintPerformance(Carbon $from, Carbon $to, ?int $userId, ?string $odcName = null, ?int $shift = null): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();
        $asOf = $this->complaintPerformanceAsOf($toDate);

        $inputs = DailyComplaint::query()
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('created_by', $userId))
            ->when($shift, fn ($q) => $q->where('shift', $shift))
            ->get(['id', 'created_by', 'status', 'parent_complaint_id', 'ticket_id', 'escalated_at', 'handled_at']);

        $cleared = DailyComplaint::query()
            ->where('status', ReportStatus::CLEAR)
            ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$fromStart, $toEnd])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('report_date', [$fromDate, $toDate]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, function ($q) use ($userId) {
                $q->where(function ($q2) use ($userId) {
                    $q2->where('cleared_by', $userId)
                        ->orWhere(fn ($q3) => $q3->where('auto_cleared', true)->where('created_by', $userId));
                });
            })
            ->when($shift, fn ($q) => $q->where('shift', $shift))
            ->get(['id', 'created_by', 'cleared_by', 'status', 'handling_minutes', 'performance_category', 'auto_cleared']);

        $clearLike = $this->complaintClearLikeRows($from, $to, $odcName)
            ->when($shift, fn ($rows) => $rows->filter(fn ($c) => (int) ($c->shift ?? 0) === $shift))
            ->when($userId, fn ($rows) => $rows->filter(
                fn ($c) => in_array($userId, $this->complaintClearActors($c), true)
            ));

        $openBase = DailyComplaint::query()
            ->whereDate('report_date', '<=', $toDate)
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('created_by', $userId))
            ->when($shift, fn ($q) => $q->where('shift', $shift));

        $openAllQuery = clone $openBase;
        $this->scopeComplaintOpen($openAllQuery, $toDate);
        $openAll = $openAllQuery->count();
        $inProgressAll = (clone $openBase)->where('status', ReportStatus::ON_PROGRESS)->count();
        $waitingAll = (clone $openBase)->where('status', ReportStatus::WAITING_CONFIRMATION)->count();

        $categories = array_fill_keys(DailyComplaint::PERFORMANCE_CATEGORIES, 0);
        $withDuration = $cleared->filter(fn (DailyComplaint $c) => $c->handling_minutes !== null);
        foreach ($withDuration as $c) {
            $key = (string) $c->performance_category;
            if (array_key_exists($key, $categories)) {
                $categories[$key]++;
            }
        }
        $avgMinutes = $withDuration->count() > 0
            ? (int) round((float) $withDuration->avg('handling_minutes'))
            : null;

        /** @var array<string, array<string, mixed>> $byUser */
        $byUser = [];
        $emptyRow = fn (): array => [
            'total' => 0,
            'open' => 0,
            'in_progress' => 0,
            'waiting' => 0,
            'clear' => 0,
            'clear_final' => 0,
            'escalated' => 0,
            'auto_cleared' => 0,
            'durations' => [],
            'sla_items' => [],
            'categories' => array_fill_keys(DailyComplaint::PERFORMANCE_CATEGORIES, 0),
        ];

        foreach ($inputs as $c) {
            $key = (string) ($c->created_by ?? 0);
            $byUser[$key] ??= $emptyRow();
            $byUser[$key]['total']++;
            if (! $this->isComplaintPerformanceClear($c, $asOf)) {
                $byUser[$key]['open']++;
            }
            if ($c->status === ReportStatus::ON_PROGRESS) {
                $byUser[$key]['in_progress']++;
            }
            if ($c->status === ReportStatus::WAITING_CONFIRMATION) {
                $byUser[$key]['waiting']++;
            }
            if ($c->ticket_id || $c->escalated_at) {
                $byUser[$key]['escalated']++;
            }
        }

        foreach ($clearLike as $c) {
            foreach ($this->complaintClearActors($c) as $actor) {
                $key = (string) $actor;
                $byUser[$key] ??= $emptyRow();
                $byUser[$key]['clear']++;
            }
        }

        foreach ($cleared as $c) {
            $key = (string) ($c->cleared_by ?? $c->created_by ?? 0);
            $byUser[$key] ??= $emptyRow();
            $byUser[$key]['clear_final']++;
            $byUser[$key]['sla_items'][] = $c;
            if ($c->auto_cleared) {
                $byUser[$key]['auto_cleared']++;
            }
            if ($c->handling_minutes !== null) {
                $byUser[$key]['durations'][] = (int) $c->handling_minutes;
                $cat = (string) $c->performance_category;
                if (array_key_exists($cat, $byUser[$key]['categories'])) {
                    $byUser[$key]['categories'][$cat]++;
                }
            }
        }

        $userIds = array_values(array_filter(array_map('intval', array_keys($byUser))));
        $names = $userIds !== []
            ? User::whereIn('id', $userIds)->pluck('name', 'id')
            : collect();

        $rows = collect($byUser)
            ->map(function (array $row, string $key) use ($names) {
                $userIdKey = (int) $key;
                $durations = $row['durations'];
                $sla = ComplaintSla::summary($row['sla_items']);
                unset($row['durations'], $row['sla_items']);

                return [
                    'user_id' => $userIdKey,
                    'name' => $names->get($userIdKey) ?: ($userIdKey > 0 ? 'User #'.$userIdKey : 'Tanpa petugas'),
                    ...$row,
                    'avg_minutes' => $durations !== []
                        ? (int) round(array_sum($durations) / count($durations))
                        : null,
                    'sla' => $sla,
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        return [
            'summary' => [
                'total' => $inputs->count(),
                'open' => $inputs->filter(fn (DailyComplaint $c) => ! $this->isComplaintPerformanceClear($c, $asOf))->count(),
                'open_all' => $openAll,
                'in_progress' => $inProgressAll,
                'waiting' => $waitingAll,
                'clear' => $clearLike->count(),
                'clear_final' => $cleared->count(),
                'escalated' => $inputs->filter(fn (DailyComplaint $c) => (bool) $c->ticket_id || (bool) $c->escalated_at)->count(),
                'avg_minutes' => $avgMinutes,
                'auto_cleared' => $cleared->filter(fn (DailyComplaint $c) => (bool) $c->auto_cleared)->count(),
                'repeat' => $inputs->filter(fn (DailyComplaint $c) => (bool) $c->parent_complaint_id)->count(),
                'categories' => $categories,
                'sla' => ComplaintSla::summary($cleared),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Statistik per ODC (Komplain, Ticket, Update NOC, Dismantle).
     * Aktivasi/CCTV belum punya odc_name → selalu 0.
     * Group by kolom mentah (kompatibel ONLY_FULL_GROUP_BY), normalisasi nama di PHP.
     *
     * @return list<array<string, mixed>>
     */
    protected function odcPerformance(Carbon $from, Carbon $to, int $periodDays = 1, ?string $odcName = null): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();

        $complaintClears = $this->mergeOdcCounts(
            $this->complaintClearLikeRows($from, $to, $odcName)
                ->map(fn (DailyComplaint $row) => (object) ['odc_name' => $row->odc_name, 'total' => 1]),
            'odc_name',
        );

        $complaintOpens = $this->mergeOdcCounts(
            $this->complaintOpenRowsByOdc($toDate, $odcName),
            'odc_name',
        );

        $ticketClears = $this->mergeOdcCounts(
            ReportTicket::query()
                ->selectRaw('odc_name, COUNT(*) as total')
                ->whereIn('status', ['Clear', 'Closed'])
                ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate) {
                    $q->whereBetween('cleared_at', [$fromStart, $toEnd])
                        ->orWhere(function ($q2) use ($fromDate, $toDate) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('closed_at', [$fromDate, $toDate]);
                        });
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->groupBy('odc_name')
                ->get(),
            'odc_name',
        );

        $ticketOpens = $this->mergeOdcCounts(
            ReportTicket::query()
                ->selectRaw('odc_name, COUNT(*) as total')
                ->where('status', 'On-Progress')
                ->where(function ($q) use ($to, $toDate) {
                    $q->whereDate('opened_at', '<=', $toDate)
                        ->orWhere('created_at', '<=', $to->copy()->endOfDay());
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->groupBy('odc_name')
                ->get(),
            'odc_name',
        );

        $nocClears = $this->mergeOdcCounts(
            DailyNocUpdate::query()
                ->selectRaw('odc_name, COUNT(*) as total')
                ->where('status', ReportStatus::CLEAR)
                ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate) {
                    $q->whereBetween('cleared_at', [$fromStart, $toEnd])
                        ->orWhere(function ($q2) use ($fromDate, $toDate) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('report_date', [$fromDate, $toDate]);
                        });
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->groupBy('odc_name')
                ->get(),
            'odc_name',
        );

        $nocOpens = $this->mergeOdcCounts(
            DailyNocUpdate::query()
                ->selectRaw('odc_name, COUNT(*) as total')
                ->whereDate('report_date', '<=', $toDate)
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                })
                ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
                ->groupBy('odc_name')
                ->get(),
            'odc_name',
        );

        $dismantleClears = $this->remapLocationCountsToOdc(
            $this->mergeOdcCounts(
                Dismantle::query()
                    ->selectRaw('location, COUNT(*) as total')
                    ->where('status', 'Clear')
                    ->where(function ($q) use ($fromDate, $toDate, $fromStart, $toEnd) {
                        $q->whereBetween('closed_at', [$fromDate, $toDate])
                            ->orWhere(function ($q2) use ($fromStart, $toEnd) {
                                $q2->whereNull('closed_at')
                                    ->whereBetween('updated_at', [$fromStart, $toEnd]);
                            });
                    })
                    ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
                    ->groupBy('location')
                    ->get(),
                'location',
            ),
        );

        $dismantleOpens = $this->remapLocationCountsToOdc(
            $this->mergeOdcCounts(
                Dismantle::query()
                    ->selectRaw('location, COUNT(*) as total')
                    ->whereIn('status', ['Pending', 'On-Progress'])
                    ->where(function ($q) use ($toDate) {
                        $q->whereDate('opened_at', '<=', $toDate)
                            ->orWhere(function ($q2) use ($toDate) {
                                $q2->whereNull('opened_at')
                                    ->whereDate('created_at', '<=', $toDate);
                            });
                    })
                    ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
                    ->groupBy('location')
                    ->get(),
                'location',
            ),
        );

        $activationClears = $this->activationCountsByOdc($from, $to, true, $odcName);
        $activationOpens = $this->activationCountsByOdc($from, $to, false, $odcName);
        $cctvClears = $this->cctvCountsByOdc($from, $to, true, $odcName);
        $cctvOpens = $this->cctvCountsByOdc($from, $to, false, $odcName);

        $odcKeys = collect([
            $complaintClears, $complaintOpens, $ticketClears, $ticketOpens,
            $nocClears, $nocOpens, $dismantleClears, $dismantleOpens,
            $activationClears, $activationOpens, $cctvClears, $cctvOpens,
        ])
            ->flatMap(fn ($rows) => $rows->keys())
            ->unique()
            ->filter()
            ->values();

        $rows = $odcKeys
            ->map(function ($key) use (
                $complaintClears,
                $complaintOpens,
                $ticketClears,
                $ticketOpens,
                $nocClears,
                $nocOpens,
                $dismantleClears,
                $dismantleOpens,
                $activationClears,
                $activationOpens,
                $cctvClears,
                $periodDays,
            ) {
                $complaintsClear = (int) ($complaintClears->get($key) ?? 0);
                $complaintsOpen = (int) ($complaintOpens->get($key) ?? 0);
                $ticketsClear = (int) ($ticketClears->get($key) ?? 0);
                $ticketsOpen = (int) ($ticketOpens->get($key) ?? 0);
                $nocClear = (int) ($nocClears->get($key) ?? 0);
                $nocOpen = (int) ($nocOpens->get($key) ?? 0);
                $dismantlesClear = (int) ($dismantleClears->get($key) ?? 0);
                $dismantlesOpen = (int) ($dismantleOpens->get($key) ?? 0);
                $activationsClear = (int) ($activationClears->get($key) ?? 0);
                $activationsOpen = (int) ($activationOpens->get($key) ?? 0);
                $cctvClear = (int) ($cctvClears->get($key) ?? 0);
                $total = $complaintsClear + $ticketsClear + $nocClear + $dismantlesClear
                    + $activationsClear + $cctvClear;

                return [
                    'odc_name' => (string) $key,
                    'complaints_open' => $complaintsOpen,
                    'complaints_clear' => $complaintsClear,
                    'activations_open' => $activationsOpen,
                    'activations_clear' => $activationsClear,
                    'tickets_open' => $ticketsOpen,
                    'tickets_clear' => $ticketsClear,
                    'cctv_clear' => $cctvClear,
                    'dismantles_open' => $dismantlesOpen,
                    'dismantles_clear' => $dismantlesClear,
                    'noc_updates_open' => $nocOpen,
                    'noc_updates_clear' => $nocClear,
                    'total' => $total,
                    'avg_per_day' => round($total / max(1, $periodDays), 2),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $grandTotal = max(1, (int) $rows->sum('total'));

        return $rows
            ->map(function (array $row) use ($grandTotal) {
                $row['contribution_pct'] = round(($row['total'] / $grandTotal) * 100, 1);

                return $row;
            })
            ->all();
    }

    /**
     * Map OLT name (lowercase) → ODC name via olts.odc_id.
     *
     * @return array<string, string>
     */
    protected function oltNameToOdcMap(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        Olt::query()
            ->with('odc:id,name')
            ->whereNotNull('odc_id')
            ->get(['id', 'name', 'odc_id'])
            ->each(function (Olt $olt) use (&$cache): void {
                $oltKey = mb_strtolower(trim((string) $olt->name));
                $odcName = trim((string) ($olt->odc?->name ?? ''));
                if ($oltKey !== '' && $odcName !== '') {
                    $cache[$oltKey] = $odcName;
                }
            });

        return $cache;
    }

    /**
     * Map ODP name (lowercase) → ODC name.
     *
     * @return array<string, string>
     */
    protected function odpNameToOdcMap(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        Odp::query()
            ->with('odc:id,name')
            ->get(['id', 'name', 'odc_id'])
            ->each(function (Odp $odp) use (&$cache): void {
                $odpKey = mb_strtolower(trim((string) $odp->name));
                $odcName = trim((string) ($odp->odc?->name ?? ''));
                if ($odpKey !== '' && $odcName !== '') {
                    $cache[$odpKey] = $odcName;
                }
            });

        return $cache;
    }

    /**
     * Map customer name (lowercase, paren suffix stripped) → ODC name.
     *
     * @return array<string, string>
     */
    protected function customerNameToOdcMap(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        Customer::query()
            ->with('odc:id,name')
            ->get(['id', 'name', 'odc_id'])
            ->each(function (Customer $customer) use (&$cache): void {
                $key = $this->normalizeLookupName((string) $customer->name);
                if ($key === '') {
                    return;
                }
                $odcName = trim((string) ($customer->odc?->name ?? ''));
                $cache[$key] = $odcName !== '' ? $odcName : 'Tanpa ODC';
            });

        return $cache;
    }

    protected function normalizeLookupName(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/\s*\([^)]*\)\s*$/u', '', $value) ?? $value;

        return mb_strtolower(trim($value));
    }

    /**
     * Aktivasi → ODC: utamakan olt_name (master OLT.odc_id), fallback odp_name.
     *
     * @return Collection<string, int>
     */
    protected function activationCountsByOdc(
        Carbon $from,
        Carbon $to,
        bool $cleared,
        ?string $odcName = null,
    ): Collection {
        $oltMap = $this->oltNameToOdcMap();
        $odpMap = $this->odpNameToOdcMap();

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();

        $query = DailyActivation::query()->select(['olt_name', 'odp_name', 'status', 'cleared_at', 'report_date']);

        if ($cleared) {
            $query->where('status', ReportStatus::CLEAR)
                ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate) {
                    $q->whereBetween('cleared_at', [$fromStart, $toEnd])
                        ->orWhere(function ($q2) use ($fromDate, $toDate) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('report_date', [$fromDate, $toDate]);
                        });
                });
        } else {
            $query->whereDate('report_date', '<=', $toDate)
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                });
        }

        $merged = [];
        foreach ($query->cursor() as $row) {
            $oltKey = $this->normalizeLookupName((string) ($row->olt_name ?? ''));
            $odpKey = $this->normalizeLookupName((string) ($row->odp_name ?? ''));

            if ($oltKey !== '' && isset($oltMap[$oltKey])) {
                $key = $oltMap[$oltKey];
            } elseif ($odpKey !== '' && isset($odpMap[$odpKey])) {
                $key = $odpMap[$odpKey];
            } else {
                $key = 'Tanpa ODC';
            }

            if ($odcName && $key !== $odcName) {
                continue;
            }

            $merged[$key] = ($merged[$key] ?? 0) + 1;
        }

        return collect($merged);
    }

    /**
     * @return Collection<string, int>
     */
    protected function cctvCountsByOdc(
        Carbon $from,
        Carbon $to,
        bool $cleared,
        ?string $odcName = null,
    ): Collection {
        return $this->resolvedDailyCountsByOdc(
            DailyCctvSetup::class,
            'customer_name',
            $this->customerNameToOdcMap(),
            $from,
            $to,
            $cleared,
            $odcName,
        );
    }

    /**
     * @param  class-string  $modelClass
     * @param  array<string, string>  $nameToOdc
     * @return Collection<string, int>
     */
    protected function resolvedDailyCountsByOdc(
        string $modelClass,
        string $lookupColumn,
        array $nameToOdc,
        Carbon $from,
        Carbon $to,
        bool $cleared,
        ?string $odcName = null,
    ): Collection {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();

        $query = $modelClass::query()->select([$lookupColumn, 'status', 'cleared_at', 'report_date']);

        if ($cleared) {
            $query->where('status', ReportStatus::CLEAR)
                ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate) {
                    $q->whereBetween('cleared_at', [$fromStart, $toEnd])
                        ->orWhere(function ($q2) use ($fromDate, $toDate) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('report_date', [$fromDate, $toDate]);
                        });
                });
        } else {
            $query->whereDate('report_date', '<=', $toDate)
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                });
        }

        $merged = [];
        foreach ($query->cursor() as $row) {
            $lookup = $this->normalizeLookupName((string) ($row->{$lookupColumn} ?? ''));
            $key = ($lookup !== '' && isset($nameToOdc[$lookup]))
                ? $nameToOdc[$lookup]
                : 'Tanpa ODC';

            if ($odcName && $key !== $odcName) {
                continue;
            }

            $merged[$key] = ($merged[$key] ?? 0) + 1;
        }

        return collect($merged);
    }

    /**
     * Persentase kontribusi client (top 10) dari komplain dan/atau tiket.
     * Filter ODC & source hanya memengaruhi ranking ini.
     *
     * @param  'all'|'complaint'|'ticket'  $source
     * @return array{total: int, complaints_total: int, tickets_total: int, source: string, rows: list<array<string, mixed>>}
     */
    protected function complaintClientShare(
        Carbon $from,
        Carbon $to,
        ?string $odcName = null,
        string $source = 'all',
    ): array {
        $byClient = [];

        $bump = function (
            string $key,
            string $name,
            ?string $code,
            ?string $odc,
            string $type,
        ) use (&$byClient): void {
            if (! isset($byClient[$key])) {
                $byClient[$key] = [
                    'key' => $key,
                    'name' => $name,
                    'customer_code' => $code,
                    'odc_name' => $odc,
                    'is_gamas' => false,
                    'complaints_count' => 0,
                    'tickets_count' => 0,
                ];
            }
            if ($type === 'complaint') {
                $byClient[$key]['complaints_count']++;
            } else {
                $byClient[$key]['tickets_count']++;
            }
            if (! $byClient[$key]['odc_name'] && $odc) {
                $byClient[$key]['odc_name'] = $odc;
            }
            if (! $byClient[$key]['customer_code'] && $code) {
                $byClient[$key]['customer_code'] = $code;
            }
        };

        $complaints = DailyComplaint::query()
            ->select([
                'customer_id',
                'customer_code',
                'customer_name',
                'odc_name',
            ])
            ->whereBetween('report_date', [$from->toDateString(), $to->toDateString()])
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->get();

        foreach ($complaints as $row) {
            $code = trim((string) ($row->customer_code ?? ''));
            $name = trim((string) ($row->customer_name ?? ''));
            if ($code === '' && $name === '' && ! $row->customer_id) {
                continue;
            }
            $key = $code !== ''
                ? 'code:'.mb_strtolower($code)
                : ($row->customer_id ? 'id:'.$row->customer_id : 'name:'.mb_strtolower($name));
            $name = $name !== '' ? $name : ($code !== '' ? $code : 'Pelanggan');

            $bump(
                $key,
                $name,
                $code,
                $row->odc_name ? (string) $row->odc_name : null,
                'complaint',
            );
        }

        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $tickets = ReportTicket::query()
            ->select(['customer_code', 'customer_name', 'odc_name', 'location'])
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->get();

        foreach ($tickets as $row) {
            $code = trim((string) ($row->customer_code ?? ''));
            $name = trim((string) ($row->customer_name ?? ''));
            if ($code === '' && $name === '') {
                continue;
            }
            $key = $code !== ''
                ? 'code:'.mb_strtolower($code)
                : 'name:'.mb_strtolower($name);
            $name = $name !== '' ? $name : $code;

            $bump(
                $key,
                $name,
                $code !== '' ? $code : null,
                $row->odc_name ? (string) $row->odc_name : null,
                'ticket',
            );
        }

        $complaintsTotal = (int) array_sum(array_column($byClient, 'complaints_count'));
        $ticketsTotal = (int) array_sum(array_column($byClient, 'tickets_count'));

        foreach ($byClient as &$client) {
            $client['count'] = match ($source) {
                'complaint' => (int) $client['complaints_count'],
                'ticket' => (int) $client['tickets_count'],
                default => (int) $client['complaints_count'] + (int) $client['tickets_count'],
            };
        }
        unset($client);

        $byClient = array_filter($byClient, fn (array $c) => (int) $c['count'] > 0);
        $actualTotal = (int) array_sum(array_column($byClient, 'count'));
        $total = max(1, $actualTotal);

        $rows = collect($byClient)
            ->sortByDesc('count')
            ->take(10)
            ->values()
            ->map(function (array $client) use ($total) {
                $count = (int) $client['count'];

                return [
                    'key' => $client['key'],
                    'name' => $client['name'],
                    'customer_code' => $client['customer_code'],
                    'odc_name' => $client['odc_name'],
                    'is_gamas' => $client['is_gamas'],
                    'complaints_count' => (int) $client['complaints_count'],
                    'tickets_count' => (int) $client['tickets_count'],
                    'count' => $count,
                    'pct' => round(($count / $total) * 100, 1),
                ];
            })
            ->all();

        return [
            'total' => $actualTotal,
            'complaints_total' => $complaintsTotal,
            'tickets_total' => $ticketsTotal,
            'source' => $source,
            'rows' => $rows,
        ];
    }

    /**
     * Gabungkan hasil GROUP BY kolom mentah → key ODC ternormalisasi.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return \Illuminate\Support\Collection<string, int>
     */
    protected function mergeOdcCounts($rows, string $column): \Illuminate\Support\Collection
    {
        $merged = [];

        foreach ($rows as $row) {
            $raw = trim((string) ($row->{$column} ?? ''));
            $key = $raw !== '' ? $raw : 'Tanpa ODC';
            $merged[$key] = ($merged[$key] ?? 0) + (int) ($row->total ?? 0);
        }

        return collect($merged);
    }

    /**
     * Map nama lokasi (lowercase) → nama ODC.
     * Termasuk identity map nama ODC agar lokasi = nama ODC tetap valid.
     *
     * @return array<string, string>
     */
    protected function locationNameToOdcMap(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];

        Odc::query()->get(['name'])->each(function (Odc $odc) use (&$cache): void {
            $name = trim((string) $odc->name);
            if ($name !== '') {
                $cache[mb_strtolower($name)] = $name;
            }
        });

        Location::query()
            ->with('odc:id,name')
            ->whereNotNull('odc_id')
            ->get(['id', 'name', 'odc_id'])
            ->each(function (Location $location) use (&$cache): void {
                $key = mb_strtolower(trim((string) $location->name));
                $odcName = trim((string) ($location->odc?->name ?? ''));
                if ($key !== '' && $odcName !== '') {
                    $cache[$key] = $odcName;
                }
            });

        return $cache;
    }

    /**
     * @param  \Illuminate\Support\Collection<string, int>  $byLocation
     * @return \Illuminate\Support\Collection<string, int>
     */
    protected function remapLocationCountsToOdc(Collection $byLocation): Collection
    {
        $map = $this->locationNameToOdcMap();
        $merged = [];

        foreach ($byLocation as $location => $count) {
            $raw = trim((string) $location);
            if ($raw === '' || mb_strtolower($raw) === 'tanpa odc') {
                $key = 'Tanpa ODC';
            } else {
                $norm = mb_strtolower($raw);
                $key = $map[$norm] ?? $raw;
            }
            $merged[$key] = ($merged[$key] ?? 0) + (int) $count;
        }

        return collect($merged);
    }

    /**
     * @return list<string>
     */
    protected function locationNamesForOdc(string $odcName): array
    {
        return Location::query()
            ->whereHas('odc', fn ($q) => $q->where('name', $odcName))
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($n) => (string) $n)
            ->all();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Dismantle>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\Dismantle>
     */
    protected function scopeDismantleByOdc($query, string $odcName)
    {
        $aliases = $this->locationNamesForOdc($odcName);

        return $query->where(function ($q) use ($odcName, $aliases) {
            $q->where('location', $odcName)
                ->orWhere('area', $odcName)
                ->orWhere('location', 'like', '%'.$odcName.'%')
                ->orWhere('area', 'like', '%'.$odcName.'%');

            if ($aliases !== []) {
                $q->orWhereIn('location', $aliases);
            }
        });
    }

    protected function countDismantleOpenedInRange(
        Carbon $from,
        Carbon $to,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        return Dismantle::query()
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                    });
            })
            ->when($userId, fn ($q) => $q->where(function ($q2) use ($userId) {
                $q2->where('created_by', $userId)->orWhere('assigned_to', $userId);
            }))
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->count();
    }

    protected function countDismantleOpens(
        string $fromDate,
        string $toDate,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        return Dismantle::query()
            ->whereIn('status', ['Pending', 'On-Progress'])
            ->where(function ($q) use ($fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$fromDate, $toDate]);
                    });
            })
            ->when($userId, fn ($q) => $q->where(function ($q2) use ($userId) {
                $q2->where('created_by', $userId)->orWhere('assigned_to', $userId);
            }))
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->count();
    }

    protected function countDismantleOpensUpTo(
        string $toDate,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        return Dismantle::query()
            ->whereIn('status', ['Pending', 'On-Progress'])
            ->where(function ($q) use ($toDate) {
                $q->whereDate('opened_at', '<=', $toDate)
                    ->orWhere(function ($q2) use ($toDate) {
                        $q2->whereNull('opened_at')
                            ->whereDate('created_at', '<=', $toDate);
                    });
            })
            ->when($userId, fn ($q) => $q->where(function ($q2) use ($userId) {
                $q2->where('created_by', $userId)->orWhere('assigned_to', $userId);
            }))
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->count();
    }

    protected function countDismantleClears(
        Carbon $from,
        Carbon $to,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        return Dismantle::query()
            ->where('status', 'Clear')
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('closed_at', [$fromDate, $toDate]);
                    })
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('cleared_at')
                            ->whereNull('closed_at')
                            ->whereBetween('completed_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()]);
                    });
            })
            ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->count();
    }

    protected function groupDismantleClears(string $fromDate, string $toDate, ?string $odcName = null)
    {
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        return Dismantle::query()
            ->select('cleared_by', DB::raw('COUNT(*) as total'))
            ->where('status', 'Clear')
            ->whereNotNull('cleared_by')
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$from, $to])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('closed_at', [$fromDate, $toDate]);
                    })
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('cleared_at')
                            ->whereNull('closed_at')
                            ->whereBetween('completed_at', [$from, $to]);
                    });
            })
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->groupBy('cleared_by')
            ->get()
            ->keyBy('cleared_by');
    }

    protected function groupDismantleOpens(string $fromDate, string $toDate, ?string $odcName = null)
    {
        return Dismantle::query()
            ->select(DB::raw('COALESCE(assigned_to, created_by) as created_by'), DB::raw('COUNT(*) as total'))
            ->whereIn('status', ['Pending', 'On-Progress'])
            ->where(function ($q) use ($fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$fromDate, $toDate]);
                    });
            })
            ->where(function ($q) {
                $q->whereNotNull('assigned_to')->orWhereNotNull('created_by');
            })
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->groupBy(DB::raw('COALESCE(assigned_to, created_by)'))
            ->get()
            ->keyBy('created_by');
    }

    protected function groupDismantleInputs(string $fromDate, string $toDate, ?string $odcName = null)
    {
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        return Dismantle::query()
            ->select('created_by', DB::raw('COUNT(*) as total'))
            ->whereNotNull('created_by')
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('opened_at', [$fromDate, $toDate])
                    ->orWhere(function ($q2) use ($from, $to) {
                        $q2->whereNull('opened_at')
                            ->whereBetween('created_at', [$from, $to]);
                    });
            })
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->groupBy('created_by')
            ->get()
            ->keyBy('created_by');
    }

    /**
     * Item yang dibuat dalam periode (report_date antara dari–sampai) dan masih On-Progress.
     *
     * @param  class-string  $model
     */
    protected function countOpensInRange(
        string $model,
        string $fromDate,
        string $toDate,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        return $model::query()
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('created_by', $userId))
            ->count();
    }

    /**
     * Semua item yang masih On-Progress (termasuk backlog, report_date ≤ sampai).
     *
     * @param  class-string  $model
     */
    protected function countOpensUpTo(
        string $model,
        string $toDate,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        return $model::query()
            ->whereDate('report_date', '<=', $toDate)
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('created_by', $userId))
            ->count();
    }

    /**
     * Clear dihitung dari tanggal penyelesaian (cleared_at), bukan report_date.
     * Fallback: data lama tanpa cleared_at tetap pakai report_date.
     *
     * @param  class-string  $model
     */
    protected function countClearsInRange(
        string $model,
        Carbon $from,
        Carbon $to,
        ?int $userId = null,
        ?string $odcName = null,
    ): int {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        return $model::query()
            ->where('status', ReportStatus::CLEAR)
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('report_date', [$fromDate, $toDate]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
            ->count();
    }

    /** @param  class-string  $model */
    protected function groupClears(string $model, string $fromDate, string $toDate, ?string $odcName = null)
    {
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->endOfDay();

        return $model::query()
            ->select('cleared_by', DB::raw('COUNT(*) as total'))
            ->where('status', ReportStatus::CLEAR)
            ->whereNotNull('cleared_by')
            ->where(function ($q) use ($from, $to, $fromDate, $toDate) {
                $q->whereBetween('cleared_at', [$from, $to])
                    ->orWhere(function ($q2) use ($fromDate, $toDate) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('report_date', [$fromDate, $toDate]);
                    });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('cleared_by')
            ->get()
            ->keyBy('cleared_by');
    }

    /** Item yang dibuat dalam periode (report_date antara dari–sampai) dan masih On-Progress, diatribusikan ke yang input.
     *
     * @param  class-string  $model
     */
    protected function groupOpens(string $model, string $fromDate, string $toDate, ?string $odcName = null)
    {
        return $model::query()
            ->select('created_by', DB::raw('COUNT(*) as total'))
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->whereNotNull('created_by')
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('created_by')
            ->get()
            ->keyBy('created_by');
    }

    /** Batas penilaian performa: jangan menghitung clear-like yang belum terjadi (periode masa depan). */
    protected function complaintPerformanceAsOf(string $toDate): Carbon
    {
        $endOfPeriod = Carbon::parse($toDate)->endOfDay();

        return now()->lessThan($endOfPeriod) ? now() : $endOfPeriod;
    }

    /**
     * Satu baris komplain dibaca "Clear" pada agregat performa bila:
     * status Clear, punya eskalasi tiket, atau Menunggu Konfirmasi yang sudah lewat
     * 30 menit sejak handled_at. Data lama tanpa handled_at tetap dihitung Clear.
     */
    protected function isComplaintPerformanceClear(DailyComplaint $complaint, Carbon $asOf): bool
    {
        if (ReportStatus::isClear($complaint->status) || ! empty($complaint->escalated_at)) {
            return true;
        }

        if ($complaint->status !== ReportStatus::WAITING_CONFIRMATION) {
            return false;
        }

        if (! $complaint->handled_at) {
            return true;
        }

        return $complaint->handled_at->copy()
            ->addMinutes(DailyComplaint::WAITING_CONFIRMATION_MINUTES)
            ->lessThanOrEqualTo($asOf);
    }

    /**
     * Komplain yang dibaca "Clear" pada agregat performa:
     * Clear (cleared_at), Menunggu Konfirmasi yang sudah lewat 30 menit (handled_at + 30 menit),
     * atau punya tiket eskalasi (escalated_at).
     * Data lama tanpa timestamp memakai report_date sebagai fallback.
     *
     * @return \Illuminate\Support\Collection<int, DailyComplaint>
     */
    protected function complaintClearLikeRows(Carbon $from, Carbon $to, ?string $odcName = null)
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $fromStart = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();
        $waitingWindow = [
            $fromStart->copy()->subMinutes(DailyComplaint::WAITING_CONFIRMATION_MINUTES),
            $this->complaintPerformanceAsOf($toDate)
                ->subMinutes(DailyComplaint::WAITING_CONFIRMATION_MINUTES),
        ];

        return DailyComplaint::query()
            ->select([
                'id', 'status', 'created_by', 'cleared_by', 'handled_by',
                'cleared_at', 'handled_at', 'escalated_at', 'report_date',
                'odc_name', 'shift', 'handling_minutes', 'performance_category', 'auto_cleared',
            ])
            ->where(function ($q) use ($fromStart, $toEnd, $fromDate, $toDate, $waitingWindow) {
                $q->where(function ($q1) use ($fromStart, $toEnd, $fromDate, $toDate) {
                    $q1->whereRaw('LOWER(status) = ?', [strtolower(ReportStatus::CLEAR)])
                        ->where(function ($q2) use ($fromStart, $toEnd, $fromDate, $toDate) {
                            $q2->whereBetween('cleared_at', [$fromStart, $toEnd])
                                ->orWhere(function ($q3) use ($fromDate, $toDate) {
                                    $q3->whereNull('cleared_at')
                                        ->whereBetween('report_date', [$fromDate, $toDate]);
                                });
                        });
                })
                ->orWhere(function ($q1) use ($waitingWindow, $fromDate, $toDate) {
                    $q1->whereRaw('LOWER(status) = ?', [strtolower(ReportStatus::WAITING_CONFIRMATION)])
                        ->where(function ($q2) use ($waitingWindow, $fromDate, $toDate) {
                            $q2->whereBetween('handled_at', $waitingWindow)
                                ->orWhere(function ($q3) use ($fromDate, $toDate) {
                                    $q3->whereNull('handled_at')
                                        ->whereBetween('report_date', [$fromDate, $toDate]);
                                });
                        });
                })
                ->orWhere(function ($q1) use ($fromStart, $toEnd) {
                    $q1->whereNotNull('escalated_at')
                        ->whereBetween('escalated_at', [$fromStart, $toEnd])
                        ->whereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)]);
                });
            })
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->get();
    }

    /**
     * Atribusi poin Clear: pembuat komplain + penutup (handled_by saat menunggu konfirmasi
     * atau cleared_by saat Clear). Satu komplain bisa memberi poin ke dua NOC berbeda.
     * Auto-clear (cleared_by = null) tetap masuk ke pembuat + penangani terakhir.
     *
     * @return array<int, int>
     */
    protected function complaintClearActors(DailyComplaint $complaint): array
    {
        $isClear = ReportStatus::isClear($complaint->status);
        $isWaiting = strcasecmp((string) $complaint->status, ReportStatus::WAITING_CONFIRMATION) === 0;
        $actors = [];

        if ($complaint->created_by) {
            $actors[] = (int) $complaint->created_by;
        }
        if (($isWaiting || $isClear) && $complaint->handled_by) {
            $actors[] = (int) $complaint->handled_by;
        }
        if ($isClear && $complaint->cleared_by) {
            $actors[] = (int) $complaint->cleared_by;
        }

        return array_values(array_unique($actors));
    }

    /**
     * Komplain yang masih open: bukan Clear, bukan eskalasi tiket, dan Menunggu Konfirmasi
     * yang belum lewat 30 menit sejak handled_at. Data lama tanpa handled_at tetap Clear.
     */
    protected function scopeComplaintOpen($query, string $toDate): void
    {
        $cutoff = $this->complaintPerformanceAsOf($toDate)
            ->subMinutes(DailyComplaint::WAITING_CONFIRMATION_MINUTES);

        $query->whereNull('escalated_at')
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('status')
                    ->orWhere(function ($q1) use ($cutoff) {
                        $q1->whereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::CLEAR)])
                            ->where(function ($q2) use ($cutoff) {
                                $q2->whereRaw('LOWER(status) <> ?', [strtolower(ReportStatus::WAITING_CONFIRMATION)])
                                    ->orWhere('handled_at', '>', $cutoff);
                            });
                    });
            });
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    protected function complaintOpenRowsByOdc(string $toDate, ?string $odcName = null)
    {
        $query = DailyComplaint::query()
            ->select('odc_name', DB::raw('COUNT(*) as total'))
            ->whereDate('report_date', '<=', $toDate)
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));
        $this->scopeComplaintOpen($query, $toDate);

        return $query->groupBy('odc_name')->get();
    }

    protected function countComplaintOpens(?string $fromDate, string $toDate, ?int $userId = null, ?string $odcName = null): int
    {
        $query = DailyComplaint::query()
            ->when(
                $fromDate,
                fn ($q) => $q->whereBetween('report_date', [$fromDate, $toDate]),
                fn ($q) => $q->whereDate('report_date', '<=', $toDate),
            )
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->when($userId, fn ($q) => $q->where('created_by', $userId));
        $this->scopeComplaintOpen($query, $toDate);

        return $query->count();
    }

    /** @return \Illuminate\Support\Collection<int|string, object> */
    protected function groupComplaintClears(Carbon $from, Carbon $to, ?string $odcName = null)
    {
        $counts = [];
        foreach ($this->complaintClearLikeRows($from, $to, $odcName) as $row) {
            foreach ($this->complaintClearActors($row) as $actor) {
                $counts[$actor] = ($counts[$actor] ?? 0) + 1;
            }
        }

        return collect($counts)->map(fn (int $total) => (object) ['total' => $total]);
    }

    protected function groupComplaintOpens(string $fromDate, string $toDate, ?string $odcName = null)
    {
        $query = DailyComplaint::query()
            ->select('created_by', DB::raw('COUNT(*) as total'))
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->whereNotNull('created_by')
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName));
        $this->scopeComplaintOpen($query, $toDate);

        return $query->groupBy('created_by')->get()->keyBy('created_by');
    }

    /** @param  class-string  $model */
    protected function groupInputs(string $model, string $fromDate, string $toDate, ?string $odcName = null)
    {
        return $model::query()
            ->select('created_by', DB::raw('COUNT(*) as total'))
            ->whereBetween('report_date', [$fromDate, $toDate])
            ->whereNotNull('created_by')
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('created_by')
            ->get()
            ->keyBy('created_by');
    }

    /**
     * @param  array<string, int>  $summary
     * @param  array<int, array<string, mixed>>  $nocPerformance
     * @return array<int, array<string, mixed>>
     */
    protected function categoryKpis(array $summary, array $nocPerformance): array
    {
        $top = function (string $clearField, ?string $openField = null) use ($nocPerformance): ?array {
            $combined = fn (array $row): int => (int) ($row[$clearField] ?? 0)
                + ($openField !== null ? (int) ($row[$openField] ?? 0) : 0);
            $best = collect($nocPerformance)->sortByDesc($combined)->first();
            if (! $best || $combined($best) <= 0) {
                return null;
            }

            return [
                'user_id' => (int) $best['user_id'],
                'name' => (string) $best['name'],
                'count' => $combined($best),
            ];
        };

        return [
            [
                'key' => 'complaints',
                'label' => 'Komplain',
                'value' => (int) $summary['complaints'],
                'open' => (int) ($summary['complaints_open_all'] ?? 0),
                'clear' => (int) $summary['complaints_clear'],
                'split_status' => true,
                'color' => 'danger',
                'icon' => 'ticket',
                'top' => $top('complaints_clear', 'complaints_open'),
            ],
            [
                'key' => 'activations',
                'label' => 'Aktivasi',
                'value' => (int) $summary['activations'],
                'open' => (int) ($summary['activations_open_all'] ?? 0),
                'clear' => (int) $summary['activations_clear'],
                'split_status' => true,
                'color' => 'success',
                'icon' => 'activation',
                'top' => $top('activations_clear', 'activations_open'),
            ],
            [
                'key' => 'tickets',
                'label' => 'Ticket',
                'value' => (int) ($summary['tickets'] ?? 0),
                'open' => (int) ($summary['tickets_open_all'] ?? 0),
                'clear' => (int) ($summary['tickets_clear'] ?? 0),
                'split_status' => true,
                'color' => 'info',
                'icon' => 'ticket',
                'top' => $top('tickets_clear', 'tickets_open'),
            ],
            [
                'key' => 'dismantles',
                'label' => 'Dismantle',
                'value' => (int) $summary['dismantles'],
                'open' => (int) ($summary['dismantles_open_all'] ?? 0),
                'clear' => (int) ($summary['dismantles_clear'] ?? 0),
                'split_status' => true,
                'color' => 'warning',
                'icon' => 'dismantle',
                'top' => $top('dismantles_clear', 'dismantles_open'),
            ],
            [
                'key' => 'cctv',
                'label' => 'CCTV',
                'value' => (int) $summary['cctv'],
                'open' => (int) ($summary['cctv_open_all'] ?? 0),
                'clear' => (int) ($summary['cctv_clear'] ?? 0),
                'split_status' => true,
                'color' => 'primary',
                'icon' => 'cctv',
                'top' => $top('cctv_clear', 'cctv_open'),
            ],
            [
                'key' => 'noc_updates',
                'label' => 'Update NOC',
                'value' => (int) ($summary['noc_updates'] ?? 0),
                'open' => (int) ($summary['noc_updates_open_all'] ?? 0),
                'clear' => (int) ($summary['noc_updates_clear'] ?? 0),
                'split_status' => true,
                'color' => 'info',
                'icon' => 'noc',
                'top' => $top('noc_updates_clear', 'noc_updates_open'),
            ],
            [
                'key' => 'gamas',
                'label' => 'Gamas',
                'value' => (int) ($summary['gamas'] ?? 0),
                'open' => (int) ($summary['gamas_open_all'] ?? 0),
                'clear' => (int) ($summary['gamas_clear'] ?? 0),
                'split_status' => true,
                'color' => 'danger',
                'icon' => 'gamas',
                'top' => $top('gamas_clear', 'gamas_open'),
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $nocPerformance
     * @return array<int, array<string, mixed>>
     */
    protected function specialistBadges(array $nocPerformance): array
    {
        $pick = function (string $clearField, string $openField, string $title, string $emoji, string $color) use ($nocPerformance): ?array {
            $combined = fn (array $row): int => (int) ($row[$clearField] ?? 0) + (int) ($row[$openField] ?? 0);
            $best = collect($nocPerformance)->sortByDesc($combined)->first();
            if (! $best || $combined($best) <= 0) {
                return null;
            }

            return [
                'key' => $clearField,
                'title' => $title,
                'emoji' => $emoji,
                'color' => $color,
                'name' => (string) $best['name'],
                'count' => $combined($best),
                'unit' => str_contains($clearField, 'activation') ? 'Aktivasi'
                    : (str_contains($clearField, 'complaint') ? 'Komplain'
                    : (str_contains($clearField, 'ticket') ? 'Ticket'
                    : (str_contains($clearField, 'gamas') ? 'Gamas'
                    : (str_contains($clearField, 'cctv') ? 'CCTV' : 'Dismantle')))),
            ];
        };

        return array_values(array_filter([
            $pick('complaints_clear', 'complaints_open', 'King of Komplain', '👑', 'danger'),
            $pick('activations_clear', 'activations_open', 'Aktivator Terbaik', '⚡', 'success'),
            $pick('tickets_clear', 'tickets_open', 'Ticket Master', '📦', 'info'),
            $pick('gamas_clear', 'gamas_open', 'Gamas Hero', '🚨', 'danger'),
            $pick('cctv_clear', 'cctv_open', 'CCTV Expert', '📹', 'primary'),
            $pick('dismantles_clear', 'dismantles_open', 'Dismantle Hero', '🛠', 'warning'),
        ]));
    }

    /**
     * @param  array<string, int>  $summary
     * @param  array<int, array<string, mixed>>  $nocPerformance
     * @return array<string, mixed>
     */
    protected function buildCharts(
        array $summary,
        array $nocPerformance,
        array $odcStats = [],
    ): array {
        $rows = $nocPerformance;

        $names = array_map(fn ($row) => (string) $row['name'], $rows);

        $stackedByNoc = [
            'categories' => $names,
            'series' => [
                [
                    'name' => 'Komplain',
                    'data' => array_map(fn ($row) => (int) $row['complaints_clear'] + (int) ($row['complaints_open'] ?? 0), $rows),
                    'color' => '#EF4444',
                ],
                [
                    'name' => 'Aktivasi',
                    'data' => array_map(fn ($row) => (int) $row['activations_clear'] + (int) ($row['activations_open'] ?? 0), $rows),
                    'color' => '#22C55E',
                ],
                [
                    'name' => 'Ticket',
                    'data' => array_map(fn ($row) => (int) $row['tickets_clear'] + (int) ($row['tickets_open'] ?? 0), $rows),
                    'color' => '#3498DB',
                ],
                [
                    'name' => 'Dismantle',
                    'data' => array_map(fn ($row) => (int) $row['dismantles_clear'] + (int) ($row['dismantles_open'] ?? 0), $rows),
                    'color' => '#E67E22',
                ],
                [
                    'name' => 'CCTV',
                    'data' => array_map(fn ($row) => (int) ($row['cctv_clear'] ?? $row['cctv'] ?? 0) + (int) ($row['cctv_open'] ?? 0), $rows),
                    'color' => '#9B59B6',
                ],
                [
                    'name' => 'Gamas',
                    'data' => array_map(fn ($row) => (int) ($row['gamas_clear'] ?? 0) + (int) ($row['gamas_open'] ?? 0), $rows),
                    'color' => '#F43F5E',
                ],
            ],
        ];

        $odcRows = array_slice($odcStats, 0, 20);
        $odcNames = array_map(fn ($row) => (string) $row['odc_name'], $odcRows);
        $stackedByOdc = [
            'categories' => $odcNames,
            'series' => [
                [
                    'name' => 'Komplain',
                    'data' => array_map(fn ($row) => (int) $row['complaints_clear'], $odcRows),
                    'color' => '#EF4444',
                ],
                [
                    'name' => 'Aktivasi',
                    'data' => array_map(fn ($row) => (int) ($row['activations_clear'] ?? 0), $odcRows),
                    'color' => '#22C55E',
                ],
                [
                    'name' => 'Ticket',
                    'data' => array_map(fn ($row) => (int) $row['tickets_clear'], $odcRows),
                    'color' => '#3498DB',
                ],
                [
                    'name' => 'Dismantle',
                    'data' => array_map(fn ($row) => (int) $row['dismantles_clear'], $odcRows),
                    'color' => '#E67E22',
                ],
                [
                    'name' => 'CCTV',
                    'data' => array_map(fn ($row) => (int) ($row['cctv_clear'] ?? 0), $odcRows),
                    'color' => '#9B59B6',
                ],
            ],
        ];

        // Legacy alias for older clients
        $clearByNoc = [
            'categories' => $names,
            'series' => [[
                'name' => 'Total (Clear + On-Progress)',
                'data' => array_map(fn ($row) => (int) $row['total'], $rows),
                'color' => '#22C55E',
            ]],
        ];

        $clearByType = [
            'categories' => ['Komplain', 'Aktivasi', 'Ticket', 'Dismantle', 'CCTV', 'Gamas'],
            'series' => [[
                'name' => 'Clear + On-Progress',
                'data' => [
                    (int) $summary['complaints_clear'] + (int) ($summary['complaints_open'] ?? 0),
                    (int) $summary['activations_clear'] + (int) ($summary['activations_open'] ?? 0),
                    (int) ($summary['tickets_clear'] ?? 0) + (int) ($summary['tickets_open'] ?? 0),
                    (int) $summary['dismantles_clear'] + (int) ($summary['dismantles_open'] ?? 0),
                    (int) ($summary['cctv_clear'] ?? 0) + (int) ($summary['cctv_open'] ?? 0),
                    (int) ($summary['gamas_clear'] ?? 0) + (int) ($summary['gamas_open'] ?? 0),
                ],
                'color' => '#4F46E5',
            ]],
            'colors' => ['#EF4444', '#22C55E', '#3498DB', '#E67E22', '#9B59B6', '#F43F5E'],
        ];

        $contribution = [
            'categories' => $names,
            'series' => [[
                'name' => 'Kontribusi',
                'data' => array_map(fn ($row) => (float) ($row['contribution_pct'] ?? 0), $rows),
            ]],
            'colors' => ['#3498DB', '#22C55E', '#F59E0B', '#EF4444', '#9B59B6', '#14B8A6', '#E67E22'],
        ];

        return [
            'clear_by_noc' => $clearByNoc,
            'stacked_by_noc' => $stackedByNoc,
            'stacked_by_odc' => $stackedByOdc,
            'clear_by_type' => $clearByType,
            'contribution' => $contribution,
        ];
    }

    /**
     * Heatmap produktivitas 7 hari terakhir (Sen–Min) per NOC.
     *
     * @return array{days: list<string>, rows: list<array{user_id: int, name: string, values: list<int>}>}
     */
    protected function weeklyHeatmap(Carbon $to, ?int $userId, ?string $odcName = null): array
    {
        $weekEnd = $to->copy()->endOfDay();
        $weekStart = $to->copy()->subDays(6)->startOfDay();
        $days = [];
        $dayKeys = [];

        $cursor = $weekStart->copy();
        while ($cursor->lte($weekEnd)) {
            $dayKeys[] = $cursor->toDateString();
            $days[] = $cursor->translatedFormat('D');
            $cursor->addDay();
        }

        $totals = [];

        $models = $odcName
            ? [DailyComplaint::class, DailyNocUpdate::class]
            : [DailyActivation::class, DailyComplaint::class, DailyCctvSetup::class, DailyNocUpdate::class];

        foreach ($models as $model) {
            $rows = $model::query()
                ->select(
                    'cleared_by',
                    DB::raw('DATE(COALESCE(cleared_at, report_date)) as clear_date'),
                    DB::raw('COUNT(*) as total'),
                )
                ->where('status', ReportStatus::CLEAR)
                ->whereNotNull('cleared_by')
                ->where(function ($q) use ($weekStart, $weekEnd) {
                    $q->whereBetween('cleared_at', [$weekStart, $weekEnd])
                        ->orWhere(function ($q2) use ($weekStart, $weekEnd) {
                            $q2->whereNull('cleared_at')
                                ->whereBetween('report_date', [$weekStart->toDateString(), $weekEnd->toDateString()]);
                        });
                })
                ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
                ->when($odcName && in_array($model, [DailyComplaint::class, DailyNocUpdate::class], true), fn ($q) => $q->where('odc_name', $odcName))
                ->groupBy('cleared_by', DB::raw('DATE(COALESCE(cleared_at, report_date))'))
                ->get();

            foreach ($rows as $row) {
                if (! $row->clear_date) {
                    continue;
                }
                $uid = (int) $row->cleared_by;
                $date = Carbon::parse($row->clear_date)->toDateString();
                $totals[$uid][$date] = ($totals[$uid][$date] ?? 0) + (int) $row->total;
            }
        }

        $dismantleHeatRows = Dismantle::query()
            ->select(
                'cleared_by',
                DB::raw('DATE(COALESCE(cleared_at, closed_at, completed_at)) as clear_date'),
                DB::raw('COUNT(*) as total'),
            )
            ->where('status', 'Clear')
            ->whereNotNull('cleared_by')
            ->where(function ($q) use ($weekStart, $weekEnd) {
                $q->whereBetween('cleared_at', [$weekStart, $weekEnd])
                    ->orWhere(function ($q2) use ($weekStart, $weekEnd) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('closed_at', [$weekStart->toDateString(), $weekEnd->toDateString()]);
                    })
                    ->orWhere(function ($q2) use ($weekStart, $weekEnd) {
                        $q2->whereNull('cleared_at')
                            ->whereNull('closed_at')
                            ->whereBetween('completed_at', [$weekStart, $weekEnd]);
                    });
            })
            ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
            ->when($odcName, fn ($q) => $this->scopeDismantleByOdc($q, $odcName))
            ->groupBy('cleared_by', DB::raw('DATE(COALESCE(cleared_at, closed_at, completed_at))'))
            ->get();

        foreach ($dismantleHeatRows as $row) {
            if (! $row->clear_date || ! $row->cleared_by) {
                continue;
            }
            $uid = (int) $row->cleared_by;
            $date = Carbon::parse($row->clear_date)->toDateString();
            $totals[$uid][$date] = ($totals[$uid][$date] ?? 0) + (int) $row->total;
        }

        $ticketRows = ReportTicket::query()
            ->select('cleared_by', DB::raw('DATE(COALESCE(cleared_at, closed_at)) as clear_date'), DB::raw('COUNT(*) as total'))
            ->whereNotNull('cleared_by')
            ->whereIn('status', ['Clear', 'Closed'])
            ->where(function ($q) use ($weekStart, $weekEnd) {
                $q->whereBetween('cleared_at', [$weekStart, $weekEnd])
                    ->orWhere(function ($q2) use ($weekStart, $weekEnd) {
                        $q2->whereNull('cleared_at')
                            ->whereBetween('closed_at', [$weekStart->toDateString(), $weekEnd->toDateString()]);
                    });
            })
            ->when($userId, fn ($q) => $q->where('cleared_by', $userId))
            ->when($odcName, fn ($q) => $q->where('odc_name', $odcName))
            ->groupBy('cleared_by', DB::raw('DATE(COALESCE(cleared_at, closed_at))'))
            ->get();

        foreach ($ticketRows as $row) {
            if (! $row->clear_date) {
                continue;
            }
            $uid = (int) $row->cleared_by;
            $date = Carbon::parse($row->clear_date)->toDateString();
            $totals[$uid][$date] = ($totals[$uid][$date] ?? 0) + (int) $row->total;
        }

        $users = User::query()->whereIn('id', array_keys($totals))->get(['id', 'name'])->keyBy('id');

        $heatmapRows = collect($totals)
            ->map(function (array $byDate, $uid) use ($users, $dayKeys) {
                $values = array_map(fn ($d) => (int) ($byDate[$d] ?? 0), $dayKeys);

                return [
                    'user_id' => (int) $uid,
                    'name' => $users->get($uid)?->name ?? 'User #'.$uid,
                    'values' => $values,
                    'total' => array_sum($values),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->map(fn ($row) => [
                'user_id' => $row['user_id'],
                'name' => $row['name'],
                'values' => $row['values'],
            ])
            ->all();

        return [
            'days' => $days,
            'rows' => $heatmapRows,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    protected function recentActivities(): array
    {
        return ActivityLog::latest()
            ->limit(10)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'message' => ($log->user_name ? $log->user_name.': ' : '').$log->action,
                'time' => $log->created_at?->diffForHumans() ?? '—',
                'severity' => match ($log->type) {
                    'login', 'backup' => 'success',
                    default => 'info',
                },
            ])
            ->all();
    }
}
