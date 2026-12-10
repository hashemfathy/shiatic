<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Services\FinancialService;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListExpenses extends ListRecords
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('generateDailyPayroll')
                ->label('⚡ تجهيز مرتبات المختصين اليومية')
                ->icon('heroicon-o-calculator')
                ->color('info')
                ->form([
                    DatePicker::make('date')
                        ->label('تاريخ اليوم المراد حساب وتجهيز مرتباته')
                        ->default(now()->toDateString())
                        ->required(),
                ])
                ->action(function (array $data) {
                    $result = FinancialService::generateDailyPayroll($data['date']);
                    if ($result['processed_count'] > 0) {
                        Notification::make()
                            ->title("تم تجهيز مرتبات يوم {$result['date']} بنجاح")
                            ->body("عدد المختصين المستحقين: {$result['processed_count']} | إجمالي المرتبات المجهزة: {$result['total_salaries']} EGP")
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title("لا توجد جلسات مسجلة بتاريخ {$result['date']}")
                            ->body("لم يتم العثور على جلسات للمختصين في هذا التاريخ ({$result['date']}) لحساب مرتباتهم.")
                            ->warning()
                            ->send();
                    }
                }),
            Actions\CreateAction::make()
                ->label('إضافة مصروف نثريات يدوي'),
        ];
    }
}
