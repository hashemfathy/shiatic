<?php

namespace App\Filament\Resources\EmployeeResource\RelationManagers;

use App\Models\Session;
use App\Services\FinancialService;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SessionsRelationManager extends RelationManager
{
    protected static string $relationship = 'sessions';

    protected static ?string $title = 'سجل الجلسات والأرباح المستحقة (كمختص وكمشرف)';

    public function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public function table(Table $table): Table
    {
        $owner = $this->getOwnerRecord();

        return $table
            ->recordTitleAttribute('id')
            ->query(
                Session::with(['visit.client', 'visit.request', 'visit.sessions', 'employee', 'supervisor'])
                    ->where(function (Builder $query) use ($owner) {
                        $query->where('employee_id', $owner->id)
                              ->orWhere('supervisor_id', $owner->id);
                    })
            )
            ->columns([
                Tables\Columns\TextColumn::make('visit.id')
                    ->label('رقم الزيارة')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('client_name')
                    ->label('العميل')
                    ->state(fn (Session $record) => $record->visit?->request?->name ?: ($record->visit?->client?->name ?? '—')),
                Tables\Columns\TextColumn::make('type')
                    ->label('الخدمة')
                    ->badge()
                    ->color('primary'),
                Tables\Columns\TextColumn::make('role_in_session')
                    ->label('الدور في الجلسة')
                    ->state(function (Session $record) use ($owner) {
                        $isSpec = (int) $record->employee_id === (int) $owner->id;
                        $isSup = (int) $record->supervisor_id === (int) $owner->id;
                        if ($isSpec && $isSup) return 'مختص + مشرف';
                        return $isSpec ? 'مختص معالج' : 'مشرف';
                    })
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'مختص معالج' => 'success',
                        'مشرف' => 'info',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('net_session_price')
                    ->label('سعر الجلسة النهائي (بعد الخصم)')
                    ->state(fn (Session $record) => number_format(FinancialService::getSessionNetPrice($record), 2) . ' EGP'),
                Tables\Columns\TextColumn::make('applied_percentage')
                    ->label('النسبة المطبقة')
                    ->state(function (Session $record) use ($owner) {
                        $isSpec = (int) $record->employee_id === (int) $owner->id;
                        $isSup = (int) $record->supervisor_id === (int) $owner->id;
                        $parts = [];
                        if ($isSpec) $parts[] = $owner->getEffectiveSpecialistPercentage() . '% (مختص)';
                        if ($isSup) $parts[] = $owner->getEffectiveSupervisorPercentage() . '% (مشرف)';
                        return implode(' + ', $parts);
                    }),
                Tables\Columns\TextColumn::make('specialist_share')
                    ->label('ربح المختص من الجلسة')
                    ->state(function (Session $record) use ($owner) {
                        if (!$record->visit?->isCompleted()) {
                            return '0.00 EGP (غير مكتملة)';
                        }
                        $netPrice = FinancialService::getSessionNetPrice($record);
                        $earned = 0.0;
                        if ((int) $record->employee_id === (int) $owner->id) {
                            $earned += $netPrice * ($owner->getEffectiveSpecialistPercentage() / 100.0);
                        }
                        if ((int) $record->supervisor_id === (int) $owner->id) {
                            $earned += $netPrice * ($owner->getEffectiveSupervisorPercentage() / 100.0);
                        }
                        return number_format(round($earned, 2), 2) . ' EGP';
                    })
                    ->badge()
                    ->color(fn (Session $record) => $record->visit?->isCompleted() ? 'success' : 'warning'),
                Tables\Columns\TextColumn::make('visit_status')
                    ->label('حالة الجلسة')
                    ->state(fn (Session $record) => $record->visit?->isCompleted() ? 'مكتملة' : 'غير مكتملة')
                    ->badge()
                    ->color(fn (Session $record) => $record->visit?->isCompleted() ? 'success' : 'warning'),
                Tables\Columns\TextColumn::make('visit.date')
                    ->label('التاريخ')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\Action::make('viewVisit')
                    ->label('عرض الزيارة')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Session $record) => $record->visit_id ? route('filament.admin.resources.visits.view', $record->visit_id) : '#')
                    ->openUrlInNewTab(),
            ]);
    }
}
