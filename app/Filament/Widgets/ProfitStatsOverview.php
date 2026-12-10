<?php

namespace App\Filament\Widgets;

use App\Services\FinancialService;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProfitStatsOverview extends BaseWidget
{
    protected static ?int $sort = 3;

    protected function getHeading(): ?string
    {
        return '🏦 الأرصدة الحالية وصافي الربح للسيستم بالكامل';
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
            Stat::make('صافي ربح اليوم (بعد النثريات والمرتبات)', number_format($today['net_profit'], 2) . ' EGP')
                ->description("صافي ربح الشهر: " . number_format($month['net_profit'], 2) . " EGP")
                ->descriptionIcon('heroicon-m-sparkles')
                ->color($today['net_profit'] >= 0 ? 'success' : 'danger'),

            Stat::make('صافي ربح السيستم الكلي', number_format($allTime['net_profit'], 2) . ' EGP')
                ->description("الدخل الكلي: " . number_format($allTime['total_income'], 2) . " - المصروفات: " . number_format($allTime['total_expenses'], 2))
                ->descriptionIcon('heroicon-m-trophy')
                ->color($allTime['net_profit'] >= 0 ? 'success' : 'danger'),

            Stat::make('الرصيد الفعلي المتاح للسيستم (الخزينة + كاشير)', number_format($allTime['total_available_balance'], 2) . ' EGP')
                ->description("💳 رصيد كاشير: " . number_format($allTime['kashier_balance'], 2) . " | 💵 رصيد كاش: " . number_format($allTime['cash_balance'], 2))
                ->descriptionIcon('heroicon-m-building-library')
                ->color('info'),
        ];
    }
}
