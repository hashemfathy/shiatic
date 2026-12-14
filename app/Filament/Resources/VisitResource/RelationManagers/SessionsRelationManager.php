<?php

namespace App\Filament\Resources\VisitResource\RelationManagers;

use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class SessionsRelationManager extends RelationManager
{
    protected static string $relationship = 'sessions';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                    Forms\Components\Select::make('type')
                        ->label('نوع الخدمة')
                        ->options(fn ($state) => \App\Filament\Resources\VisitResource::getSessionTypeOptions($state))
                        ->searchable()
                        ->required()
                        ->reactive()
                        ->afterStateUpdated(function ($state, callable $set, callable $get, $livewire, ?\Illuminate\Database\Eloquent\Model $record) {
                            $type = $get('type');
                            $qty = (float) ($get('time_or_num') ?: 1);
                            if (\App\Filament\Resources\VisitResource::isUnitService($type)) {
                                if ($qty <= 0) {
                                    $qty = 1;
                                }
                                $set('time_or_num', $qty);
                                $price = \App\Filament\Resources\VisitResource::calculateUnitServicePrice($type, $qty);
                            } else {
                                $visit = $record?->visit ?? $livewire->getOwnerRecord();
                                $price = \App\Filament\Resources\VisitResource::calculateSessionPrice($get, $type, $qty, $visit);
                            }
                            $set('price', $price);
                        }),
                    Forms\Components\TextInput::make('time_or_num')
                        ->label(fn (callable $get) => \App\Filament\Resources\VisitResource::getUnitQuantityLabel($get('type')))
                        ->numeric()
                        ->minValue(1)
                        ->default(1)
                        ->visible(fn (callable $get) => \App\Filament\Resources\VisitResource::requiresQuantityInput($get('type')))
                        ->required(fn (callable $get) => \App\Filament\Resources\VisitResource::requiresQuantityInput($get('type')))
                        ->dehydrated(true)
                        ->live(debounce: 300)
                        ->afterStateUpdated(function ($state, callable $set, callable $get) {
                            $type = $get('type');
                            if (\App\Filament\Resources\VisitResource::isUnitService($type)) {
                                $qty = (float) ($state ?: 0);
                                $set('price', \App\Filament\Resources\VisitResource::calculateUnitServicePrice($type, $qty));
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
                        ->relationship('employee', 'name')
                        ->required(),
                    Forms\Components\Select::make('supervisor_id')
                        ->label('المشرف (اختياري)')
                        ->relationship('supervisor', 'name')
                        ->searchable()
                        ->nullable()
                        ->placeholder('بدون مشرف'),
                ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('visit_id')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->numeric(),
                Tables\Columns\TextColumn::make('type')
                    ->searchable(),
                // Tables\Columns\TextColumn::make('price')
                //     ->money("EGP")
                //     ->sortable(),
                Tables\Columns\TextColumn::make('employee.name')
                    ->label('المختص')
                    ->sortable(),
                Tables\Columns\TextColumn::make('supervisor.name')
                    ->label('المشرف')
                    ->placeholder('-')
                    ->sortable(),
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
                Tables\Actions\CreateAction::make(),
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
}
