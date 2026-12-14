<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AdditionalServiceResource\Pages;
use App\Models\AdditionalService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class AdditionalServiceResource extends Resource
{
    protected static ?string $model = AdditionalService::class;

    protected static ?string $navigationIcon = 'heroicon-o-plus-circle';
    protected static ?string $navigationGroup = 'الخدمات والإعدادات';
    protected static ?string $navigationLabel = 'الخدمات الإضافية للزيارة';
    protected static ?string $pluralModelLabel = 'الخدمات الإضافية للزيارة';
    protected static ?string $modelLabel = 'خدمة إضافية';
    protected static ?int $navigationSort = 8;

    public static function canAccess(): bool
    {
        return !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('بيانات الخدمة الإضافية وتسعيرها')
                    ->description('الخدمات التي يمكن إضافتها داخل الزيارة مثل الإبر، التأهيل، الفحص، أو أي خدمة إضافية أخرى بسعر للوحدة أو بسعر ثابت')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('اسم الخدمة')
                            ->placeholder('مثال: إبر جافة، إبر تنشيطية، لاصق طبي...')
                            ->required()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),

                        Forms\Components\Select::make('pricing_type')
                            ->label('طريقة التسعير')
                            ->options([
                                'per_unit' => 'بالوحدة (عدد / دقائق × سعر الوحدة)',
                                'fixed' => 'سعر ثابت للخدمة (بدون إدخال عدد)',
                            ])
                            ->default('per_unit')
                            ->required()
                            ->reactive(),

                        Forms\Components\TextInput::make('unit_price')
                            ->label(fn (callable $get) => $get('pricing_type') === 'fixed' ? 'السعر الثابت للخدمة' : 'سعر الوحدة')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->suffix('ج.م')
                            ->required(),

                        Forms\Components\TextInput::make('unit_label')
                            ->label('تسمية حقل الكمية (داخل الزيارة)')
                            ->placeholder('مثال: عدد الإبر، المدة (بالدقائق)، عدد الكاسات')
                            ->default('العدد / الدقائق')
                            ->visible(fn (callable $get) => $get('pricing_type') !== 'fixed')
                            ->required(fn (callable $get) => $get('pricing_type') !== 'fixed')
                            ->maxLength(255),

                        Forms\Components\TextInput::make('sort_order')
                            ->label('ترتيب الظهور')
                            ->numeric()
                            ->integer()
                            ->default(0),

                        Forms\Components\Toggle::make('is_active')
                            ->label('مفعلة (تظهر عند إضافة خدمات في الزيارات الجديدة)')
                            ->default(true)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('name')
                    ->label('اسم الخدمة')
                    ->searchable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('pricing_type')
                    ->label('طريقة التسعير')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'fixed' => 'info',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'fixed' => 'سعر ثابت',
                        default => 'بالوحدة (عدد / دقيقة)',
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('unit_price')
                    ->label('السعر')
                    ->suffix(' ج.م')
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('unit_label')
                    ->label('تسمية الكمية')
                    ->formatStateUsing(fn ($state, AdditionalService $record) => $record->pricing_type === 'fixed' ? '— (ثابت)' : ($state ?: 'العدد / الدقائق')),

                Tables\Columns\ToggleColumn::make('is_active')
                    ->label('مفعلة'),
            ])
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->filters([
                Tables\Filters\SelectFilter::make('pricing_type')
                    ->label('طريقة التسعير')
                    ->options([
                        'per_unit' => 'بالوحدة (عدد / دقيقة)',
                        'fixed' => 'سعر ثابت',
                    ]),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('الحالة'),
            ])
            ->actions([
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
            'index' => Pages\ListAdditionalServices::route('/'),
            'create' => Pages\CreateAdditionalService::route('/create'),
            'edit' => Pages\EditAdditionalService::route('/{record}/edit'),
        ];
    }
}

