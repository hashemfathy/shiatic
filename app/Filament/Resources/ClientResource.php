<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Resources\ClientResource\RelationManagers;
use App\Models\Client;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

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
                Forms\Components\TextInput::make('code')
                    ->label('الكود')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(2147483647)
                    ->unique(ignoreRecord: true)
                    ->validationMessages([
                        'integer' => 'يجب أن يكون الكود رقماً صحيحاً.',
                        'min' => 'يجب أن لا يقل الكود عن 1.',
                        'max' => 'رقم الكود كبير جداً، الحد الأقصى المسموح به هو 2147483647.',
                        'unique' => 'هذا الكود مستخدم بالفعل لعميل آخر.',
                    ]),
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Forms\Components\Select::make('gender')
                    ->required()
                    ->options([
                        "male" => "Male","female"=> "Female"
                    ]),
                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->maxLength(255)
                    ->visible(!in_array(auth()->user()?->type,['specialist'])),

                
                Forms\Components\TextInput::make('work'),
                 Forms\Components\TextInput::make('injury')
                    ->maxLength(255),
                Forms\Components\TextInput::make('age')
                    ->required()
                    ->minValue(1)
                    ->numeric(),
                Forms\Components\DatePicker::make('date_of_birth'),
                Forms\Components\TextInput::make('weight')
                    ->required()
                    ->minValue(1)
                    ->numeric(),
                Forms\Components\TextInput::make('governorate'),
                Forms\Components\TextInput::make('is_previous_surgery')
                    ->maxLength(255),
                Forms\Components\TextInput::make('suggested_by'),
                Forms\Components\TextInput::make('doctor_name')
                    ->maxLength(255),
                Forms\Components\TextInput::make('doctor_report')
                    ->maxLength(255),
                Forms\Components\TextInput::make('scan_type')
                    ->maxLength(255),
                Forms\Components\TextInput::make('injury_first_date')
                    ->maxLength(255),
                Forms\Components\TextInput::make('injury_reason')
                    ->maxLength(255),
                Forms\Components\TextInput::make('numbness_in_limbs')
                    ->maxLength(255),
                Forms\Components\TextInput::make('most_paineful_position')
                    ->maxLength(255),
                Forms\Components\TextInput::make('most_restful_position')
                    ->maxLength(255),
                Forms\Components\TextInput::make('num_sessions_available')
                    ->maxLength(255),
                Forms\Components\TextInput::make('best_dates_for_sessions')
                    ->maxLength(255),
                Forms\Components\Textarea::make('notes'),
                Forms\Components\Select::make('type')
                    ->options([
                        "A+" => "A+","A"=>"A","B"=> "B","C"=> "C","D"=> "D"
                    ])->default("D"),
                // Forms\Components\DateTimePicker::make('last_call_at'),
               
                
                
                
                
                
                              
                
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('gender')
                    ->searchable(),
                Tables\Columns\TextColumn::make('phone')
                    ->searchable()
                    ->visible(!in_array(auth()->user()?->type,['specialist'])),
                Tables\Columns\TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('date_of_birth')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->sortable(),
                // Tables\Columns\TextColumn::make('last_call_at')
                //     ->dateTime()
                //     ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\Filter::make('birthday')
                    ->form([
                        Forms\Components\Select::make('birth_month')
                            ->label('Birth Month')
                            ->options([
                                '01' => 'January',
                                '02' => 'February',
                                '03' => 'March',
                                '04' => 'April',
                                '05' => 'May',
                                '06' => 'June',
                                '07' => 'July',
                                '08' => 'August',
                                '09' => 'September',
                                '10' => 'October',
                                '11' => 'November',
                                '12' => 'December',
                            ]),
                        Forms\Components\Select::make('birth_day')
                            ->label('Birth Day')
                            ->options(
                                array_combine(
                                    array_map(fn($i) => str_pad($i, 2, '0', STR_PAD_LEFT), range(1, 31)),
                                    range(1, 31)
                                )
                            ),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['birth_month'],
                                fn (Builder $query, $month): Builder => $query->whereMonth('date_of_birth', $month),
                            )
                            ->when(
                                $data['birth_day'],
                                fn (Builder $query, $day): Builder => $query->whereDay('date_of_birth', $day),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['birth_month'] ?? null) {
                            $months = [
                                '01' => 'January', '02' => 'February', '03' => 'March', '04' => 'April',
                                '05' => 'May', '06' => 'June', '07' => 'July', '08' => 'August',
                                '09' => 'September', '10' => 'October', '11' => 'November', '12' => 'December'
                            ];
                            $indicators[] = 'Birth Month: ' . $months[$data['birth_month']];
                        }
                        if ($data['birth_day'] ?? null) {
                            $indicators[] = 'Birth Day: ' . ltrim($data['birth_day'], '0');
                        }
                        return $indicators;
                    })
            ])
            ->actions([
                Tables\Actions\Action::make('new_visit')
                    ->label('New Visit')
                    ->modalHeading(fn (Client $record) => "New Visit for {$record->name}")
                    ->icon('heroicon-o-plus')
                    ->color('success')
                    ->form([
                        Forms\Components\Select::make('type')
                            ->label('نوع الزيارة')
                            ->options([
                                'وقائية' => 'وقائية',
                                'علاجية' => 'علاجية',
                                'موعد مع مختص' => 'موعد مع مختص',
                                'حجز غرفة' => 'حجز غرفة',
                            ])
                            ->default('وقائية')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                if ($state === 'علاجية') {
                                    \App\Filament\Resources\VisitResource::updateTherapeuticVisitTotals($set, $get);
                                } else {
                                    \App\Filament\Resources\VisitResource::updateSessionRepeaterPrices($set, $get);
                                }
                            }),
                        Forms\Components\Textarea::make('complaint')
                            ->label('الشكوى / تفاصيل الخدمة')
                            ->required()
                            ->rows(2)
                            ->columnSpan('full'),
                        Forms\Components\DatePicker::make('date')
                            ->required()
                            ->reactive()
                            ->default(now()),
                        Forms\Components\TimePicker::make('hour')
                            ->label('الساعة')
                            ->required()
                            ->formatStateUsing(function ($state) {
                                if (is_null($state) || $state === '') return null;
                                $floatVal = (float)$state;
                                $hrs = (int)floor($floatVal);
                                $mins = (int)round(($floatVal - $hrs) * 60);
                                if ($mins >= 60) {
                                    $hrs += 1;
                                    $mins -= 60;
                                }
                                return sprintf('%02d:%02d', $hrs, $mins);
                            })
                            ->dehydrateStateUsing(function ($state) {
                                if (is_null($state) || $state === '') return null;
                                $parts = explode(':', $state);
                                if (count($parts) < 2) return (float)$state;
                                return (float)$parts[0] + ((float)$parts[1] / 60);
                            }),
                        Forms\Components\TextInput::make('improvement_percentage')
                            ->numeric()
                            ->prefix('%')
                            ->default(0),
                        Forms\Components\Select::make('protocol_id')
                            ->label('Protocol')
                            ->options(\App\Models\Protocol::pluck('title', 'id'))
                            ->searchable(),
                        Forms\Components\TextInput::make('notes')
                            ->columnSpan('full'),
                        ...\App\Filament\Resources\VisitResource::getBodyMapFormSections(),
                        Forms\Components\Repeater::make('Sessions')
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get))
                            ->schema([
                                Forms\Components\Select::make('type')
                                    ->label('نوع الخدمة')
                                    ->options(fn ($state) => \App\Filament\Resources\VisitResource::getSessionTypeOptions($state))
                                    ->searchable()
                                    ->required()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        $type = $get('type');
                                        $qty = (float) ($get('time_or_num') ?: 1);
                                        if (\App\Filament\Resources\VisitResource::isUnitService($type)) {
                                            if ($qty <= 0) {
                                                $qty = 1;
                                            }
                                            $set('time_or_num', $qty);
                                            $price = \App\Filament\Resources\VisitResource::calculateUnitServicePrice($type, $qty);
                                        } else {
                                            $price = \App\Filament\Resources\VisitResource::calculateSessionPrice($get, $type, $qty);
                                        }
                                        $set('price', $price);
                                        \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get);
                                    }),
                                Forms\Components\TextInput::make('time_or_num')
                                    ->label(fn (callable $get) => \App\Filament\Resources\VisitResource::getUnitQuantityLabel($get('type')))
                                    ->numeric()
                                    ->default(1)
                                    ->minValue(1)
                                    ->visible(fn (callable $get) => \App\Filament\Resources\VisitResource::requiresQuantityInput($get('type')))
                                    ->required(fn (callable $get) => \App\Filament\Resources\VisitResource::requiresQuantityInput($get('type')))
                                    ->dehydrated(true)
                                    ->live(debounce: 300)
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        $type = $get('type');
                                        if (\App\Filament\Resources\VisitResource::isUnitService($type)) {
                                            $qty = (float) ($state ?: 0);
                                            $set('price', \App\Filament\Resources\VisitResource::calculateUnitServicePrice($type, $qty));
                                            \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get);
                                        }
                                    }),
                                Forms\Components\TextInput::make('price')
                                    ->label('السعر')
                                    ->readOnly()
                                    ->numeric()
                                    ->step('0.01')
                                    ->hint(fn () => \App\Filament\Resources\VisitResource::getPriceUpdatingHint())
                                    ->dehydrated(true)
                                    ->prefix('EGP'),
                                Forms\Components\TextInput::make('improvement_percentage')
                                    ->numeric()
                                    ->prefix('%'),
                                Forms\Components\Select::make('employee_id')
                                    ->label('المختص المعالج')
                                    ->options(fn (callable $get) => \App\Filament\Resources\VisitResource::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour')))
                                    ->required(),
                                Forms\Components\Select::make('supervisor_id')
                                    ->label('المشرف (اختياري)')
                                    ->options(fn (callable $get) => \App\Filament\Resources\VisitResource::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour')))
                                    ->searchable()
                                    ->nullable()
                                    ->placeholder('بدون مشرف'),
                                Forms\Components\Textarea::make('notes'),
                            ])->columns(['default' => 1, 'md' => 2, 'lg' => 5])->columnSpan('full'),
                        Forms\Components\TextInput::make('price')
                            ->readOnly()
                            ->numeric()
                            ->step('0.01')
                            ->hint(fn () => \App\Filament\Resources\VisitResource::getPriceUpdatingHint())
                            ->prefix('EGP')
                            ->default(0),
                        Forms\Components\TextInput::make('paid')
                            ->required()
                            ->numeric()
                            ->live(debounce: 300)
                            ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get))
                            ->prefix('EGP')
                            ->default(0),
                        Forms\Components\TextInput::make('due_to')
                            ->readOnly()
                            ->numeric()
                            ->step('0.01')
                            ->prefix('EGP')
                            ->default(0),
                        Forms\Components\TextInput::make('due_from')
                            ->readOnly()
                            ->numeric()
                            ->step('0.01')
                            ->prefix('EGP')
                            ->default(0),
                        Forms\Components\TextInput::make('discount_percentage')
                            ->numeric()
                            ->prefix('%')
                            ->default(fn (Client $record) => [
                                'A+' => 100,
                                'A' => 50,
                                'B' => 25,
                                'C' => 10,
                                'D' => 0,
                            ][$record->type] ?? 0)
                            ->live(debounce: 300)
                            ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get)),
                    ])
                    ->action(function (Client $record, array $data): void {
                        $sessionsData = $data['Sessions'] ?? [];
                        unset($data['Sessions']);
                        $data = \App\Filament\Resources\VisitResource::filterVisitFillableData($data);

                        $visit = $record->visits()->create($data);

                        foreach ($sessionsData as $session) {
                            $visit->sessions()->create($session);
                        }
                    })
                    ->successNotificationTitle('Visit created successfully.'),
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
            RelationManagers\VisitsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClients::route('/'),
            'create' => Pages\CreateClient::route('/create'),
            'view' => Pages\ViewClient::route('/{record}'),
            'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
}
