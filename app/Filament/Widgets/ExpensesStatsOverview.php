<?php

namespace App\Filament\Widgets;

use App\Services\FinancialService;
use Carbon\Carbon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ExpensesStatsOverview extends BaseWidget
{
    protected static ?int $sort = 2;

    protected function getHeading(): ?string
    {
        return '📉 إحصائيات المصروفات (نثريات يدوية + مرتبات المختصين اليومية)';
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
            Stat::make('مصروفات اليوم (نثريات + مرتبات)', number_format($today['total_expenses'], 2) . ' EGP')
                ->description("✍️ نثريات: " . number_format($today['manual_expenses'], 2) . " | 👨‍⚕️ مرتبات اليوم: " . number_format($today['total_salaries'], 2))
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->color('danger'),

            Stat::make('مصروفات الشهر الحالي', number_format($month['total_expenses'], 2) . ' EGP')
                ->description("✍️ نثريات: " . number_format($month['manual_expenses'], 2) . " | 👨‍⚕️ مرتبات الشهر: " . number_format($month['total_salaries'], 2))
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('warning'),

            Stat::make('مرتبات جاهزة للدفع (بانتظار الأدمن)', number_format($allTime['pending_salaries'], 2) . ' EGP')
                ->description("✅ مرتبات تم دفعها: " . number_format($allTime['paid_salaries'], 2) . " EGP")
                ->descriptionIcon('heroicon-m-clock')
                ->color($allTime['pending_salaries'] > 0 ? 'warning' : 'success'),
        ];
    }
}
