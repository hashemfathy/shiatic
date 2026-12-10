<?php

namespace App\Filament\Resources\VisitResource\Pages;

use App\Filament\Resources\VisitResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewVisit extends ViewRecord
{
    protected static string $resource = VisitResource::class;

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
            Actions\EditAction::make(),
        ];
    }
}
