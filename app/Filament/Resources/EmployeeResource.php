<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EmployeeResource\Pages;
use App\Filament\Resources\EmployeeResource\RelationManagers;
use App\Models\Employee;
use App\Models\Setting;
use App\Services\FinancialService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class EmployeeResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?string $navigationLabel = 'المختصين (Specialists)';
    protected static ?string $modelLabel = 'مختص';
    protected static ?string $pluralModelLabel = 'المختصين';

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
                Forms\Components\Section::make('البيانات الأساسية للمختص')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('اسم المختص')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('email')
                            ->label('البريد الإلكتروني (Email)')
                            ->email()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('phone')
                            ->label('رقم الهاتف')
                            ->tel()
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('age')
                            ->label('السن')
                            ->required()
                            ->numeric(),
                        Forms\Components\DateTimePicker::make('employment_date')
                            ->label('تاريخ التعيين'),
                        Forms\Components\Select::make('work_days')
                            ->label('أيام العمل')
                            ->multiple()
                            ->options([
                                'monday' => 'Monday (الإثنين)',
                                'tuesday' => 'Tuesday (الثلاثاء)',
                                'wednesday' => 'Wednesday (الأربعاء)',
                                'thursday' => 'Thursday (الخميس)',
                                'friday' => 'Friday (الجمعة)',
                                'saturday' => 'Saturday (السبت)',
                                'sunday' => 'Sunday (الأحد)',
                            ])
                            ->required()
                            ->columnSpanFull(),
                    ])->columns(2),

                Forms\Components\Section::make('💰 التصنيف والبيانات المالية والمحفظة')
                    ->description('يتم تحديد النسب تلقائياً عند اختيار التصنيف بناءً على الإعدادات العامة، ويمكنك تخصيصها للمختص')
                    ->schema([
                        Forms\Components\Select::make('category')
                            ->label('تصنيف المختص')
                            ->options(fn () => Setting::getSpecialistCategoryOptions())
                            ->searchable()
                            ->placeholder('اختر تصنيف المختص')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $pcts = Setting::getCategoryPercentages($state);
                                if ($pcts) {
                                    $set('specialist_percentage', $pcts['specialist_percentage']);
                                    $set('supervisor_percentage', $pcts['supervisor_percentage']);
                                }
                            }),

                        Forms\Components\TextInput::make('wallet_number')
                            ->label('رقم المحفظة الإلكترونية (لتحويل المرتب)')
                            ->placeholder('010xxxxxxxx')
                            ->tel()
                            ->maxLength(50),

                        Forms\Components\TextInput::make('specialist_percentage')
                            ->label('نسبة الدخل كمختص معالج (%)')
                            ->helperText('النسبة من السعر النهائي للجلسة بعد الخصم عندما يكون هو المختص المعالج')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step('0.5')
                            ->default(0)
                            ->suffix('%')
                            ->required(),

                        Forms\Components\TextInput::make('supervisor_percentage')
                            ->label('نسبة الدخل كمشرف (%)')
                            ->helperText('النسبة من السعر النهائي للجلسة بعد الخصم عندما يكون مشرفاً على الجلسة')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step('0.5')
                            ->default(0)
                            ->suffix('%')
                            ->required(),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('الاسم')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')
                    ->label('التصنيف')
                    ->badge()
                    ->color('primary')
                    ->placeholder('غير مصنف')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('specialist_percentage')
                    ->label('نسبته كمختص')
                    ->state(fn (Employee $record) => $record->getEffectiveSpecialistPercentage() . '%')
                    ->badge()
                    ->color('success')
                    ->sortable(),
                Tables\Columns\TextColumn::make('supervisor_percentage')
                    ->label('نسبته كمشرف')
                    ->state(fn (Employee $record) => $record->getEffectiveSupervisorPercentage() . '%')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                Tables\Columns\TextColumn::make('wallet_number')
                    ->label('رقم المحفظة')
                    ->placeholder('غير مسجل')
                    ->copyable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('total_earnings_calc')
                    ->label('إجمالي الأرباح المستحقة')
                    ->state(function (Employee $record): string {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        return number_format($calc['total_earnings'], 2) . ' EGP';
                    })
                    ->badge()
                    ->color('warning'),
                Tables\Columns\TextColumn::make('remaining_balance_calc')
                    ->label('الرصيد المتبقي له')
                    ->state(function (Employee $record): string {
                        $calc = FinancialService::calculateEmployeeEarnings($record);
                        $paid = (float) $record->transactions()
                            ->where(fn ($q) => $q->where('status', 'paid')->orWhereNull('status'))
                            ->sum('value');
                        $rem = max(0, round($calc['total_earnings'] - $paid, 2));
                        return number_format($rem, 2) . ' EGP';
                    })
                    ->badge()
                    ->color(fn (string $state) => str_starts_with($state, '0.00') ? 'gray' : 'danger'),
                Tables\Columns\TextColumn::make('phone')
                    ->label('الهاتف')
                    ->searchable(),
                Tables\Columns\TextColumn::make('work_days')
                    ->label('أيام العمل')
                    ->formatStateUsing(fn ($state) => is_array($state) ? implode(', ', $state) : ($state ?? '—'))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')
                    ->label('التصنيف')
                    ->options(fn () => collect(Setting::getSpecialistCategories())->pluck('name', 'name')->toArray()),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SessionsRelationManager::class,
            RelationManagers\TransactionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEmployees::route('/'),
            'create' => Pages\CreateEmployee::route('/create'),
            'view' => Pages\ViewEmployee::route('/{record}'),
            'edit' => Pages\EditEmployee::route('/{record}/edit'),
        ];
    }
}
