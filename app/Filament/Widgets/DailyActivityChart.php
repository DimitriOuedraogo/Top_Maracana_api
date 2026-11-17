<?php

namespace App\Filament\Widgets;

use App\Models\SmsLog;
use App\Models\User;
use Carbon\CarbonPeriod;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

/** Inscriptions et SMS par jour sur les 30 derniers jours */
class DailyActivityChart extends ChartWidget
{
    protected static ?int $sort = 3;

    protected ?string $heading = 'Inscriptions et SMS (30 jours)';

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    protected function getData(): array
    {
        $from = today()->subDays(29);
        $days = collect(CarbonPeriod::create($from, today()))->map->toDateString();

        $perDay = fn ($query) => $query->where('created_at', '>=', $from)
            ->select(DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as total'))
            ->groupBy('day')
            ->pluck('total', 'day');

        $signups = $perDay(User::where('role', '!=', 'admin'));
        $sms = $perDay(SmsLog::query());

        return [
            'datasets' => [
                ['label' => 'Inscriptions', 'data' => $days->map(fn ($d) => (int) ($signups[$d] ?? 0))->all(), 'borderColor' => '#16a34a', 'backgroundColor' => '#16a34a'],
                ['label' => 'SMS', 'data' => $days->map(fn ($d) => (int) ($sms[$d] ?? 0))->all(), 'borderColor' => '#f59e0b', 'backgroundColor' => '#f59e0b'],
            ],
            'labels' => $days->map(fn ($d) => substr($d, 8, 2) . '/' . substr($d, 5, 2))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
