<?php

namespace App\Filament\Pages;

use App\Helpers\PreventivePricingHelper;
use App\Models\Setting;
use Filament\Actions\Action;
use Filament\Forms\Components\Fieldset;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class ManagePreventivePricing extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';
    protected static ?string $navigationGroup = 'الخدمات والإعدادات';
    protected static ?string $navigationLabel = 'أسعار الجلسات الوقائية';
    protected static ?string $title = 'إعدادات أسعار الجلسات الوقائية';
    protected static ?int $navigationSort = 7;

    protected static string $view = 'filament.pages.manage-preventive-pricing';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']);
    }

    public function mount(): void
    {
        $massage = PreventivePricingHelper::getMassagePricing();
        $cracking = PreventivePricingHelper::getCrackingPricing();
        $hijama = PreventivePricingHelper::getHijamaPricing();

        $this->form->fill([
            'massage' => $massage,
            'cracking' => $cracking,
            'hijama' => $hijama,
            'room_rental_price_per_minute' => (float) Setting::get('room_rental_price_per_minute', 5),
            'room_rental_duration' => (int) Setting::get('room_rental_duration', 60),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('💆‍♂️ تسعير المساج الوقائي')
                    ->description('التحكم في أسعار باقات كامل الجسم (مكثف / اقتصادي) حسب الشدة (ميديم / هارد)، وسعر ومدة التكرار الإضافي')
                    ->schema([
                        Fieldset::make('باقة كامل الجسم المكثف (Intensive)')
                            ->schema([
                                TextInput::make('massage.intensive_medium_base')
                                    ->label('السعر الأساسي - شدة ميديم')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                                TextInput::make('massage.intensive_hard_base')
                                    ->label('السعر الأساسي - شدة هارد')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                                TextInput::make('massage.intensive_base_duration')
                                    ->label('المدة الأساسية')
                                    ->numeric()
                                    ->step('0.1')
                                    ->minValue(0)
                                    ->suffix('دقيقة')
                                    ->required(),
                                TextInput::make('massage.intensive_rep_duration')
                                    ->label('مدة التكرار الإضافي')
                                    ->numeric()
                                    ->step('0.1')
                                    ->minValue(0)
                                    ->suffix('دقيقة')
                                    ->required(),
                            ])
                            ->columns(4),

                        Fieldset::make('باقة كامل الجسم الاقتصادي (Economy)')
                            ->schema([
                                TextInput::make('massage.economy_medium_base')
                                    ->label('السعر الأساسي - شدة ميديم')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                                TextInput::make('massage.economy_hard_base')
                                    ->label('السعر الأساسي - شدة هارد')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                                TextInput::make('massage.economy_base_duration')
                                    ->label('المدة الأساسية')
                                    ->numeric()
                                    ->step('0.1')
                                    ->minValue(0)
                                    ->suffix('دقيقة')
                                    ->required(),
                                TextInput::make('massage.economy_rep_duration')
                                    ->label('مدة التكرار الإضافي')
                                    ->numeric()
                                    ->step('0.1')
                                    ->minValue(0)
                                    ->suffix('دقيقة')
                                    ->required(),
                            ])
                            ->columns(4),

                        Fieldset::make('سعر التكرار (للمناطق المخصصة والتكرارات الإضافية)')
                            ->schema([
                                TextInput::make('massage.rep_price_medium')
                                    ->label('سعر التكرار - شدة ميديم')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                                TextInput::make('massage.rep_price_hard')
                                    ->label('سعر التكرار - شدة هارد')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                            ])
                            ->columns(2),
                    ]),

                Section::make('🦴 تسعير التقويم / الكيروبراكتيك الوقائي')
                    ->description('التحكم في أسعار تقويم الجسم الكامل (مكثف / اقتصادي) وسعر التكنيك الواحد للمناطق المخصصة')
                    ->schema([
                        TextInput::make('cracking.whole_body_intensive_price')
                            ->label('سعر كامل الجسم (مكثف)')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->suffix('ج.م')
                            ->required(),
                        TextInput::make('cracking.whole_body_intensive_duration')
                            ->label('مدة كامل الجسم (مكثف)')
                            ->numeric()
                            ->step('0.1')
                            ->minValue(0)
                            ->suffix('دقيقة')
                            ->required(),
                        TextInput::make('cracking.whole_body_economy_price')
                            ->label('سعر كامل الجسم (اقتصادي)')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->suffix('ج.م')
                            ->required(),
                        TextInput::make('cracking.whole_body_economy_duration')
                            ->label('مدة كامل الجسم (اقتصادي)')
                            ->numeric()
                            ->step('0.1')
                            ->minValue(0)
                            ->suffix('دقيقة')
                            ->required(),
                        TextInput::make('cracking.price_per_technique')
                            ->label('سعر التكنيك الواحد (مناطق مخصصة)')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->suffix('ج.م')
                            ->required(),
                        TextInput::make('cracking.duration_per_rep')
                            ->label('مدة كل حركة / تكرار (مناطق مخصصة)')
                            ->numeric()
                            ->step('0.05')
                            ->minValue(0)
                            ->suffix('دقيقة')
                            ->required(),
                    ])
                    ->columns(2),

                Section::make('🩸 تسعير الحجامة الوقائية (شرائح عدد الكاسات)')
                    ->description('تحديد سعر الكأس بناءً على إجمالي عدد الكاسات في الجلسة، مع المدة الأساسية ومدة كل كأس')
                    ->schema([
                        TextInput::make('hijama.base_duration')
                            ->label('المدة الأساسية للجلسة')
                            ->numeric()
                            ->step('0.5')
                            ->minValue(0)
                            ->suffix('دقيقة')
                            ->required(),
                        TextInput::make('hijama.duration_per_cup')
                            ->label('المدة المضافة لكل كأس')
                            ->numeric()
                            ->step('0.1')
                            ->minValue(0)
                            ->suffix('دقيقة')
                            ->required(),

                        Repeater::make('hijama.tiers')
                            ->label('شرائح تسعير الكأس')
                            ->schema([
                                TextInput::make('min_cups')
                                    ->label('من عدد كاسات')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->required(),
                                TextInput::make('max_cups')
                                    ->label('إلى عدد كاسات (اتركه فارغاً لـ "فأكثر")')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1)
                                    ->nullable(),
                                TextInput::make('price_per_cup')
                                    ->label('سعر الكأس الواحد')
                                    ->numeric()
                                    ->step('0.01')
                                    ->minValue(0)
                                    ->suffix('ج.م')
                                    ->required(),
                            ])
                            ->columns(3)
                            ->minItems(1)
                            ->reorderableWithButtons()
                            ->addActionLabel('➕ إضافة شريحة جديدة')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('🏠 إعدادات تسعير إيجار الغرفة')
                    ->description('تحديد سعر الدقيقة والمدة الافتراضية لحجز الغرفة للمختصين (متزامنة مع إعدادات النظام)')
                    ->schema([
                        TextInput::make('room_rental_price_per_minute')
                            ->label('سعر إيجار الغرفة للدقيقة')
                            ->numeric()
                            ->step('0.01')
                            ->minValue(0)
                            ->suffix('ج.م / دقيقة')
                            ->required(),
                        TextInput::make('room_rental_duration')
                            ->label('المدة الافتراضية لإيجار الغرفة')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->suffix('دقيقة')
                            ->required(),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $massageDefaults = PreventivePricingHelper::defaultMassagePricing();
        $massagePayload = [];
        foreach ($massageDefaults as $key => $default) {
            $massagePayload[$key] = (float) ($state['massage'][$key] ?? $default);
        }

        $crackingDefaults = PreventivePricingHelper::defaultCrackingPricing();
        $crackingPayload = [];
        foreach ($crackingDefaults as $key => $default) {
            $crackingPayload[$key] = (float) ($state['cracking'][$key] ?? $default);
        }

        $tiers = [];
        foreach (($state['hijama']['tiers'] ?? []) as $tier) {
            $tiers[] = [
                'min_cups' => (int) ($tier['min_cups'] ?? 1),
                'max_cups' => ($tier['max_cups'] === '' || $tier['max_cups'] === null) ? null : (int) $tier['max_cups'],
                'price_per_cup' => (float) ($tier['price_per_cup'] ?? 45),
            ];
        }
        usort($tiers, fn ($a, $b) => $a['min_cups'] <=> $b['min_cups']);

        $hijamaPayload = [
            'base_duration' => (float) ($state['hijama']['base_duration'] ?? 10),
            'duration_per_cup' => (float) ($state['hijama']['duration_per_cup'] ?? 1),
            'tiers' => $tiers,
        ];

        Setting::set(PreventivePricingHelper::MASSAGE_SETTING_KEY, $massagePayload);
        Setting::set(PreventivePricingHelper::CRACKING_SETTING_KEY, $crackingPayload);
        Setting::set(PreventivePricingHelper::HIJAMA_SETTING_KEY, $hijamaPayload);
        Setting::set('room_rental_price_per_minute', (float) ($state['room_rental_price_per_minute'] ?? 5));
        Setting::set('room_rental_duration', max(1, (int) ($state['room_rental_duration'] ?? 60)));

        PreventivePricingHelper::clearCache();

        Notification::make()
            ->title('تم حفظ إعدادات أسعار الجلسات الوقائية بنجاح')
            ->success()
            ->send();
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('حفظ التعديلات')
                ->submit('save'),
        ];
    }
}

