<?php

namespace App\Filament\Pages;

use App\Models\Client;
use App\Models\Session;
use App\Models\Setting;
use App\Models\Visit;
use App\Filament\Resources\SpecialistDayOffResource;
use App\Filament\Resources\VisitResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

class RoomRentalPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-home-modern';

    protected static string $view = 'filament.pages.room-rental';

    protected static ?string $title = 'إيجار غرفة للمختصين';
    protected static ?string $navigationLabel = 'إيجار غرفة';
    protected static ?string $navigationGroup = 'إدارة المواعيد والعمليات';
    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    protected function getHeaderActions(): array
    {
        return [
            Action::make('configureRoomRentalPricing')
                ->label('⚙️ إعدادات سعر إيجار الغرفة')
                ->color('warning')
                ->visible(fn (): bool => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']))
                ->fillForm(fn (): array => [
                    'room_rental_price_per_minute' => (float) Setting::get('room_rental_price_per_minute', 5),
                    'room_rental_duration' => (int) Setting::get('room_rental_duration', 60),
                ])
                ->form([
                    TextInput::make('room_rental_price_per_minute')
                        ->label('سعر حجز الغرفة للدقيقة (ج.م / دقيقة)')
                        ->numeric()
                        ->step('0.01')
                        ->minValue(0)
                        ->suffix('ج.م')
                        ->required(),
                    TextInput::make('room_rental_duration')
                        ->label('المدة الافتراضية لحجز الغرفة (بالدقائق)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->suffix('دقيقة')
                        ->required(),
                ])
                ->modalHeading('إعدادات سعر ومدة إيجار الغرفة')
                ->modalSubmitActionLabel('حفظ الإعدادات')
                ->action(function (array $data): void {
                    Setting::set('room_rental_price_per_minute', (float) ($data['room_rental_price_per_minute'] ?? 5));
                    Setting::set('room_rental_duration', max(1, (int) ($data['room_rental_duration'] ?? 60)));

                    Notification::make()
                        ->title('تم تحديث إعدادات سعر إيجار الغرفة بنجاح')
                        ->success()
                        ->send();
                }),
        ];
    }

    public function mount(): void
    {
        $defaultDuration = (int) Setting::get('room_rental_duration', 60);

        $this->form->fill([
            'duration' => $defaultDuration > 0 ? $defaultDuration : 60,
            'gender' => 'male',
            'paid_amount' => 0,
            'date' => now()->format('Y-m-d'),
            'hour' => now()->format('H:i'),
            'notes' => '',
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('معلومات ورسوم إيجار الغرفة')
                    ->schema([
                        Placeholder::make('rental_info')
                            ->label('تفاصيل الرسوم واحتساب السعر والمتبقي')
                            ->content(function (Get $get) {
                                $pricePerMinute = (float) Setting::get('room_rental_price_per_minute', 5);
                                $duration = max(1, (int) ($get('duration') ?: Setting::get('room_rental_duration', 60)));
                                $totalPrice = round($duration * $pricePerMinute, 2);
                                $paidAmount = max(0, round((float) ($get('paid_amount') ?: 0), 2));
                                $remaining = max(0, round($totalPrice - $paidAmount, 2));
                                $overpaid = max(0, round($paidAmount - $totalPrice, 2));

                                $remainingHtml = $remaining > 0
                                    ? "<div>⏳ <strong>المتبقي (آجل):</strong> <span style='color: #dc2626; font-weight: 800; font-size: 1.15rem; background: #fef2f2; padding: 0.2rem 0.65rem; border-radius: 6px; border: 1px solid #fecaca;'>{$remaining} ج.م</span></div>"
                                    : ($overpaid > 0
                                        ? "<div>➕ <strong>زيادة للمستأجر:</strong> <span style='color: #2563eb; font-weight: 800;'>{$overpaid} ج.م</span></div>"
                                        : "<div>✅ <strong>الحالة:</strong> <span style='color: #059669; font-weight: 800;'>مدفوع بالكامل</span></div>");

                                return new HtmlString("
                                    <div style='direction: rtl; font-size: 1rem; line-height: 1.8; padding: 1.25rem; background: linear-gradient(135deg, rgba(230, 126, 34, 0.08), rgba(230, 126, 34, 0.03)); border: 1px solid rgba(230, 126, 34, 0.25); border-right: 5px solid #ff9d42; border-radius: 10px;'>
                                        <div style='display: flex; flex-wrap: wrap; gap: 1.5rem; align-items: center;'>
                                            <div>⏱️ <strong>مدة الحجز:</strong> <span style='color: #d97706; font-weight: bold;'>{$duration} دقيقة</span></div>
                                            <div>🏷️ <strong>سعر الدقيقة:</strong> <span style='color: #2563eb; font-weight: bold;'>{$pricePerMinute} ج.م / دقيقة</span></div>
                                            <div>💰 <strong>إجمالي الإيجار:</strong> <span style='color: #059669; font-weight: 800; font-size: 1.15rem; background: #ecfdf5; padding: 0.2rem 0.65rem; border-radius: 6px; border: 1px solid #a7f3d0;'>{$totalPrice} ج.م</span></div>
                                            <div>💵 <strong>المدفوع الآن:</strong> <span style='color: #0f766e; font-weight: 800;'>{$paidAmount} ج.م</span></div>
                                            {$remainingHtml}
                                        </div>
                                        <div style='font-size: 0.88rem; color: #6b7280; margin-top: 0.5rem;'>
                                            * يتم احتساب السعر تلقائياً بناءً على مدة الحجز وسعر الدقيقة المحدد في الإعدادات ({$pricePerMinute} ج.م × {$duration} دقيقة).
                                        </div>
                                    </div>
                                ");
                            })
                            ->columnSpanFull(),

                        Select::make('gender')
                            ->label('الجنس')
                            ->options([
                                'male' => 'ذكر',
                                'female' => 'أنثى',
                            ])
                            ->default('male')
                            ->required()
                            ->helperText('يُستخدم لتطبيق الحد الأقصى المتزامن لحجوزات الرجال والسيدات'),

                        TextInput::make('duration')
                            ->label('مدة حجز الغرفة (بالدقائق)')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->default(fn () => (int) Setting::get('room_rental_duration', 60))
                            ->live(debounce: 300)
                            ->helperText('أدخل المدة بالدقائق ليتم احتساب السعر فورياً'),

                        TextInput::make('paid_amount')
                            ->label('المبلغ المدفوع حالياً (ج.م)')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->suffix('ج.م')
                            ->live(debounce: 300)
                            ->helperText('اتركه 0 إذا كان الدفع مؤجلاً لآخر الشهر، أو أدخل المبلغ المدفوع (جزئي أو كلي)'),

                        DatePicker::make('date')
                            ->label('تاريخ حجز الغرفة')
                            ->required()
                            ->minDate(now()->toDateString())
                            ->default(now()->toDateString()),

                        TimePicker::make('hour')
                            ->label('وقت / ساعة البدء')
                            ->required()
                            ->default(now()->format('H:i')),
                    ])
                    ->columns(3),

                Section::make('ملاحظات إضافية')
                    ->schema([
                        Textarea::make('notes')
                            ->label('ملاحظات عامة حول إيجار الغرفة')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    public function create(): void
    {
        $data = $this->form->getState();
        $user = auth()->user();
        $specialistName = $user?->name ?: 'المختص';
        $specialistPhone = $user?->phone ?? '01000000000';
        $gender = in_array($data['gender'] ?? 'male', ['male', 'female'], true) ? $data['gender'] : 'male';
        $genderLabel = $gender === 'female' ? 'أنثى' : 'ذكر';

        // 1. Find or create client for the specialist so the visit is booked in their name
        $client = Client::firstOrCreate(
            ['name' => trim($specialistName)],
            [
                'phone' => $specialistPhone,
                'gender' => $gender,
                'code' => (string) now()->timestamp,
            ]
        );

        $duration = max(1, (int) ($data['duration'] ?? Setting::get('room_rental_duration', 60)));
        $pricePerMinute = (float) Setting::get('room_rental_price_per_minute', 5);
        $price = round($duration * $pricePerMinute, 2);

        $paidAmount = max(0, round((float) ($data['paid_amount'] ?? 0), 2));
        $dueFrom = max(0, round($price - $paidAmount, 2));
        $dueTo = max(0, round($paidAmount - $price, 2));

        $hourStr = $data['hour'];
        $parts = explode(':', (string) $hourStr);
        $hourFloat = count($parts) >= 2 ? (float) $parts[0] + ((float) $parts[1] / 60) : (float) $hourStr;
        $startMin = \App\Http\Controllers\BookingController::timeToMinutes($data['hour']);

        // Check concurrent capacity before booking using selected gender
        $attendeeGenders = [[
            'gender' => $gender,
            'duration' => $duration,
        ]];

        $bookingController = new \App\Http\Controllers\BookingController();
        if (!$bookingController->isSlotAvailable($data['date'], $attendeeGenders, $startMin, $duration)) {
            Notification::make()
                ->title('عذراً، هذا الوقت غير متاح')
                ->body('تم تجاوز الحد الأقصى للجلسات المتزامنة في هذا الوقت وفقاً لإعدادات النظام.')
                ->danger()
                ->send();
            return;
        }

        $complaint = "إيجار غرفة [المختص: {$specialistName}] | الجنس: {$genderLabel} | المدة: {$duration} دقيقة ({$pricePerMinute} ج.م/دقيقة)";

        $notesList = [
            "1. {$specialistName} ({$genderLabel}) - هاتف: {$specialistPhone}",
        ];

        if ($dueFrom > 0) {
            $notesList[] = "حالة الدفع: مدفوع {$paidAmount} ج.م | متبقي آجل {$dueFrom} ج.م";
        } else {
            $notesList[] = "حالة الدفع: مدفوع بالكامل ({$paidAmount} ج.م)";
        }

        if (!empty($data['notes'])) {
            $notesList[] = "ملاحظات إضافية: " . $data['notes'];
        }

        // 2. Create the Visit of type 'حجز غرفة' in specialist name
        $visit = Visit::create([
            'client_id' => $client->id,
            'type' => 'حجز غرفة',
            'complaint' => $complaint,
            'price' => $price,
            'date' => $data['date'],
            'hour' => $hourFloat,
            'notes' => implode("\n", $notesList),
            'paid' => $paidAmount,
            'cash_paid' => $paidAmount,
            'kashier_paid' => 0,
            'due_from' => $dueFrom,
            'due_to' => $dueTo,
            'numbness' => 'لا يوجد',
        ]);

        // 3. Create Session with specialist employee if found
        $empId = SpecialistDayOffResource::getCurrentEmployeeId();
        if ($empId) {
            Session::create([
                'visit_id' => $visit->id,
                'employee_id' => $empId,
                'type' => 'حجز غرفة',
                'price' => $price,
            ]);
        }

        $paymentMsg = $dueFrom > 0
            ? "المدفوع: {$paidAmount} ج.م | المتبقي (آجل): {$dueFrom} ج.م"
            : "مدفوع بالكامل ({$paidAmount} ج.م)";

        Notification::make()
            ->title('تم تسجيل حجز الغرفة بنجاح')
            ->body("زيارة #{$visit->id} باسم [{$specialistName}] ({$genderLabel}) | الإجمالي: {$price} ج.م | {$paymentMsg}")
            ->success()
            ->send();

        $this->redirect(VisitResource::getUrl('index'));
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('create')
                ->label('تأكيد حجز الغرفة')
                ->submit('create'),
        ];
    }

    public static function canAccess(): bool
    {
        $type = auth()->user()?->type;
        return in_array($type, ['admin', 'specialist', 'sr.specialist']);
    }
}
