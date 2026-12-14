<?php

namespace App\Filament\Resources\ClientResource\RelationManagers;

use App\Models\Employee;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class VisitsRelationManager extends RelationManager
{
    protected static string $relationship = 'visits';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Hidden::make('request_id'),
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
                    ->reactive(),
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
                    ->prefix('%'),
                // Forms\Components\Select::make('client_id')
                //     ->relationship(name: 'client', titleAttribute: 'name')
                //     ->required()->columnSpan('full')
                //     ->reactive()
                //     ->afterStateUpdated(function ($state, callable $set, callable $get) {
                //         $client = $get('client_id');
                //        $type= Client::find($client)->type ?? 'D';
                //         $discount = [
                //             "A+" => 100,
                //             "A" => 50,
                //             "B" => 25,
                //             "C" => 10,
                //             "D" => 0,
                //         ];

                //         $set('discount_percentage', (int)($discount[$type]));
                //     }),
                Forms\Components\Select::make('protocol_id')
                        ->relationship(name: 'protocol', titleAttribute: 'title'),
                Forms\Components\TextInput::make('notes')->columnSpan('full'),
                ...\App\Filament\Resources\VisitResource::getBodyMapFormSections(),
                Forms\Components\Repeater::make('Sessions')
                ->relationship('sessions')
                ->reactive()
                ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get))
                    ->schema([
                        Forms\Components\Select::make('type')
                            ->label('نوع الخدمة')
                            ->options(fn ($state) => \App\Filament\Resources\VisitResource::getSessionTypeOptions($state))
                            ->searchable()
                            ->required()
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get, ?\Illuminate\Database\Eloquent\Model $record) {
                                $type = $get('type');
                                $qty = (float) ($get('time_or_num') ?: 1);
                                if (\App\Filament\Resources\VisitResource::isUnitService($type)) {
                                    if ($qty <= 0) {
                                        $qty = 1;
                                    }
                                    $set('time_or_num', $qty);
                                    $price = \App\Filament\Resources\VisitResource::calculateUnitServicePrice($type, $qty);
                                } else {
                                    $price = \App\Filament\Resources\VisitResource::calculateSessionPrice($get, $type, $qty, $record);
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
                            ->prefix('EGP')
                            ->hint(fn () => \App\Filament\Resources\VisitResource::getPriceUpdatingHint())
                            ->hidden(fn () => auth()->user()?->type !== 'admin')
                            ->dehydrated(true),
                        Forms\Components\TextInput::make('improvement_percentage')
                            ->numeric()
                            ->prefix('%'),
                        Forms\Components\Select::make('employee_id')
                            ->label('المختص المعالج')
                            ->relationship('employee', 'name')
                            ->reactive()
                            ->options(fn (callable $get) => \App\Filament\Resources\VisitResource::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour')))
                            ->required(),
                        Forms\Components\Select::make('supervisor_id')
                            ->label('المشرف (اختياري)')
                            ->relationship('supervisor', 'name')
                            ->searchable()
                            ->nullable()
                            ->placeholder('بدون مشرف')
                            ->options(fn (callable $get) => \App\Filament\Resources\VisitResource::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour'))),
                        Forms\Components\Textarea::make('notes'),
                    ])->columns(['default' => 1, 'md' => 2, 'lg' => 5])->columnSpan('full'),
                Forms\Components\TextInput::make('price')
                    ->readOnly()
                    ->numeric()
                    ->step('0.01')
                    ->hint(fn () => \App\Filament\Resources\VisitResource::getPriceUpdatingHint())
                    ->prefix('EGP'),
                Forms\Components\TextInput::make('paid')
                    ->required()
                    ->numeric()
                    ->default(0)
                    ->live(debounce: 300)
                    ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get))
                    ->prefix('EGP'),
                Forms\Components\TextInput::make('due_to')
                    ->readOnly()
                    ->numeric()
                    ->step('0.01')
                    ->prefix('EGP'),
                Forms\Components\TextInput::make('due_from')
                    ->readOnly()
                    ->numeric()
                    ->step('0.01')
                    ->prefix('EGP'),
                Forms\Components\TextInput::make('discount_percentage')
                    ->numeric()
                    ->prefix('%')
                    ->live(debounce: 300)
                    ->afterStateUpdated(fn (callable $set, callable $get) => \App\Filament\Resources\VisitResource::updateVisitTotals($set, $get)),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('client_id')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('complaint')
                    ->searchable(),
                Tables\Columns\TextColumn::make('price')
                    ->money("EGP")
                    ->sortable(),
                Tables\Columns\TextColumn::make('date')
                    ->searchable(),
                Tables\Columns\TextColumn::make('hour')
                    ->label('الساعة')
                    ->formatStateUsing(function ($state) {
                        if (is_null($state) || $state === '') return null;
                        $floatVal = (float)$state;
                        $hrs = (int)floor($floatVal);
                        $mins = (int)round(($floatVal - $hrs) * 60);
                        if ($mins >= 60) {
                            $hrs += 1;
                            $mins -= 60;
                        }
                        if ($hrs >= 1 && $hrs <= 8) {
                            $hrs += 12;
                        }
                        $displayHrs = $hrs % 12;
                        if ($displayHrs === 0) {
                            $displayHrs = 12;
                        }
                        $amPm = (($hrs % 24) >= 12) ? 'PM' : 'AM';
                        $label = sprintf('%02d:%02d %s', $displayHrs, $mins, $amPm);
                        if ($hrs >= 24) {
                            $label .= ' (اليوم التالي)';
                        }
                        return $label;
                    })
                    ->searchable(),
                Tables\Columns\TextColumn::make('client.name')
                    ->sortable(),
                Tables\Columns\TextColumn::make('protocol.title')
                    ->sortable(),
                Tables\Columns\TextColumn::make('notes'),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])->defaultSort('id','desc')
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->mutateFormDataUsing(fn (array $data) => \App\Filament\Resources\VisitResource::filterVisitFillableData($data)),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->mutateFormDataUsing(function (array $data, $record) {
                        \App\Filament\Resources\VisitResource::syncRequestFromForm($data, $record);
                        return \App\Filament\Resources\VisitResource::filterVisitFillableData($data);
                    }),
                Tables\Actions\DeleteAction::make(),
                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
