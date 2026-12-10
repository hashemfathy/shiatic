<?php

namespace App\Filament\Widgets;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Transaction;
use App\Services\FinancialService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class SpecialistsFinancialTableWidget extends BaseWidget
{
    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = '👨‍⚕️ أرصدة وحسابات كل مختص على حدة (الأرباح، المدفوع، والرصيد المتبقي)';

    public static function canView(): bool
    {
        return auth()->user()?->type === 'admin';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Employee::query())
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('اسم المختص')
                    ->searchable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('category')
                    ->label('التصنيف')
                    ->badge()
                    ->color('primary')
                    ->placeholder('غير مصنف'),

                Tables\Columns\TextColumn::make('rates')
                    ->label('النسب (مختص / مشرف)')
                    ->state(fn (Employee $record) => $record->getEffectiveSpecialistPercentage() . '% / ' . $record->getEffectiveSupervisorPercentage() . '%')
                    ->badge()
                    ->color('info'),

                Tables\Columns\TextColumn::make('wallet_number')
                    ->label('رقم المحفظة')
                    ->placeholder('غير مسجل')
                    ->copyable()
                    ->badge()
                    ->color('gray'),

                Tables\Columns\TextColumn::make('today_earnings')
                    ->label('مرتب اليوم المستحق')
                    ->state(function (Employee $record) {
                        $today = now()->toDateString();
                        $calc = FinancialService::calculateEmployeeEarnings($record, $today, $today);
                        return number_format($calc['total_earnings'], 2) . ' EGP';
                    })
                    ->badge()
                    ->color('success'),

                Tables\Columns\TextColumn::make('total_earnings')
                    ->label('إجمالي الأرباح الكلية')
                    ->state(function (Employee $record) {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        return number_format($calc['total_earnings'], 2) . ' EGP';
                    })
                    ->description(function (Employee $record) {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        return "جلسات: {$calc['specialist_sessions_count']} | إشراف: {$calc['supervisor_sessions_count']}";
                    }),

                Tables\Columns\TextColumn::make('paid_amount')
                    ->label('إجمالي المدفوع له')
                    ->state(function (Employee $record) {
                        $paid = (float) $record->transactions()
                            ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                            ->sum('value');
                        return number_format($paid, 2) . ' EGP';
                    })
                    ->color('info'),

                Tables\Columns\TextColumn::make('remaining_balance')
                    ->label('الرصيد المتبقي له (جاهز للدفع)')
                    ->state(function (Employee $record) {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        $paid = (float) $record->transactions()
                            ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                            ->sum('value');
                        $rem = max(0, round($calc['total_earnings'] - $paid, 2));
                        return number_format($rem, 2) . ' EGP';
                    })
                    ->badge()
                    ->color(fn (string $state) => str_starts_with($state, '0.00') ? 'gray' : 'warning'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('prepareTodayPayroll')
                    ->label('⚡ تجهيز مرتبات اليوم (11:59 PM)')
                    ->icon('heroicon-o-calculator')
                    ->color('primary')
                    ->form([
                        DatePicker::make('date')
                            ->label('تاريخ اليوم')
                            ->default(now()->toDateString())
                            ->required(),
                    ])
                    ->action(function (array $data) {
                        $res = FinancialService::generateDailyPayroll($data['date']);
                        if ($res['processed_count'] > 0) {
                            Notification::make()
                                ->title("تم تجهيز مرتبات يوم {$res['date']} بنجاح")
                                ->body("عدد المختصين: {$res['processed_count']} | إجمالي المبالغ المجهزة للدفع: {$res['total_salaries']} EGP")
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title("لا توجد جلسات مسجلة بتاريخ {$res['date']}")
                                ->body("لم يتم العثور على جلسات للمختصين في هذا التاريخ ({$res['date']}) لحساب مرتباتهم.")
                                ->warning()
                                ->send();
                        }
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('paySpecialistBalance')
                    ->label('💸 دفع المستحق')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->button()
                    ->visible(function (Employee $record) {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        $paid = (float) $record->transactions()
                            ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                            ->sum('value');
                        return round($calc['total_earnings'] - $paid, 2) > 0;
                    })
                    ->fillForm(function (Employee $record) {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        $paid = (float) $record->transactions()
                            ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                            ->sum('value');
                        $rem = max(0, round($calc['total_earnings'] - $paid, 2));

                        return [
                            'amount' => $rem,
                            'wallet_number' => $record->wallet_number,
                            'payment_method' => 'kashier',
                            'description' => 'سداد مستحقات ومرتب المختص: ' . $record->name,
                        ];
                    })
                    ->form([
                        TextInput::make('amount')
                            ->label('المبلغ المراد دفعه (EGP)')
                            ->numeric()
                            ->required()
                            ->prefix('EGP'),
                        Select::make('payment_method')
                            ->label('طريقة الدفع')
                            ->options([
                                'kashier' => '💳 تحويل محفظة / كاشير (Kashier)',
                                'cash' => '💵 دفع كاش (Cash)',
                            ])
                            ->default('kashier')
                            ->required(),
                        TextInput::make('wallet_number')
                            ->label('رقم المحفظة المحول إليها'),
                        TextInput::make('reference_number')
                            ->label('رقم مرجع التحويل (اختياري)'),
                        TextInput::make('description')
                            ->label('البيان')
                            ->required(),
                    ])
                    ->action(function (Employee $record, array $data) {
                        $amountToPay = (float) $data['amount'];

                        // Check if there are pending transactions for this specialist to mark as paid first
                        $pendingTxs = Transaction::where('employee_id', $record->id)
                            ->where('status', 'pending')
                            ->orderBy('transaction_date', 'asc')
                            ->get();

                        $remainingToCover = $amountToPay;

                        foreach ($pendingTxs as $tx) {
                            if ($remainingToCover <= 0) break;

                            if ($remainingToCover >= (float) $tx->value) {
                                $remainingToCover -= (float) $tx->value;
                                $tx->update([
                                    'status' => 'paid',
                                    'payment_method' => $data['payment_method'],
                                    'wallet_number' => $data['wallet_number'] ?? $record->wallet_number,
                                    'reference_number' => $data['reference_number'] ?? null,
                                    'paid_at' => now(),
                                ]);
                                if ($tx->expense) {
                                    $tx->expense->update([
                                        'status' => 'paid',
                                        'payment_method' => $data['payment_method'],
                                    ]);
                                }
                            }
                        }

                        // If there is still an amount paid not covered by existing pending records, create a paid transaction & expense
                        if ($remainingToCover > 0.01) {
                            $expense = Expense::create([
                                'description' => $data['description'],
                                'category' => 'مرتبات',
                                'value' => round($remainingToCover, 2),
                                'payment_method' => $data['payment_method'],
                                'is_automated' => true,
                                'employee_id' => $record->id,
                                'expense_date' => now()->toDateString(),
                                'status' => 'paid',
                            ]);

                            Transaction::create([
                                'description' => $data['description'],
                                'type' => 'salary_payout',
                                'direction' => 'out',
                                'value' => round($remainingToCover, 2),
                                'payment_method' => $data['payment_method'],
                                'status' => 'paid',
                                'wallet_number' => $data['wallet_number'] ?? $record->wallet_number,
                                'reference_number' => $data['reference_number'] ?? null,
                                'transaction_date' => now()->toDateString(),
                                'employee_id' => $record->id,
                                'expense_id' => $expense->id,
                                'paid_at' => now(),
                            ]);
                        }

                        Notification::make()
                            ->title("تم تسجيل دفع {$amountToPay} ج.م للمختص {$record->name} بنجاح")
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('viewProfile')
                    ->label('كشف حساب')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->url(fn (Employee $record) => route('filament.admin.resources.employees.view', $record->id)),
            ]);
    }
}

