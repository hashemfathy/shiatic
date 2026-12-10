<?php

namespace App\Filament\Resources\EmployeeResource\RelationManagers;

use App\Models\Transaction;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    protected static ?string $title = 'سجل المعاملات والتحويلات المالية للمختص';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('description')
                    ->label('البيان / الوصف')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('value')
                    ->label('المبلغ (EGP)')
                    ->required()
                    ->numeric(),
                Forms\Components\Select::make('payment_method')
                    ->label('طريقة الدفع')
                    ->options([
                        'kashier' => 'محفظة / كاشير (Kashier)',
                        'cash' => 'كاش (Cash)',
                    ])
                    ->default('kashier')
                    ->required(),
                Forms\Components\Select::make('status')
                    ->label('حالة الدفع')
                    ->options([
                        'pending' => 'بانتظار الدفع (جاهز للتحويل)',
                        'paid' => 'تم الدفع والتحويل',
                    ])
                    ->default('paid')
                    ->required(),
                Forms\Components\TextInput::make('wallet_number')
                    ->label('رقم المحفظة المحول إليها')
                    ->default(fn () => $this->getOwnerRecord()->wallet_number),
                Forms\Components\TextInput::make('reference_number')
                    ->label('رقم مرجع التحويل (اختياري)'),
                Forms\Components\DatePicker::make('transaction_date')
                    ->label('تاريخ المعاملة')
                    ->default(now()->toDateString()),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('#')
                    ->numeric(),
                Tables\Columns\TextColumn::make('transaction_date')
                    ->label('التاريخ')
                    ->date('Y-m-d')
                    ->placeholder(fn (Transaction $record) => $record->created_at?->format('Y-m-d'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('description')
                    ->label('البيان')
                    ->wrap()
                    ->searchable(),
                Tables\Columns\TextColumn::make('wallet_number')
                    ->label('رقم المحفظة')
                    ->placeholder(fn () => $this->getOwnerRecord()->wallet_number ?: '—')
                    ->copyable(),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('القناة')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'kashier' ? 'كاشير / محفظة' : 'كاش')
                    ->color(fn (?string $state) => $state === 'kashier' ? 'info' : 'success'),
                Tables\Columns\TextColumn::make('status')
                    ->label('الحالة')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'pending' ? '⏳ جاهز للدفع' : '✅ تم الدفع')
                    ->color(fn (?string $state) => $state === 'pending' ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('value')
                    ->label('المبلغ')
                    ->money('EGP')
                    ->sortable()
                    ->summarize(Sum::make()->label('الإجمالي')),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Filter::make('This month')
                    ->label('هذا الشهر')
                    ->query(fn (Builder $query): Builder => $query->whereYear('created_at', Carbon::now()->year)
                        ->whereMonth('created_at', Carbon::now()->month)),
                Tables\Filters\SelectFilter::make('status')
                    ->label('الحالة')
                    ->options([
                        'pending' => 'بانتظار الدفع',
                        'paid' => 'تم الدفع',
                    ]),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->label('تسجيل دفعة / تحويل للمختص'),
            ])
            ->actions([
                Tables\Actions\Action::make('markPaid')
                    ->label('تأكيد الدفع')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Transaction $record) => $record->status === 'pending')
                    ->form([
                        Forms\Components\Select::make('payment_method')
                            ->label('تم الدفع عبر')
                            ->options([
                                'kashier' => 'محفظة / كاشير (Kashier)',
                                'cash' => 'كاش (Cash)',
                            ])
                            ->default('kashier')
                            ->required(),
                        Forms\Components\TextInput::make('wallet_number')
                            ->label('رقم المحفظة المحول إليها')
                            ->default(fn (Transaction $record) => $record->wallet_number ?: $this->getOwnerRecord()->wallet_number),
                        Forms\Components\TextInput::make('reference_number')
                            ->label('رقم مرجع عملية التحويل (اختياري)'),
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
                            ->title('تم تأكيد تحويل المرتب للمختص بنجاح')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
