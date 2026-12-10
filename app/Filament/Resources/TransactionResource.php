<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TransactionResource\Pages;
use App\Models\Employee;
use App\Models\Transaction;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static ?string $navigationLabel = 'المعاملات والتحويلات المالية';
    protected static ?string $modelLabel = 'معاملة مالية';
    protected static ?string $pluralModelLabel = 'المعاملات والتحويلات المالية';

    public static function canViewAny(): bool
    {
        return auth()->user()?->type == 'admin' ?? false;
    }

    public static function canView($record): bool
    {
        return auth()->user()?->type == 'admin' ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->type == 'admin' ?? false;
    }

    public static function canEdit($record): bool
    {
        return auth()->user()?->type == 'admin' ?? false;
    }

    public static function canDelete($record): bool
    {
        return auth()->user()?->type == 'admin' ?? false;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('تفاصيل المعاملة المالية / التحويل')
                    ->schema([
                        Forms\Components\Select::make('type')
                            ->label('نوع المعاملة')
                            ->options([
                                'salary_payout' => '👨‍⚕️ مرتب يومي لمختص (تحويل للمحفظة)',
                                'bonus' => '🎁 مكافأة لمختص',
                                'deduction' => '⚠️ خصم على مختص',
                                'other' => '📋 معاملة مالية أخرى',
                            ])
                            ->default('salary_payout')
                            ->required(),

                        Forms\Components\Select::make('employee_id')
                            ->label('المختص')
                            ->relationship(name: 'employee', titleAttribute: 'name')
                            ->searchable()
                            ->preload()
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set) {
                                if ($state) {
                                    $emp = Employee::find($state);
                                    if ($emp && $emp->wallet_number) {
                                        $set('wallet_number', $emp->wallet_number);
                                    }
                                }
                            })
                            ->required(),

                        Forms\Components\TextInput::make('wallet_number')
                            ->label('رقم محفظة المختص (للتحويل)')
                            ->placeholder('010xxxxxxxx'),

                        Forms\Components\TextInput::make('value')
                            ->label('المبلغ (EGP)')
                            ->required()
                            ->numeric()
                            ->prefix('EGP'),

                        Forms\Components\Select::make('payment_method')
                            ->label('قناة الدفع / التحويل')
                            ->options([
                                'kashier' => '💳 كاشير / محفظة إلكترونية (Kashier)',
                                'cash' => '💵 كاش (Cash)',
                            ])
                            ->default('kashier')
                            ->required(),

                        Forms\Components\Select::make('status')
                            ->label('حالة الدفع')
                            ->options([
                                'pending' => '⏳ جاهز للدفع (بانتظار أكشن الأدمن)',
                                'paid' => '✅ تم الدفع والتحويل',
                            ])
                            ->default('pending')
                            ->required(),

                        Forms\Components\DatePicker::make('transaction_date')
                            ->label('تاريخ المعاملة')
                            ->default(now()->toDateString())
                            ->required(),

                        Forms\Components\TextInput::make('reference_number')
                            ->label('رقم مرجع التحويل (اختياري)'),

                        Forms\Components\TextInput::make('description')
                            ->label('البيان / تفاصيل الاحتساب')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('transaction_date')
                    ->label('التاريخ')
                    ->date('Y-m-d')
                    ->placeholder(fn (Transaction $record) => $record->created_at?->format('Y-m-d'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('employee.name')
                    ->label('المختص')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('employee.category')
                    ->label('التصنيف')
                    ->badge()
                    ->color('primary')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('wallet_number')
                    ->label('رقم المحفظة')
                    ->state(fn (Transaction $record) => $record->wallet_number ?: ($record->employee?->wallet_number ?: 'غير مسجل'))
                    ->copyable()
                    ->copyMessage('تم نسخ رقم المحفظة!')
                    ->badge()
                    ->color('gray')
                    ->searchable(),
                Tables\Columns\TextColumn::make('description')
                    ->label('البيان وتفاصيل الجلسات')
                    ->wrap()
                    ->searchable(),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('طريقة التحويل')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'kashier' ? '💳 محفظة / كاشير' : '💵 كاش')
                    ->color(fn (?string $state) => $state === 'kashier' ? 'info' : 'success'),
                Tables\Columns\TextColumn::make('status')
                    ->label('حالة الدفع')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'pending' ? '⏳ جاهز للدفع' : '✅ تم الدفع')
                    ->color(fn (?string $state) => $state === 'pending' ? 'warning' : 'success')
                    ->sortable(),
                Tables\Columns\TextColumn::make('value')
                    ->label('المبلغ المستحق')
                    ->money('EGP')
                    ->sortable()
                    ->summarize(Sum::make()->label('إجمالي المعاملات')),
                Tables\Columns\TextColumn::make('paid_at')
                    ->label('توقيت الدفع')
                    ->dateTime('Y-m-d h:i A')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('حالة الدفع')
                    ->options([
                        'pending' => '⏳ جاهز للدفع (بانتظار الأدمن)',
                        'paid' => '✅ تم الدفع',
                    ]),
                Tables\Filters\SelectFilter::make('employee_id')
                    ->label('المختص')
                    ->options(Employee::pluck('name', 'id')),
                Tables\Filters\SelectFilter::make('payment_method')
                    ->label('قناة الدفع')
                    ->options([
                        'kashier' => 'كاشير / محفظة',
                        'cash' => 'كاش',
                    ]),
                Filter::make('today')
                    ->label('معاملات اليوم')
                    ->query(fn (Builder $query) => $query->whereDate('transaction_date', Carbon::today())),
                Filter::make('this_month')
                    ->label('هذا الشهر')
                    ->query(fn (Builder $query) => $query->whereYear('transaction_date', Carbon::now()->year)
                        ->whereMonth('transaction_date', Carbon::now()->month)),
            ])
            ->actions([
                Tables\Actions\Action::make('payNow')
                    ->label('💸 تنفيذ الدفع')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->button()
                    ->visible(fn (Transaction $record) => $record->status === 'pending')
                    ->modalHeading(fn (Transaction $record) => 'تأكيد دفع مرتب المختص: ' . ($record->employee?->name ?? ''))
                    ->modalDescription(fn (Transaction $record) => 'المبلغ المستحق: ' . number_format($record->value, 2) . ' ج.م | رقم المحفظة: ' . ($record->wallet_number ?: ($record->employee?->wallet_number ?: 'غير مسجل')))
                    ->form([
                        Forms\Components\Select::make('payment_method')
                            ->label('طريقة الدفع الفعلية')
                            ->options([
                                'kashier' => '💳 تحويل محفظة / كاشير (Kashier)',
                                'cash' => '💵 دفع نقدي (كاش)',
                            ])
                            ->default('kashier')
                            ->required(),
                        Forms\Components\TextInput::make('wallet_number')
                            ->label('رقم المحفظة المحول إليها')
                            ->default(fn (Transaction $record) => $record->wallet_number ?: $record->employee?->wallet_number),
                        Forms\Components\TextInput::make('reference_number')
                            ->label('رقم مرجع التحويل (اختياري)'),
                    ])
                    ->action(function (Transaction $record, array $data) {
                        $record->update([
                            'status' => 'paid',
                            'payment_method' => $data['payment_method'] ?? 'kashier',
                            'wallet_number' => $data['wallet_number'] ?? $record->wallet_number,
                            'reference_number' => $data['reference_number'] ?? null,
                            'paid_at' => now(),
                        ]);

                        if ($record->expense) {
                            $record->expense->update([
                                'status' => 'paid',
                                'payment_method' => $data['payment_method'] ?? 'kashier',
                            ]);
                        }

                        Notification::make()
                            ->title('تم اعتماد ودفع مرتب المختص بنجاح')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('markSelectedPaid')
                        ->label('✅ اعتماد دفع المحدد دفعة واحدة')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (Collection $records) {
                            $count = 0;
                            foreach ($records as $record) {
                                if ($record->status === 'pending') {
                                    $record->update([
                                        'status' => 'paid',
                                        'paid_at' => now(),
                                    ]);
                                    if ($record->expense) {
                                        $record->expense->update(['status' => 'paid']);
                                    }
                                    $count++;
                                }
                            }
                            Notification::make()
                                ->title("تم اعتماد دفع {$count} معاملة بنجاح")
                                ->success()
                                ->send();
                        }),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTransactions::route('/'),
            'create' => Pages\CreateTransaction::route('/create'),
            'view' => Pages\ViewTransaction::route('/{record}'),
            'edit' => Pages\EditTransaction::route('/{record}/edit'),
        ];
    }
}
