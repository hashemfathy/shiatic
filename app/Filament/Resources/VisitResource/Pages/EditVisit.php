<?php

namespace App\Filament\Resources\VisitResource\Pages;

use App\Filament\Resources\VisitResource;
use App\Models\Session;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditVisit extends EditRecord
{
    protected static string $resource = VisitResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Sync to Request
        VisitResource::syncRequestFromForm($data, $this->getRecord());

        // Strip virtual fields
        $virtualFields = [
            'packages', 'massage_regions', 'massage_style', 'massage_intensity',
            'cracking_type', 'cracking_regions', 'hijama_type', 'hijama_style', 'hijama_regions',
            'therapeutic_protocol', 'therapeutic_blood_type', 'therapeutic_weight', 'therapeutic_age',
            'therapeutic_severe_regions', 'therapeutic_moderate_regions'
        ];
        foreach ($virtualFields as $field) {
            unset($data[$field]);
        }

        if (isset($data['client_id']) && isset($data['gender'])) {
            $client = \App\Models\Client::find($data['client_id']);
            if ($client) {
                $client->update(['gender' => $data['gender']]);
            }
        }

        // Validate specialist days off
        if (isset($data['sessions']) && is_array($data['sessions'])) {
            foreach ($data['sessions'] as $session) {
                $empId = $session['employee_id'] ?? null;
                if ($empId && !empty($data['date'])) {
                    $dayOff = \App\Models\SpecialistDayOff::getSpecialistDayOff($empId, $data['date'], $data['hour'] ?? null);
                    if ($dayOff) {
                        $employee = \App\Models\Employee::find($empId);
                        $empName = $employee?->name ?: 'المختص';
                        $timeInfo = $dayOff->is_full_day ? 'طوال اليوم' : ('من ' . ($dayOff->start_time ? date('h:i A', strtotime($dayOff->start_time)) : '') . ' إلى ' . ($dayOff->end_time ? date('h:i A', strtotime($dayOff->end_time)) : ''));
                        
                        \Filament\Notifications\Notification::make()
                            ->title('تعارض في موعد المختص!')
                            ->body("المختص [{$empName}] غير متاح في هذا الموعد ({$timeInfo}) بتاريخ {$data['date']}. يرجى اختيار مختص آخر.")
                            ->danger()
                            ->persistent()
                            ->send();
                        $this->halt();
                    }
                }
            }
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('completeVisit')
                ->label('✅ إتمام الجلسة')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('تأكيد إتمام الجلسة')
                ->modalDescription('هل أنت متأكد من إتمام هذه الجلسة؟ بمجرد إتمامها ستظهر كمكتملة وتُحتسب في رواتب المختصين والمشرفين.')
                ->modalSubmitActionLabel('نعم، إتمام الجلسة')
                ->visible(fn () => !$this->getRecord()->isCompleted())
                ->action(function () {
                    $this->getRecord()->markAsCompleted();
                    $this->refreshFormData(['status', 'completed_at']);

                    \Filament\Notifications\Notification::make()
                        ->title('✅ تم إتمام الجلسة بنجاح!')
                        ->body('أصبحت حالة الجلسة مكتملة وتم إدراجها في حسابات الرواتب.')
                        ->success()
                        ->send();
                }),
            Actions\Action::make('completedBadge')
                ->label('الجلسة مكتملة')
                ->icon('heroicon-m-check-badge')
                ->color('success')
                ->disabled()
                ->visible(fn () => $this->getRecord()->isCompleted()),
            Actions\ViewAction::make(),
            Actions\DeleteAction::make()
                ->visible(fn () => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist'])),
        ];
    }

    // protected function handleRecordUpdate(Model $record, array $data): Model
    // {
        
    //     if(isset($data['Sessions'])){
    //         Session::where('visit_id',$record->id)->delete();
    //         foreach ($data['Sessions'] as $session) {
    //             Session::create([
    //                 'price' => $session['price'],
    //                 'type' => $session['type'],
    //                 'employee_id' => $session['employee_id'],
    //                 'visit_id' => $record->id,
    //             ]);
    //         }
    //     }
    //     $record->update($data);

    //     return $record;
    // }

}
