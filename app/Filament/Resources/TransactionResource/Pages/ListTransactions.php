<?php

namespace App\Filament\Resources\TransactionResource\Pages;

use App\Filament\Resources\TransactionResource;
use App\Services\FinancialService;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListTransactions extends ListRecords
{
    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('prepareDailyPayroll')
                ->label('⚡ تجهيز مرتبات المختصين لليوم')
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
                            ->body("تم تجهيز {$result['processed_count']} معاملة مرتب بإجمالي {$result['total_salaries']} EGP جاهزة للدفع.")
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
                ->label('إضافة معاملة مالية جديدة'),
        ];
    }
}
