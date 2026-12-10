<?php

namespace App\Filament\Widgets;

use App\Services\FinancialService;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class IncomeStatsOverview extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getHeading(): ?string
    {
        return '💰 إحصائيات الدخل (كاشير + كاش) بناءً على السعر النهائي للجلسات';
    }

    protected function getStats(): array
    {
        if (auth()->user()?->type !== 'admin') {
            return [];
        }

        $todayStr = Carbon::today()->toDateString();
        $monthStart = Carbon::now()->startOfMonth()->toDateString();
        $monthEnd = Carbon::now()->endOfMonth()->toDateString();

        $today = FinancialService::getSystemFinancialSummary($todayStr, $todayStr);
        $month = FinancialService::getSystemFinancialSummary($monthStart, $monthEnd);
        $allTime = FinancialService::getSystemFinancialSummary();

        return [
            Stat::make('إجمالي دخل اليوم (السعر النهائي)', number_format($today['total_income'], 2) . ' EGP')
                ->description("💳 كاشير: " . number_format($today['kashier_income'], 2) . " | 💵 كاش: " . number_format($today['cash_income'], 2))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),

            Stat::make('إجمالي دخل الشهر الحالي', number_format($month['total_income'], 2) . ' EGP')
                ->description("💳 كاشير: " . number_format($month['kashier_income'], 2) . " | 💵 كاش: " . number_format($month['cash_income'], 2))
                ->descriptionIcon('heroicon-m-calendar-days')
                ->color('info'),

            Stat::make('إجمالي دخل السيستم الكلي', number_format($allTime['total_income'], 2) . ' EGP')
                ->description("💳 كاشير: " . number_format($allTime['kashier_income'], 2) . " | 💵 كاش: " . number_format($allTime['cash_income'], 2))
                ->descriptionIcon('heroicon-m-chart-bar')
                ->color('primary'),
        ];
    }
}
