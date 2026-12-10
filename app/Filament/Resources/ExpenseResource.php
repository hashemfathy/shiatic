<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExpenseResource\Pages;
use App\Models\Expense;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationLabel = 'المصروفات والنثريات';
    protected static ?string $modelLabel = 'مصروف';
    protected static ?string $pluralModelLabel = 'المصروفات والنثريات';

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
                Forms\Components\Section::make('بيانات المصروف')
                    ->description('تُضاف المصروفات النثرية (إيجار، كهرباء، مستلزمات...) يدوياً هنا، بينما تُضاف مرتبات المختصين تلقائياً بشكل يومي')
                    ->schema([
                        Forms\Components\Select::make('category')
                            ->label('بند المصروف')
                            ->options([
                                'إيجار' => '🏠 إيجار',
                                'كهرباء' => '⚡ كهرباء',
                                'مياه وغاز' => '💧 مياه وغاز',
                                'إنترنت واتصالات' => '🌐 إنترنت واتصالات',
                                'مستلزمات طبية وزيوت' => '🧴 مستلزمات طبية وزيوت',
                                'ضيافة ونظافة' => '☕ ضيافة ونظافة',
                                'صيانة' => '🔧 صيانة',
                                'تسويق وإعلانات' => '📢 تسويق وإعلانات',
                                'نثريات أخرى' => '📋 نثريات أخرى',
                                'مرتبات' => '👨‍⚕️ مرتبات مختصين',
                            ])
                            ->default('نثريات أخرى')
                            ->required(),

                        Forms\Components\TextInput::make('value')
                            ->label('المبلغ (EGP)')
                            ->required()
                            ->numeric()
                            ->minValue(1)
                            ->prefix('EGP'),

                        Forms\Components\Select::make('payment_method')
                            ->label('طريقة الصرف')
                            ->options([
                                'cash' => '💵 كاش (من الخزينة)',
                                'kashier' => '💳 كاشير / محفظة إلكترونية',
                            ])
                            ->default('cash')
                            ->required(),

                        Forms\Components\DatePicker::make('expense_date')
                            ->label('تاريخ المصروف')
                            ->default(now()->toDateString())
                            ->required(),

                        Forms\Components\TextInput::make('description')
                            ->label('البيان / تفاصيل المصروف')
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
                Tables\Columns\TextColumn::make('expense_date')
                    ->label('التاريخ')
                    ->date('Y-m-d')
                    ->placeholder(fn (Expense $record) => $record->created_at?->format('Y-m-d'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')
                    ->label('البند')
                    ->badge()
                    ->color(fn (?string $state) => $state === 'مرتبات' ? 'info' : 'warning')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('description')
                    ->label('البيان / الوصف')
                    ->wrap()
                    ->searchable(),
                Tables\Columns\TextColumn::make('employee.name')
                    ->label('المختص')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('is_automated')
                    ->label('طريقة الإضافة')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? '🤖 تلقائي (مرتب يومي)' : '✍️ يدوي (نثريات)')
                    ->color(fn (bool $state) => $state ? 'primary' : 'gray'),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('طريقة الدفع')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'kashier' ? '💳 كاشير / محفظة' : '💵 كاش')
                    ->color(fn (?string $state) => $state === 'kashier' ? 'info' : 'success'),
                Tables\Columns\TextColumn::make('status')
                    ->label('حالة الصرف')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state === 'pending' ? '⏳ جاهز للدفع' : '✅ تم الصرف')
                    ->color(fn (?string $state) => $state === 'pending' ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('value')
                    ->label('القيمة')
                    ->money('EGP')
                    ->sortable()
                    ->summarize(Sum::make()->label('إجمالي المصروفات')),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('category')
                    ->label('بند المصروف')
                    ->options([
                        'إيجار' => 'إيجار',
                        'كهرباء' => 'كهرباء',
                        'مياه وغاز' => 'مياه وغاز',
                        'إنترنت واتصالات' => 'إنترنت واتصالات',
                        'مستلزمات طبية وزيوت' => 'مستلزمات طبية وزيوت',
                        'ضيافة ونظافة' => 'ضيافة ونظافة',
                        'صيانة' => 'صيانة',
                        'تسويق وإعلانات' => 'تسويق وإعلانات',
                        'نثريات أخرى' => 'نثريات أخرى',
                        'مرتبات' => 'مرتبات مختصين',
                    ]),
                Tables\Filters\TernaryFilter::make('is_automated')
                    ->label('نوع الإضافة')
                    ->trueLabel('مرتبات مضافة تلقائياً')
                    ->falseLabel('نثريات مضافة يدوياً'),
                Filter::make('This month')
                    ->label('هذا الشهر')
                    ->query(fn (Builder $query): Builder => $query->whereYear('created_at', Carbon::now()->year)
                        ->whereMonth('created_at', Carbon::now()->month)),
                Filter::make('This day')
                    ->label('اليوم')
                    ->query(fn (Builder $query): Builder => $query->whereDate('created_at', Carbon::today())),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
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
            'index' => Pages\ListExpenses::route('/'),
            'create' => Pages\CreateExpense::route('/create'),
            'view' => Pages\ViewExpense::route('/{record}'),
            'edit' => Pages\EditExpense::route('/{record}/edit'),
        ];
    }
}
