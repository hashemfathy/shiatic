<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VisitResource\Pages;
use App\Filament\Resources\VisitResource\RelationManagers;
use App\Models\Visit;
use App\Models\Employee;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class VisitResource extends Resource
{
    protected static ?string $model = Visit::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Hidden::make('request_id'),
                
                // Section 1: Basic Info (Only name, gender, date, hour)
                Forms\Components\Section::make('بيانات العميل والزيارة الأساسية')
                    ->schema([
                        Forms\Components\Select::make('client_id')
                            ->relationship(name: 'client', titleAttribute: 'name')->getOptionLabelFromRecordUsing(fn ($record, ?Visit $visitRecord) => ($visitRecord?->request && $visitRecord->client_id == $record->id && !empty($visitRecord->request->name)) ? $visitRecord->request->name : $record->name)
                            ->required()
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $client = \App\Models\Client::find($state);
                                if ($client) {
                                    $set('gender', $client->gender);
                                    $discount = [
                                        "A+" => 100,
                                        "A" => 50,
                                        "B" => 25,
                                        "C" => 10,
                                        "D" => 0,
                                    ];
                                    $set('discount_percentage', (int)($discount[$client->type ?? 'D']));
                                    self::updateVisitTotals($set, $get);
                                }
                            }),
                        
                        Forms\Components\Select::make('gender')
                            ->label('الجنس')
                            ->options([
                                'male' => 'ذكر',
                                'female' => 'أنثى',
                            ])
                            ->required()
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?Visit $record) {
                                if ($record) {
                                    if ($record->type === 'حجز غرفة' && !empty($record->notes)) {
                                        if (str_contains($record->notes, '(أنثى)')) {
                                            $set('gender', 'female');
                                            return;
                                        }
                                        if (str_contains($record->notes, '(ذكر)')) {
                                            $set('gender', 'male');
                                            return;
                                        }
                                    }
                                    if ($record->client) {
                                        $set('gender', $record->request?->gender ?: $record->client->gender);
                                    }
                                }
                            }),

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

                        Forms\Components\Placeholder::make('status_badge_display')
                            ->label('حالة الجلسة')
                            ->content(function (?Visit $record) {
                                if (!$record) {
                                    return new \Illuminate\Support\HtmlString('<span style="background:#f59e0b;color:#fff;padding:4px 12px;border-radius:9999px;font-weight:bold;font-size:0.85rem;">⏳ قيد التنفيذ</span>');
                                }
                                if ($record->isCompleted()) {
                                    $timeStr = $record->completed_at ? ' (' . $record->completed_at->format('d-m-Y h:i A') . ')' : '';
                                    return new \Illuminate\Support\HtmlString('<span style="background:#10b981;color:#fff;padding:6px 14px;border-radius:9999px;font-weight:bold;font-size:0.9rem;">✅ مكتملة' . e($timeStr) . '</span>');
                                }
                                return new \Illuminate\Support\HtmlString('<span style="background:#f59e0b;color:#fff;padding:6px 14px;border-radius:9999px;font-weight:bold;font-size:0.9rem;">⏳ غير مكتملة (قيد التنفيذ)</span>');
                            }),
                    ])->columns(2),

                // Section 2: Visit Details (Allow editing complaint & notes)
                Forms\Components\Section::make('تفاصيل الزيارة')
                    ->schema([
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
                                    self::updateTherapeuticVisitTotals($set, $get);
                                } else {
                                    self::updateSessionRepeaterPrices($set, $get);
                                }
                            }),
                        Forms\Components\Select::make('numbness')
                            ->label('هل يوجد تنميل أو خدر بالقدمين أو اليدين؟')
                            ->options([
                                'لا يوجد' => 'لا يوجد تنميل أو خدر',
                                'نعم، في القدمين' => 'نعم، في القدمين',
                                'نعم، في اليدين' => 'نعم، في اليدين',
                                'نعم، في القدمين واليدين' => 'نعم، في القدمين واليدين',
                            ])
                            ->default('لا يوجد')
                            ->visible(fn (callable $get, ?Visit $record) => in_array($get('type') ?? $record?->type ?? $record?->request?->booking_type, ['علاجية', 'موعد مع مختص'])),
                        Forms\Components\Textarea::make('complaint')
                            ->label('الشكوى / تفاصيل الخدمة')
                            ->required()
                            ->rows(3),
                        Forms\Components\Textarea::make('notes')
                            ->label('الملاحظات')
                            ->rows(3),
                    ])->columns(1),

                // Group Booking Members Section
                Forms\Components\Section::make('👥 أفراد المجموعة والمرافقين (Group Members)')
                    ->collapsible()
                    ->collapsed(false)
                    ->visible(fn (callable $get, ?Visit $record) => ($record?->request && ($record->request->parent_id || $record->request->children()->exists())) || ($get('request_id') && \App\Models\Request::where('id', $get('request_id'))->where(fn ($q) => $q->whereNotNull('parent_id')->orWhereHas('children'))->exists()))
                    ->schema([
                        Forms\Components\Placeholder::make('visit_group_members_list')
                            ->label('')
                            ->content(function (callable $get, ?Visit $record) {
                                $requestId = $record?->request_id ?? $get('request_id');
                                if (!$requestId) return '-';
                                $req = \App\Models\Request::with(['parent', 'children'])->find($requestId);
                                if (!$req) return '-';
                                
                                $leader = $req->parent_id ? $req->parent : $req;
                                if (!$leader) return '-';
                                $members = collect([$leader])->concat($leader->children);
                                
                                $html = '<div style="line-height: 1.6; font-size: 0.95rem; direction: rtl; text-align: right;">';
                                foreach ($members as $member) {
                                    $isCurrent = $member->id === $req->id;
                                    $style = $isCurrent ? 'font-weight: bold; background: #3f3f46; border-right: 4px solid #ff9d42;' : 'background: #27272a; border-right: 4px solid #71717a;';
                                    $html .= "<div style=\"margin-bottom: 0.5rem; padding: 0.75rem; {$style} border-radius: 6px; color: #fff;\">";
                                    $priceText = auth()->user()?->type === 'admin' ? " | السعر: " . e($member->total_price) . " ج.م" : "";
                                    $html .= "👤 " . e($member->name) . " | الخدمة: " . e($member->service_type ?: 'غير محدد') . $priceText;
                                    if ($member->id === $leader->id) {
                                        $html .= " <span style=\"background: #d97706; padding: 2px 6px; border-radius: 4px; font-size: 0.75rem; margin-right: 5px;\">قائد المجموعة</span>";
                                    }
                                    if ($isCurrent) {
                                        $html .= " <span style=\"background: #15803d; padding: 2px 6px; border-radius: 4px; font-size: 0.75rem; margin-right: 5px;\">الزيارة الحالية</span>";
                                    }
                                    $html .= '</div>';
                                }
                                $html .= '</div>';
                                return new \Illuminate\Support\HtmlString($html);
                            })
                    ])
                    ->columnSpanFull(),

                // Section 3: Booking Prices & Techniques (Read-only dynamic section)
                Forms\Components\Section::make('أسعار خدمات الحجز والتكنيكات')
                    ->label(fn () => auth()->user()?->type === 'admin' ? 'أسعار خدمات الحجز والتكنيكات' : 'تكنيكات الحجز')
                    ->visible(fn (callable $get, ?Visit $record) => ($record?->request_id !== null || $get('request_id') !== null))
                    ->schema([
                        Forms\Components\Placeholder::make('booking_prices_techniques')
                            ->label('')
                            ->content(function (callable $get, ?Visit $record) {
                                $requestId = $record?->request_id ?? $get('request_id');
                                $request = $requestId ? \App\Models\Request::find($requestId) : null;
                                $isTherapeutic = ($get('type') === 'علاجية' || $record?->type === 'علاجية' || ($request && $request->booking_type === 'علاجية'));

                                $allowedServices = self::getSpecialistAssignedServices($get, $record);

                                if ($allowedServices !== null && empty($allowedServices)) {
                                    return new \Illuminate\Support\HtmlString("
                                        <div style='background: #1e293b; border: 1px dashed #475569; border-radius: 12px; padding: 1.5rem; text-align: center; color: #94a3b8; font-size: 1rem; margin: 10px 0; direction: rtl;'>
                                            🔒 لا توجد جلسات موكل بها لحسابك في هذه الزيارة لعرض تكنيكاتها.
                                        </div>
                                    ");
                                }

                                if ($isTherapeutic) {
                                    $protocol = $get('therapeutic_protocol') ?: 'intensive';
                                    $bloodType = $get('therapeutic_blood_type') ?: 'O';
                                    $weight = (float)($get('therapeutic_weight') ?: 75);
                                    $age = (int)($get('therapeutic_age') ?: 30);
                                    $severe = (array)($get('therapeutic_severe_regions') ?: []);
                                    $moderate = (array)($get('therapeutic_moderate_regions') ?: []);
                                    $isUrgent = (bool)($get('is_urgent') ?: ($request?->is_urgent ?? false));
                                    $couponCode = $get('coupon_code') ?? $record?->coupon_code;
                                    $couponDiscount = (float)($get('coupon_discount') ?? $record?->coupon_discount ?? 0);

                                    $calc = \App\Helpers\TherapeuticMassageHelper::buildTherapeuticDescription(
                                        $protocol,
                                        $bloodType,
                                        $weight,
                                        $age,
                                        $severe,
                                        $moderate,
                                        $isUrgent,
                                        $couponCode,
                                        $couponDiscount
                                    );

                                    $massagePrice = $calc['massage']['total_price'] ?? 0;
                                    $massageDuration = $calc['massage']['duration'] ?? 0;
                                    $crackingPrice = $calc['chiro']['total_price'] ?? 0;
                                    $crackingDuration = $calc['chiro']['duration'] ?? 0;
                                    $urgentFee = $calc['urgent_fee'] ?? 0;
                                    $finalPrice = $calc['total_price'] ?? 0;
                                    $finalDuration = (int)round($massageDuration + $crackingDuration);

                                    $urgentFeeBox = '';
                                    if ($urgentFee > 0) {
                                        $urgentFeeBox = "
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #ff8c00; font-size: 0.85rem; margin-bottom: 0.25rem;'>🔥 رسوم مستعجل</div>
                                                <div style='color: #ff9d42; font-size: 1.25rem; font-weight: bold;'>{$urgentFee} EGP</div>
                                            </div>
                                        ";
                                    }

                                    $couponBox = '';
                                    if ($couponDiscount > 0) {
                                        $couponBox = "
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #10b981; font-size: 0.85rem; margin-bottom: 0.25rem;'>🎟️ كوبون ({$couponCode})</div>
                                                <div style='color: #10b981; font-size: 1.25rem; font-weight: bold;'>-{$couponDiscount} EGP</div>
                                            </div>
                                        ";
                                    }

                                    $pricingHtml = '';
                                    if (auth()->user()?->type === 'admin') {
                                        $pricingHtml = "
                                            <div style='display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;'>
                                                <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                    <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>💆‍♂️ المساج العلاجي</div>
                                                    <div style='color: #ff9d42; font-size: 1.25rem; font-weight: bold;'>{$massagePrice} EGP</div>
                                                    <div style='color: #38bdf8; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة: {$massageDuration} دقيقة</div>
                                                </div>
                                                <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                    <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>⚡ الكيروبراكتيك العلاجي</div>
                                                    <div style='color: #a855f7; font-size: 1.25rem; font-weight: bold;'>{$crackingPrice} EGP</div>
                                                    <div style='color: #38bdf8; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة: {$crackingDuration} دقيقة</div>
                                                </div>
                                                {$urgentFeeBox}
                                                {$couponBox}
                                                <div style='background: #0f172a; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1); text-align: center;'>
                                                    <div style='color: #e2e8f0; font-size: 0.85rem; margin-bottom: 0.25rem;'>💰 الإجمالي بعد الخصم</div>
                                                    <div style='color: #38bdf8; font-size: 1.25rem; font-weight: bold;'>{$finalPrice} EGP</div>
                                                    <div style='color: #22c55e; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة الكلية: {$finalDuration} دقيقة</div>
                                                </div>
                                            </div>
                                        ";
                                    } else {
                                        $durationBoxes = '';
                                        $myDuration = 0;
                                        if ($allowedServices === null || in_array('massage', $allowedServices)) {
                                            $myDuration += $massageDuration;
                                            $durationBoxes .= "
                                                <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                    <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>💆‍♂️ مدة المساج العلاجي</div>
                                                    <div style='color: #38bdf8; font-size: 1.25rem; font-weight: bold;'>{$massageDuration} دقيقة</div>
                                                </div>
                                            ";
                                        }
                                        if ($allowedServices === null || in_array('cracking', $allowedServices)) {
                                            $myDuration += $crackingDuration;
                                            $durationBoxes .= "
                                                <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                    <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>⚡ مدة الكيروبراكتيك</div>
                                                    <div style='color: #a855f7; font-size: 1.25rem; font-weight: bold;'>{$crackingDuration} دقيقة</div>
                                                </div>
                                            ";
                                        }
                                        $totalDurationLabel = ($allowedServices === null) ? '⏱️ المدة الكلية' : '⏱️ مدة الجلسات الموكل بها';
                                        $durationBoxes .= "
                                            <div style='background: #0f172a; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1); text-align: center;'>
                                                <div style='color: #e2e8f0; font-size: 0.85rem; margin-bottom: 0.25rem;'>{$totalDurationLabel}</div>
                                                <div style='color: #22c55e; font-size: 1.25rem; font-weight: bold;'>{$myDuration} دقيقة</div>
                                            </div>
                                        ";

                                        $pricingHtml = "
                                            <div style='display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;'>
                                                {$durationBoxes}
                                            </div>
                                        ";
                                    }

                                    $techniquesTable = \App\Helpers\TherapeuticMassageHelper::renderTherapeuticTechniquesForForm($get, $record, $allowedServices);
                                    $techniquesHtml = $techniquesTable instanceof \Illuminate\Contracts\Support\Htmlable
                                        ? $techniquesTable->toHtml()
                                        : $techniquesTable;

                                    return new \Illuminate\Support\HtmlString("
                                        <div style='direction: rtl; text-align: right;'>
                                            {$pricingHtml}
                                            {$techniquesHtml}
                                        </div>
                                    ");
                                }

                                if (!$request) return 'لا توجد تفاصيل حجز.';

                                $parsedDesc = \App\Filament\Resources\RequestResource::parseDescription($request->description ?? '');

                                $liveCrackingType = $get('cracking_type') ?: ($parsedDesc['cracking_type'] ?? 'none');
                                $liveCrackingStyle = $get('cracking_style') ?: ($parsedDesc['cracking_style'] ?? 'intensive');
                                $liveCrackingRegions = (array)($get('cracking_regions') ?: ($parsedDesc['cracking_regions'] ?? []));
                                if ($liveCrackingType === 'none' && !empty($liveCrackingRegions)) {
                                    $liveCrackingType = 'regions';
                                }

                                $liveMassageRegions = (array)($get('massage_regions') ?: ($parsedDesc['massage_regions'] ?? []));
                                $livePackages = (array)($get('packages') ?: ($request->packages ?? $parsedDesc['packages'] ?? []));
                                $liveMassageStyle = $get('massage_style') ?: ($parsedDesc['massage_style'] ?? 'intensive');
                                $liveMassageIntensity = $get('massage_intensity') ?: ($parsedDesc['massage_intensity'] ?? 'medium');

                                $liveRecord = (object)[
                                    'booking_type' => 'وقائية',
                                    'packages' => $livePackages,
                                    'massage_regions' => $liveMassageRegions,
                                    'massage_style' => $liveMassageStyle,
                                    'massage_intensity' => $liveMassageIntensity,
                                    'cracking_type' => $liveCrackingType,
                                    'cracking_style' => $liveCrackingStyle,
                                    'cracking_regions' => $liveCrackingRegions,
                                    'hijama_type' => $get('hijama_type') ?: ($parsedDesc['hijama_type'] ?? 'none'),
                                    'hijama_style' => $get('hijama_style') ?: ($parsedDesc['hijama_style'] ?? 'intensive'),
                                    'hijama_regions' => (array)($get('hijama_regions') ?: ($parsedDesc['hijama_regions'] ?? [])),
                                    'is_urgent' => (bool)($get('is_urgent') ?: ($request->is_urgent ?? false)),
                                ];

                                $basePrices = \App\Helpers\MassageHelper::calculateServiceBasePrices($liveRecord);
                                $massagePrice = $basePrices['massage'] ?? 0;
                                $crackingPrice = $basePrices['cracking'] ?? 0;
                                $hijamaPrice = $basePrices['hijama'] ?? 0;
                                
                                $durationPricing = \App\Filament\Resources\RequestResource::calculatePricingAndDuration($liveRecord);
                                $massageDuration = $durationPricing['massage_duration'] ?? 0;
                                $crackingDuration = $durationPricing['cracking_duration'] ?? 0;
                                $hijamaDuration = $durationPricing['hijama_duration'] ?? 0;
                                $finalDuration = (int)round($durationPricing['total_duration'] ?? 0);

                                $urgentFee = $liveRecord->is_urgent ? (int)\App\Models\Setting::get('urgent_booking_fee', 200) : 0;
                                $totalBase = array_sum($basePrices) + $urgentFee;

                                $discount = (float)($get('discount_percentage') ?? 0);
                                $couponDiscount = (float)($get('coupon_discount') ?? $record?->coupon_discount ?? 0);
                                $finalPrice = max(0, $totalBase - ($totalBase * ($discount / 100)) - $couponDiscount);

                                // Render pricing sections
                                $urgentFeeBox = '';
                                if ($urgentFee > 0) {
                                    $urgentFeeBox = "
                                        <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                            <div style='color: #ff8c00; font-size: 0.85rem; margin-bottom: 0.25rem;'>🔥 رسوم مستعجل</div>
                                            <div style='color: #ff9d42; font-size: 1.25rem; font-weight: bold;'>{$urgentFee} EGP</div>
                                        </div>
                                    ";
                                }

                                $couponBox = '';
                                if ($couponDiscount > 0) {
                                    $couponCode = $get('coupon_code') ?? $record?->coupon_code ?? 'خصم الكوبون';
                                    $couponBox = "
                                        <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                            <div style='color: #10b981; font-size: 0.85rem; margin-bottom: 0.25rem;'>🎟️ كوبون ({$couponCode})</div>
                                            <div style='color: #10b981; font-size: 1.25rem; font-weight: bold;'>-{$couponDiscount} EGP</div>
                                        </div>
                                    ";
                                }

                                $pricingHtml = '';
                                if (auth()->user()?->type === 'admin') {
                                    $massageDurationText = $massageDuration > 0 ? "<div style='color: #38bdf8; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة: {$massageDuration} دقيقة</div>" : "";
                                    $crackingDurationText = $crackingDuration > 0 ? "<div style='color: #38bdf8; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة: {$crackingDuration} دقيقة</div>" : "";
                                    $hijamaDurationText = $hijamaDuration > 0 ? "<div style='color: #38bdf8; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة: {$hijamaDuration} دقيقة</div>" : "";

                                    $pricingHtml = "
                                        <div style='display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;'>
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>💆‍♂️ سعر المساج</div>
                                                <div style='color: #ff9d42; font-size: 1.25rem; font-weight: bold;'>{$massagePrice} EGP</div>
                                                {$massageDurationText}
                                            </div>
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>⚡ سعر التقويم</div>
                                                <div style='color: #a855f7; font-size: 1.25rem; font-weight: bold;'>{$crackingPrice} EGP</div>
                                                {$crackingDurationText}
                                            </div>
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>🏺 سعر الحجامة</div>
                                                <div style='color: #22c55e; font-size: 1.25rem; font-weight: bold;'>{$hijamaPrice} EGP</div>
                                                {$hijamaDurationText}
                                            </div>
                                            {$urgentFeeBox}
                                            {$couponBox}
                                            <div style='background: #0f172a; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1); text-align: center;'>
                                                <div style='color: #e2e8f0; font-size: 0.85rem; margin-bottom: 0.25rem;'>💰 الإجمالي بعد الخصم</div>
                                                <div style='color: #38bdf8; font-size: 1.25rem; font-weight: bold;'>{$finalPrice} EGP</div>
                                                <div style='color: #22c55e; font-size: 0.85rem; margin-top: 0.35rem; font-weight: 600;'>⏱️ المدة الكلية: {$finalDuration} دقيقة</div>
                                            </div>
                                        </div>
                                    ";
                                } else {
                                    $durationBoxes = '';
                                    $myDuration = 0;
                                    if (($allowedServices === null || in_array('massage', $allowedServices)) && $massageDuration > 0) {
                                        $myDuration += $massageDuration;
                                        $durationBoxes .= "
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>💆‍♂️ مدة المساج</div>
                                                <div style='color: #38bdf8; font-size: 1.25rem; font-weight: bold;'>{$massageDuration} دقيقة</div>
                                            </div>
                                        ";
                                    }
                                    if (($allowedServices === null || in_array('cracking', $allowedServices)) && $crackingDuration > 0) {
                                        $myDuration += $crackingDuration;
                                        $durationBoxes .= "
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>⚡ مدة التقويم</div>
                                                <div style='color: #a855f7; font-size: 1.25rem; font-weight: bold;'>{$crackingDuration} دقيقة</div>
                                            </div>
                                        ";
                                    }
                                    if (($allowedServices === null || in_array('hijama', $allowedServices)) && $hijamaDuration > 0) {
                                        $myDuration += $hijamaDuration;
                                        $durationBoxes .= "
                                            <div style='background: #1e293b; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); text-align: center;'>
                                                <div style='color: #94a3b8; font-size: 0.85rem; margin-bottom: 0.25rem;'>🏺 مدة الحجامة</div>
                                                <div style='color: #22c55e; font-size: 1.25rem; font-weight: bold;'>{$hijamaDuration} دقيقة</div>
                                            </div>
                                        ";
                                    }
                                    $totalDurationLabel = ($allowedServices === null) ? '⏱️ المدة الكلية' : '⏱️ مدة الجلسات الموكل بها';
                                    $durationBoxes .= "
                                        <div style='background: #0f172a; padding: 1rem; border-radius: 12px; border: 1px solid rgba(255,255,255,0.1); text-align: center;'>
                                            <div style='color: #e2e8f0; font-size: 0.85rem; margin-bottom: 0.25rem;'>{$totalDurationLabel}</div>
                                            <div style='color: #22c55e; font-size: 1.25rem; font-weight: bold;'>{$myDuration} دقيقة</div>
                                        </div>
                                    ";

                                    $pricingHtml = "
                                        <div style='display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;'>
                                            {$durationBoxes}
                                        </div>
                                    ";
                                }

                                $techniquesHtml = '';
                                $showMassage = ($allowedServices === null || in_array('massage', $allowedServices));
                                $showCracking = ($allowedServices === null || in_array('cracking', $allowedServices));

                                if ($showMassage && ($massagePrice > 0 || in_array('intensive', (array)$livePackages) || in_array('economy', (array)$livePackages) || !empty($liveMassageRegions) || str_contains($request->service_type ?? '', 'مساج') || str_contains($request->description ?? '', 'المساج'))) {
                                    $mStyle = in_array('intensive', (array)$livePackages) ? 'intensive' : (in_array('economy', (array)$livePackages) ? 'economy' : $liveMassageStyle);
                                    $mIsFullBody = in_array('intensive', (array)$livePackages) || in_array('economy', (array)$livePackages);
                                    $techniquesTable = \App\Helpers\MassageHelper::generateTechniquesHtml($mStyle, $liveMassageIntensity, $liveMassageRegions, $mIsFullBody);
                                    $techniquesHtml .= $techniquesTable instanceof \Illuminate\Contracts\Support\Htmlable
                                        ? $techniquesTable->toHtml()
                                        : $techniquesTable;
                                }

                                if ($showCracking && ($crackingPrice > 0 || $liveCrackingType !== 'none' || str_contains($request->service_type ?? '', 'تقويم') || str_contains($request->description ?? '', 'التقويم'))) {
                                    $cIsFullBody = ($liveCrackingType === 'whole_body');
                                    $crackingTable = \App\Helpers\CrackingHelper::generateTechniquesHtml($liveCrackingStyle, $liveCrackingRegions, $cIsFullBody);
                                    $techniquesHtml .= $crackingTable instanceof \Illuminate\Contracts\Support\Htmlable
                                        ? $crackingTable->toHtml()
                                        : $crackingTable;
                                }

                                if (empty(trim($techniquesHtml))) {
                                    if ($allowedServices !== null) {
                                        $techniquesHtml = "
                                            <div style='background: #0f172a; border: 1px dashed #475569; border-radius: 10px; padding: 1.5rem; text-align: center; color: #94a3b8; font-size: 0.95rem; margin-top: 10px; direction: rtl;'>
                                                🔒 الجلسة الموكل بها لحسابك لا تتضمن جدول تكنيكات.
                                            </div>
                                        ";
                                    }
                                }

                                return new \Illuminate\Support\HtmlString("
                                    <div style='direction: rtl; text-align: right;'>
                                        {$pricingHtml}
                                        {$techniquesHtml}
                                    </div>
                                ");
                            })
                    ])
                    ->columnSpanFull(),

                // Body Maps & Region Details (Chiropractic & Massage only; live calculation)
                ...self::getBodyMapFormSections(true),


                // Section 6: Sessions Repeater
                Forms\Components\Section::make('جلسات الزيارة والمختصين (Sessions & Specialists)')
                    ->schema([
                        Forms\Components\Repeater::make('Sessions')
                            ->relationship('sessions')
                            ->deletable(fn () => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']))
                            ->addable(fn () => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']))
                            ->reorderable(fn () => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']))
                            ->reactive()
                            ->afterStateUpdated(function (callable $set, callable $get) {
                                self::updateVisitTotals($set, $get);
                            })
                            ->schema([
                                Forms\Components\Select::make('type')
                                    ->label('نوع الخدمة')
                                    ->options(fn ($state) => self::getSessionTypeOptions($state))
                                    ->searchable()
                                    ->required()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        $type = $get('type');
                                        if (self::isUnitService($type)) {
                                            $qty = (float) ($get('time_or_num') ?: 1);
                                            if ($qty <= 0) {
                                                $qty = 1;
                                            }
                                            $set('time_or_num', $qty);
                                            $price = self::calculateUnitServicePrice($type, $qty);
                                        } else {
                                            $timeOrNum = 1;
                                            $price = self::calculateSessionPrice($get, $type, $timeOrNum);
                                        }
                                        $set('price', $price);
                                        self::updateVisitTotals($set, $get);
                                    }),

                                Forms\Components\TextInput::make('time_or_num')
                                    ->label(fn (callable $get) => self::getUnitQuantityLabel($get('type')))
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(1)
                                    ->visible(fn (callable $get) => self::requiresQuantityInput($get('type')))
                                    ->required(fn (callable $get) => self::requiresQuantityInput($get('type')))
                                    ->dehydrated(true)
                                    ->live(debounce: 300)
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        $type = $get('type');
                                        if (self::isUnitService($type)) {
                                            $qty = (float) ($state ?: 0);
                                            $price = self::calculateUnitServicePrice($type, $qty);
                                            $set('price', $price);
                                            self::updateVisitTotals($set, $get);
                                        }
                                    }),

                                Forms\Components\Select::make('employee_id')
                                    ->label('المختص المعالج')
                                    ->relationship('employee', 'name')
                                    ->reactive()
                                    ->options(fn (callable $get) => self::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour')))
                                    ->disableOptionWhen(function (string $value, callable $get) {
                                        $parentDate = $get('../../date');
                                        $parentHour = $get('../../hour');
                                        if (!$parentDate) return false;
                                        return (bool)\App\Models\SpecialistDayOff::getSpecialistDayOff($value, $parentDate, $parentHour);
                                    })
                                    ->required(),

                                Forms\Components\Select::make('supervisor_id')
                                    ->label('المشرف (اختياري)')
                                    ->relationship('supervisor', 'name')
                                    ->searchable()
                                    ->nullable()
                                    ->placeholder('بدون مشرف')
                                    ->options(fn (callable $get) => self::getEmployeeAvailabilityOptions($get('../../date'), $get('../../hour'))),

                                Forms\Components\TextInput::make('price')
                                    ->label('السعر')
                                    ->numeric()
                                    ->step('0.01')
                                    ->prefix('EGP')
                                    ->hint(fn () => self::getPriceUpdatingHint())
                                    ->live(debounce: 300)
                                    ->hidden(fn () => auth()->user()?->type !== 'admin')
                                    ->dehydrated(true)
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        self::updateVisitTotals($set, $get);
                                    })
                                    ->afterStateHydrated(function ($state, callable $set, callable $get, ?\Illuminate\Database\Eloquent\Model $record) {
                                        if (!$state || $state == 0) {
                                            $type = $get('type');
                                            $timeOrNum = (float) ($get('time_or_num') ?: 1);
                                            $price = self::calculateSessionPrice($get, $type, $timeOrNum, $record);
                                            if ($price > 0) {
                                                $set('price', $price);
                                            }
                                        }
                                    }),
                            ])->columns(['default' => 1, 'md' => 2, 'lg' => 5])->columnSpan('full')
                    ])->columnSpanFull(),

                // Section 7: Accounts & Finance
                Forms\Components\Section::make('الحسابات والمالية')
                    ->visible(fn () => !in_array(auth()->user()?->type, ['specialist', 'sr.specialist']))
                    ->schema([
                        Forms\Components\TextInput::make('price')
                            ->label('السعر النهائي (بعد الخصم)')
                            ->readOnly()
                            ->numeric()
                            ->prefix('EGP')
                            ->hint(fn () => self::getPriceUpdatingHint())
                            ->reactive(),

                        Forms\Components\TextInput::make('kashier_paid')
                            ->label('المدفوع عبر كاشير (EGP)')
                            ->numeric()
                            ->default(0)
                            ->prefix('EGP')
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?Visit $record) {
                                if ($record && ($state === null || (float)$state == 0) && (float)($record->cash_paid ?? 0) == 0) {
                                    $set('kashier_paid', $record->getEffectiveKashierAmount());
                                }
                            })
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $kashier = (float) ($state ?: 0);
                                $cash = (float) ($get('cash_paid') ?: 0);
                                $set('paid', round($kashier + $cash, 2));
                                self::updateVisitTotals($set, $get);
                            }),

                        Forms\Components\TextInput::make('cash_paid')
                            ->label('المدفوع كاش (EGP)')
                            ->numeric()
                            ->default(0)
                            ->prefix('EGP')
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?Visit $record) {
                                if ($record && ($state === null || (float)$state == 0) && (float)($record->kashier_paid ?? 0) == 0 && (float)($record->due_from ?? 0) <= 0 && $record->type !== 'حجز غرفة') {
                                    $set('cash_paid', $record->getEffectiveCashAmount());
                                }
                            })
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $cash = (float) ($state ?: 0);
                                $kashier = (float) ($get('kashier_paid') ?: 0);
                                $set('paid', round($kashier + $cash, 2));
                                self::updateVisitTotals($set, $get);
                            }),

                        Forms\Components\TextInput::make('paid')
                            ->label('إجمالي المدفوع (كاشير + كاش)')
                            ->required()
                            ->numeric()
                            ->prefix('EGP')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $paidTotal = (float) ($state ?: 0);
                                $kashier = (float) ($get('kashier_paid') ?: 0);
                                $set('cash_paid', max(0, round($paidTotal - $kashier, 2)));
                                self::updateVisitTotals($set, $get);
                            }),

                        Forms\Components\TextInput::make('due_to')
                            ->label('الزيادة / مستحق للعميل')
                            ->numeric()
                            ->readOnly()
                            ->prefix('EGP')
                            ->reactive(),

                        Forms\Components\TextInput::make('due_from')
                            ->label('المتبقي على العميل (عجز)')
                            ->numeric()
                            ->readOnly()
                            ->prefix('EGP')
                            ->reactive(),

                        // Forms\Components\TextInput::make('discount_percentage')
                        //     ->label('نسبة الخصم (%)')
                        //     ->numeric()
                        //     ->prefix('%')
                        //     ->reactive()
                        //     ->afterStateUpdated(function ($state, callable $set, callable $get) {
                        //         self::updateVisitTotals($set, $get);
                        //     }),

                        Forms\Components\TextInput::make('coupon_code')
                            ->label('كود كوبون الخصم')
                            ->placeholder('أدخل كود الكوبون إن وجد')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $code = trim($state);
                                if (!$code) {
                                    $set('coupon_discount', 0);
                                    self::updateVisitTotals($set, $get);
                                    return;
                                }

                                $coupon = \App\Models\Coupon::where('code', $code)->first();
                                if (!$coupon) {
                                    $coupon = \App\Models\Coupon::whereRaw('UPPER(code) = ?', [strtoupper($code)])->first();
                                }

                                if (!$coupon || !$coupon->is_active) {
                                    $set('coupon_discount', 0);
                                    self::updateVisitTotals($set, $get);
                                    return;
                                }

                                // Calculate the discount based on the sum of sessions
                                $sessions = $get('Sessions') ?: [];
                                $total = collect($sessions)->sum('price');
                                
                                // Subtract discount percentage if any
                                $discountPercentage = (float)($get('discount_percentage') ?? 0);
                                $totalAfterPercentage = $total - ($total * ($discountPercentage / 100));

                                $discount = $coupon->calculateDiscountFor($totalAfterPercentage);
                                $set('coupon_discount', $discount);
                                self::updateVisitTotals($set, $get);
                            }),

                        Forms\Components\TextInput::make('coupon_discount')
                            ->label('قيمة خصم الكوبون')
                            ->numeric()
                            ->readOnly()
                            ->prefix('EGP')
                            ->placeholder('0.00'),
                    ])->columns(2)->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->label('الاسم')
                    ->state(fn (Visit $record): ?string => $record->request?->name ?: $record->client?->name)
                    ->searchable()
                    ->sortable()
                    ->description(function (Visit $record) {
                        if (!$record->request) return null;
                        if ($record->request->children()->exists()) {
                            return '👥 حجز جماعي (قائد)';
                        }
                        if ($record->request->parent_id) {
                            $leaderName = $record->request->parent?->name;
                            return '🔗 حجز جماعي (مرافق' . ($leaderName ? ' مع: ' . $leaderName : '') . ')';
                        }
                        return null;
                    }),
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
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('date')
                    ->label('التاريخ')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('sessions.employee.name')
                    ->label('المختصين')
                    ->badge()
                    ->color('primary'),
                Tables\Columns\TextColumn::make('id')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('نوع السيشن')
                    ->badge()
                    ->color(fn ($state) => match($state) {
                        'علاجية' => 'danger',
                        'وقائية' => 'success',
                        'رياضية' => 'info',
                        default => 'warning'
                    })
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('حالة الجلسة')
                    ->badge()
                    ->state(fn (Visit $record): string => $record->isCompleted() ? 'مكتملة' : 'غير مكتملة')
                    ->color(fn (Visit $record): string => $record->isCompleted() ? 'success' : 'warning')
                    ->icon(fn (Visit $record): string => $record->isCompleted() ? 'heroicon-m-check-badge' : 'heroicon-m-clock')
                    ->sortable(),
                Tables\Columns\TextColumn::make('request.is_urgent')
                    ->label('نوع الموعد')
                    ->badge()
                    ->state(fn ($record) => $record->request?->is_urgent ? 'مستعجل' : 'عادي')
                    ->color(fn ($record) => $record->request?->is_urgent ? 'warning' : 'gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('price')
                    ->label('السعر النهائي')
                    ->money("EGP")
                    ->description(fn ($record) => $record->request?->is_urgent ? 'يشمل رسوم مستعجل' : null)
                    ->sortable(),
                Tables\Columns\TextColumn::make('kashier_paid')
                    ->label('مدفوع كاشير')
                    ->state(fn (Visit $record) => $record->getEffectiveKashierAmount())
                    ->money('EGP')
                    ->color('info')
                    ->sortable(),
                Tables\Columns\TextColumn::make('cash_paid')
                    ->label('مدفوع كاش')
                    ->state(fn (Visit $record) => $record->getEffectiveCashAmount())
                    ->money('EGP')
                    ->color('success')
                    ->sortable(),
                Tables\Columns\TextColumn::make('due_from')
                    ->label('المتبقي (آجل)')
                    ->badge()
                    ->formatStateUsing(fn ($state) => (float) ($state ?? 0) > 0 ? number_format((float) $state, 2) . ' EGP' : 'مسدد')
                    ->color(fn ($state) => (float) ($state ?? 0) > 0 ? 'danger' : 'success')
                    ->sortable(),
                Tables\Columns\TextColumn::make('coupon_code')
                    ->label('الكوبون المطبق')
                    ->badge()
                    ->color('success')
                    ->formatStateUsing(fn ($state, $record) => $state ? "🎟️ {$state} (-{$record->coupon_discount} EGP)" : null)
                    ->placeholder('لا يوجد')
                    ->sortable(),
                Tables\Columns\TextColumn::make('notes')
                    ->label('الملاحظات'),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('نوع السيشن')
                    ->options([
                        'وقائية' => 'وقائية',
                        'علاجية' => 'علاجية',
                        'رياضية' => 'رياضية',
                        'حجز غرفة' => 'حجز غرفة',
                        'موعد مع مختص' => 'موعد مع مختص',
                    ]),
                Filter::make('has_due_from')
                    ->label('عليها مبالغ متبقية (آجل)')
                    ->query(fn (Builder $query): Builder => $query->where('due_from', '>', 0)),
                Filter::make('Today')
                    ->default()
                    ->query(fn (Builder $query): Builder => $query->where('date', today()->toDateString())),
                Filter::make('This Month')
                    ->query(fn (Builder $query): Builder => $query->whereYear('date', Carbon::now()->year)
                                                            ->whereMonth('date', Carbon::now()->month)),
                Tables\Filters\Filter::make('date_filter')
                    ->label('الفلترة بالتاريخ')
                    ->form([
                        Forms\Components\DatePicker::make('from_date')
                            ->label('من تاريخ'),
                        Forms\Components\DatePicker::make('to_date')
                            ->label('إلى تاريخ'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from_date'],
                                fn (Builder $query, $date): Builder => $query->whereDate('date', '>=', $date),
                            )
                            ->when(
                                $data['to_date'],
                                fn (Builder $query, $date): Builder => $query->whereDate('date', '<=', $date),
                            );
                    }),
                Tables\Filters\SelectFilter::make('employee_id')
                    ->label('المختص')
                    ->options(\App\Models\Employee::pluck('name', 'id'))
                    ->default(fn () => \App\Models\Employee::where('name', auth()->user()?->name)->first()?->id)
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['value'],
                            fn (Builder $query, $employeeId): Builder => $query->whereHas('sessions', function (Builder $q) use ($employeeId) {
                                $q->where('employee_id', $employeeId);
                            })
                        );
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('completeVisit')
                    ->label('إتمام الجلسة')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('تأكيد إتمام الجلسة')
                    ->modalDescription('هل أنت متأكد من إتمام هذه الجلسة؟ ستظهر حالة الجلسة مكتملة وتُحتسب في رواتب المختصين.')
                    ->modalSubmitActionLabel('نعم، إتمام الجلسة')
                    ->visible(fn (Visit $record): bool => !$record->isCompleted())
                    ->action(function (Visit $record): void {
                        $record->markAsCompleted();

                        \Filament\Notifications\Notification::make()
                            ->title('✅ تم إتمام الجلسة بنجاح')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\ViewAction::make(),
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
        return [
            // RelationManagers\SessionsRelationManager::class,
        ];
    }

    public static function isUnitService(?string $type): bool
    {
        return \App\Models\AdditionalService::findByName($type) !== null;
    }

    public static function requiresQuantityInput(?string $type): bool
    {
        return \App\Models\AdditionalService::requiresQuantity($type);
    }

    public static function calculateUnitServicePrice(?string $type, float|int|null $quantity = 1): float
    {
        return \App\Models\AdditionalService::calculatePrice($type, $quantity);
    }

    public static function getUnitQuantityLabel(?string $type): string
    {
        return \App\Models\AdditionalService::getQuantityLabel($type);
    }

    public const VIRTUAL_MAP_FIELDS = [
        'packages', 'massage_regions', 'massage_style', 'massage_intensity',
        'cracking_type', 'cracking_style', 'cracking_regions',
        'hijama_type', 'hijama_style', 'hijama_regions',
        'therapeutic_protocol', 'therapeutic_blood_type', 'therapeutic_weight', 'therapeutic_age',
        'therapeutic_severe_regions', 'therapeutic_moderate_regions',
    ];

    public static function filterVisitFillableData(array $data): array
    {
        foreach (self::VIRTUAL_MAP_FIELDS as $field) {
            unset($data[$field]);
        }

        return $data;
    }

    public static function isTherapeuticVisit(callable $get, ?\Illuminate\Database\Eloquent\Model $record = null): bool
    {
        $visit = $record instanceof Visit ? $record : null;
        return ($get('type') ?? $visit?->type ?? $visit?->request?->booking_type) === 'علاجية';
    }

    public static function isPreventativeVisit(callable $get, ?\Illuminate\Database\Eloquent\Model $record = null): bool
    {
        $visit = $record instanceof Visit ? $record : null;
        $type = $get('type') ?? $visit?->type ?? $visit?->request?->booking_type ?? 'وقائية';
        return $type === 'وقائية';
    }

    public static function getPriceUpdatingHint(): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString(
            '<span wire:loading.inline-flex class="inline-flex items-center gap-1 text-xs font-medium text-amber-500">⏳ جاري تحديث السعر، يرجى الانتظار...</span>'
        );
    }

    public static function getEmployeeAvailabilityOptions(?string $date = null, $hour = null): array
    {
        $dayOfWeek = $date ? strtolower(\Carbon\Carbon::parse($date)->format('l')) : null;

        return Employee::all()->mapWithKeys(function ($employee) use ($date, $hour, $dayOfWeek) {
            $label = $employee->name;

            if ($date) {
                $dayOff = \App\Models\SpecialistDayOff::getSpecialistDayOff($employee->id, $date, $hour);
                if ($dayOff) {
                    $timeInfo = $dayOff->is_full_day
                        ? 'إجازة طوال اليوم'
                        : ('إجازة من ' . ($dayOff->start_time ? date('h:i A', strtotime($dayOff->start_time)) : '') . ' إلى ' . ($dayOff->end_time ? date('h:i A', strtotime($dayOff->end_time)) : ''));
                    $label = "🚫 " . $label . " ({$timeInfo})";
                } elseif ($dayOfWeek && in_array($dayOfWeek, $employee->work_days ?? [])) {
                    $label = "✅ " . $label;
                }
            } elseif ($dayOfWeek && in_array($dayOfWeek, $employee->work_days ?? [])) {
                $label = "✅ " . $label;
            }

            return [$employee->id => $label];
        })->toArray();
    }

    public static function getSessionTypeOptions(?string $currentType = null): array
    {
        $options = [
            'خدمات خريطة الجسم' => [
                'مساج' => 'مساج',
                'كيروبراكتيك' => 'كيروبراكتيك',
                'حجامة' => 'حجامة',
            ],
            'خدمات إضافية (بالوحدة / ثابت)' => \App\Models\AdditionalService::getActiveOptions(),
        ];

        if ($currentType) {
            $exists = false;
            foreach ($options as $group) {
                if (array_key_exists($currentType, $group)) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $options['خدمات سابقة'] = [
                    $currentType => $currentType,
                ];
            }
        }

        return $options;
    }

    public static function getBodyMapFormSections(): array
    {
        return [
            self::getTherapeuticMapSection(),
            self::getPreventativeMassageSection(),
            self::getPreventativeCrackingSection(),
            self::getPreventativeHijamaSection(),
            self::getPreventativeChartsGrid(),
        ];
    }

    public static function getTherapeuticMapSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('🗺️ خرائط ومناطق الألم للسيشن العلاجية (Therapeutic Pain Maps & Details)')
            ->collapsible()
            ->collapsed(false)
            ->visible(fn (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) => self::isTherapeuticVisit($get, $record))
            ->schema([
                Forms\Components\Radio::make('therapeutic_protocol')
                    ->label('البروتوكول العلاجي')
                    ->options([
                        'intensive' => 'البروتوكول المكثف (Intensive Protocol)',
                        'economy' => 'البروتوكول الاقتصادي (Economy Protocol)',
                    ])
                    ->default('intensive')
                    ->inline()
                    ->reactive()
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit) {
                            $desc = $record->request?->description ?: $record->complaint;
                            $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                            $set('therapeutic_protocol', $parsed['protocol'] ?? ($record->request?->packages[0] ?? 'intensive'));
                        }
                    })
                    ->afterStateUpdated(fn (callable $set, callable $get) => self::updateTherapeuticVisitTotals($set, $get)),

                Forms\Components\Grid::make(3)
                    ->schema([
                        Forms\Components\Select::make('therapeutic_blood_type')
                            ->label('فصيلة الدم')
                            ->options([
                                'A' => 'فصيلة A',
                                'B' => 'فصيلة B',
                                'AB' => 'فصيلة AB',
                                'O' => 'فصيلة O',
                            ])
                            ->default('O')
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                                if ($record instanceof Visit) {
                                    $desc = $record->request?->description ?: $record->complaint;
                                    $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                                    $set('therapeutic_blood_type', $parsed['blood_type'] ?? 'O');
                                }
                            })
                            ->afterStateUpdated(fn (callable $set, callable $get) => self::updateTherapeuticVisitTotals($set, $get)),

                        Forms\Components\TextInput::make('therapeutic_weight')
                            ->label('الوزن (كجم)')
                            ->numeric()
                            ->default(75)
                            ->suffix('كجم')
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                                if ($record instanceof Visit) {
                                    $desc = $record->request?->description ?: $record->complaint;
                                    $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                                    $set('therapeutic_weight', $parsed['weight'] ?? 75);
                                }
                            })
                            ->afterStateUpdated(fn (callable $set, callable $get) => self::updateTherapeuticVisitTotals($set, $get)),

                        Forms\Components\TextInput::make('therapeutic_age')
                            ->label('السن')
                            ->numeric()
                            ->default(30)
                            ->suffix('سنة')
                            ->reactive()
                            ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                                if ($record instanceof Visit) {
                                    $desc = $record->request?->description ?: $record->complaint;
                                    $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                                    $set('therapeutic_age', $parsed['age'] ?? 30);
                                }
                            })
                            ->afterStateUpdated(fn (callable $set, callable $get) => self::updateTherapeuticVisitTotals($set, $get)),
                    ]),

                Forms\Components\Select::make('therapeutic_severe_regions')
                    ->label('🔴 مناطق شديدة الألم (Severe Pain Regions)')
                    ->multiple()
                    ->options(array_combine(range(1, 39), array_map(fn($n) => "المنطقة رقم {$n}", range(1, 39))))
                    ->searchable()
                    ->reactive()
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit) {
                            $desc = $record->request?->description ?: $record->complaint;
                            $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                            $severe = $parsed['severe_regions'] ?? [];
                            if (empty($severe) && empty($parsed['moderate_regions'] ?? []) && $record->request) {
                                $severe = $record->request->regions()->pluck('region_number')->toArray();
                            }
                            $set('therapeutic_severe_regions', array_values(array_map('intval', $severe)));
                        }
                    })
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        $moderate = $get('therapeutic_moderate_regions') ?: [];
                        if (is_array($state) && is_array($moderate)) {
                            $filteredMod = array_values(array_diff($moderate, $state));
                            if (count($filteredMod) !== count($moderate)) {
                                $set('therapeutic_moderate_regions', $filteredMod);
                            }
                        }
                        self::updateTherapeuticVisitTotals($set, $get);
                    }),

                Forms\Components\Select::make('therapeutic_moderate_regions')
                    ->label('🟠 مناطق متوسطة الألم (Moderate Pain Regions)')
                    ->multiple()
                    ->options(array_combine(range(1, 39), array_map(fn($n) => "المنطقة رقم {$n}", range(1, 39))))
                    ->searchable()
                    ->reactive()
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit) {
                            $desc = $record->request?->description ?: $record->complaint;
                            $parsed = \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc);
                            $set('therapeutic_moderate_regions', array_values(array_map('intval', $parsed['moderate_regions'] ?? [])));
                        }
                    })
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        $severe = $get('therapeutic_severe_regions') ?: [];
                        if (is_array($state) && is_array($severe)) {
                            $filteredSev = array_values(array_diff($severe, $state));
                            if (count($filteredSev) !== count($severe)) {
                                $set('therapeutic_severe_regions', $filteredSev);
                            }
                        }
                        self::updateTherapeuticVisitTotals($set, $get);
                    }),

                Forms\Components\Placeholder::make('therapeutic_body_maps_display')
                    ->label('🗺️ خريطة مناطق الألم المحددة (تحديث فوري)')
                    ->content(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        $visit = $record instanceof Visit ? $record : null;
                        $severe = (array)($get('therapeutic_severe_regions') ?? []);
                        $moderate = (array)($get('therapeutic_moderate_regions') ?? []);
                        return \App\Helpers\TherapeuticMassageHelper::renderTherapeuticBodyMaps($visit, $severe, $moderate);
                    }),

                Forms\Components\Placeholder::make('therapeutic_live_techniques_display')
                    ->label('📋 جدول التكنيكات المعتمدة لمناطق الألم المختارة (تحديث فوري)')
                    ->content(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        $visit = $record instanceof Visit ? $record : null;
                        $allowed = self::getSpecialistAssignedServices($get, $visit);
                        if ($allowed !== null && empty($allowed)) {
                            return new \Illuminate\Support\HtmlString("
                                <div style='background: #0f172a; border: 1px dashed #475569; border-radius: 10px; padding: 1.5rem; text-align: center; color: #94a3b8; font-size: 0.95rem; margin-top: 10px; direction: rtl;'>
                                    🔒 لا توجد تكنيكات لجلسات موكل بها لحسابك في هذه الزيارة.
                                </div>
                            ");
                        }
                        return \App\Helpers\TherapeuticMassageHelper::renderTherapeuticTechniquesForForm($get, $visit, $allowed);
                    }),
            ])
            ->columnSpanFull();
    }

    public static function getPreventativeMassageSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('💆‍♂️ المساج (Massage)')
            ->collapsible()
            ->collapsed()
            ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                if (!self::isPreventativeVisit($get, $record)) {
                    return false;
                }
                $allowed = self::getSpecialistAssignedServices($get, $record);
                return $allowed === null || in_array('massage', $allowed);
            })
            ->schema([
                Forms\Components\CheckboxList::make('packages')
                    ->label('الباقات المطلوبة')
                    ->options([
                        'intensive' => 'الجسم كامل مكثف (Intensive Luxury)',
                        'economy' => 'الجسم كامل اقتصادي (Economy Plan)',
                    ])
                    ->columns(2)
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        if (!empty($state)) {
                            $set('massage_regions', []);
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'packages' => (array)($state ?: []),
                            'massage_regions' => !empty($state) ? [] : ($get('massage_regions') ?? []),
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $set('packages', $record->request->packages);
                        }
                    }),
                Forms\Components\Select::make('massage_regions')
                    ->label('مناطق المساج المحددة من الصورة')
                    ->multiple()
                    ->options(array_combine(range(1, 39), range(1, 39)))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        if (!empty($state)) {
                            $set('packages', []);
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'massage_regions' => (array)($state ?: []),
                            'packages' => !empty($state) ? [] : ($get('packages') ?? []),
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $regions = $parsed['massage_regions'] ?? [];
                            if (empty($regions) && empty($parsed['packages'] ?? [])) {
                                $regions = \App\Models\RequestRegion::where('request_id', $record->request_id)
                                    ->pluck('region_number')
                                    ->toArray();
                            }
                            $set('massage_regions', $regions);
                        }
                    }),
                Forms\Components\Radio::make('massage_style')
                    ->label('طريقة المساج')
                    ->options([
                        'intensive' => 'مكثف',
                        'economy' => 'اقتصادي',
                    ])
                    ->default('intensive')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        self::updateSessionRepeaterPrices($set, $get, [
                            'massage_style' => $state,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('massage_style', $parsed['massage_style'] ?: 'intensive');
                        }
                    }),
                Forms\Components\Radio::make('massage_intensity')
                    ->label('شدة المساج')
                    ->options([
                        'medium' => 'ميديم (Medium)',
                        'hard' => 'هارد (Hard)',
                    ])
                    ->default('medium')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        self::updateSessionRepeaterPrices($set, $get, [
                            'massage_intensity' => $state,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('massage_intensity', $parsed['massage_intensity'] ?: 'medium');
                        }
                    }),
            ])
            ->columnSpanFull();
    }

    public static function getPreventativeCrackingSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('⚡ تقويم عمود فقري (Cracking)')
            ->collapsible()
            ->collapsed()
            ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                if (!self::isPreventativeVisit($get, $record)) {
                    return false;
                }
                $allowed = self::getSpecialistAssignedServices($get, $record);
                return $allowed === null || in_array('cracking', $allowed);
            })
            ->schema([
                Forms\Components\Radio::make('cracking_type')
                    ->label('نوع تقويم العمود الفقري')
                    ->options([
                        'none' => 'بدون تقويم عمود فقري',
                        'whole_body' => 'تقويم الجسم كامل',
                        'regions' => 'اختيار مناطق من الصورة',
                    ])
                    ->default('none')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        if ($state === 'none' || $state === 'whole_body') {
                            $set('cracking_regions', []);
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'cracking_type' => $state,
                            'cracking_regions' => ($state === 'none' || $state === 'whole_body') ? [] : ($get('cracking_regions') ?? []),
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('cracking_type', $parsed['cracking_type'] ?: 'none');
                        }
                    }),
                Forms\Components\Radio::make('cracking_style')
                    ->label('باقة تقويم العمود الفقري')
                    ->options([
                        'intensive' => 'مكثف',
                        'economy' => 'اقتصادي',
                    ])
                    ->default('intensive')
                    ->inline()
                    ->live()
                    ->visible(fn (callable $get) => ($get('cracking_type') ?? 'none') !== 'none')
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        self::updateSessionRepeaterPrices($set, $get, [
                            'cracking_style' => $state,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('cracking_style', $parsed['cracking_style'] ?: 'intensive');
                        }
                    }),
                Forms\Components\Select::make('cracking_regions')
                    ->label('مناطق التقويم المحددة')
                    ->multiple()
                    ->options([
                        1 => 'منطقة 1',
                        2 => 'منطقة 2',
                        3 => 'منطقة 3',
                        4 => 'منطقة 4',
                        5 => 'منطقة 5',
                    ])
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        $cType = !empty($state) ? 'regions' : ($get('cracking_type') ?? 'none');
                        if (!empty($state)) {
                            $set('cracking_type', 'regions');
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'cracking_regions' => (array)($state ?: []),
                            'cracking_type' => $cType,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $regions = $parsed['cracking_regions'] ?? [];
                            if (empty($regions) && ($parsed['cracking_type'] ?? 'none') === 'regions') {
                                $regions = \App\Models\RequestRegion::where('request_id', $record->request_id)
                                    ->pluck('region_number')
                                    ->toArray();
                            }
                            $set('cracking_regions', $regions);
                        }
                    }),
            ])
            ->columnSpanFull();
    }

    public static function getPreventativeHijamaSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('🩸 الحجامة (Hijama / Cupping)')
            ->collapsible()
            ->collapsed(false)
            ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                if (!self::isPreventativeVisit($get, $record)) {
                    return false;
                }
                $allowed = self::getSpecialistAssignedServices($get, $record);
                return $allowed === null || in_array('hijama', $allowed);
            })
            ->schema([
                Forms\Components\Radio::make('hijama_type')
                    ->label('نوع الحجامة')
                    ->options([
                        'none' => 'بدون حجامة',
                        'whole_back' => 'خلفيات الجسم كامل',
                        'whole_front' => 'اماميات الجسم كامل',
                        'regions' => 'اختيار مناطق من الصورة',
                    ])
                    ->default('none')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        $hRegions = [];
                        if ($state === 'none') {
                            $set('hijama_regions', []);
                        } elseif ($state === 'whole_back') {
                            $hRegions = [1, 3, 5, 7, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 37];
                            $set('hijama_regions', $hRegions);
                        } elseif ($state === 'whole_front') {
                            $hRegions = [19, 22, 23, 24, 25, 27, 28, 30, 31, 32, 33, 34, 35, 36];
                            $set('hijama_regions', $hRegions);
                        } else {
                            $hRegions = (array)($get('hijama_regions') ?? []);
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'hijama_type' => $state,
                            'hijama_regions' => $hRegions,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('hijama_type', $parsed['hijama_type'] ?: 'none');
                        }
                    }),
                Forms\Components\Radio::make('hijama_style')
                    ->label('طريقة سيشن الحجامة')
                    ->options([
                        'intensive' => 'مكثف',
                        'economy' => 'اقتصادي',
                    ])
                    ->default('intensive')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        self::updateSessionRepeaterPrices($set, $get, [
                            'hijama_style' => $state,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $set('hijama_style', $parsed['hijama_style'] ?: 'intensive');
                        }
                    }),
                Forms\Components\Select::make('hijama_regions')
                    ->label('مناطق الحجامة المحددة')
                    ->multiple()
                    ->options(array_combine(range(1, 39), range(1, 39)))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, $state) {
                        $wholeBackPreset = [1, 3, 5, 7, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 37];
                        $wholeFrontPreset = [19, 22, 23, 24, 25, 27, 28, 30, 31, 32, 33, 34, 35, 36];
                        $stateArray = array_map('intval', (array)$state);
                        sort($stateArray);
                        sort($wholeBackPreset);
                        sort($wholeFrontPreset);
                        $hType = 'none';
                        if (empty($stateArray)) {
                            $set('hijama_type', 'none');
                        } elseif ($stateArray === $wholeBackPreset) {
                            $hType = 'whole_back';
                            $set('hijama_type', 'whole_back');
                        } elseif ($stateArray === $wholeFrontPreset) {
                            $hType = 'whole_front';
                            $set('hijama_type', 'whole_front');
                        } else {
                            $hType = 'regions';
                            $set('hijama_type', 'regions');
                        }
                        self::updateSessionRepeaterPrices($set, $get, [
                            'hijama_regions' => (array)($state ?: []),
                            'hijama_type' => $hType,
                        ]);
                    })
                    ->afterStateHydrated(function ($state, callable $set, ?\Illuminate\Database\Eloquent\Model $record = null) {
                        if ($record instanceof Visit && $record->request) {
                            $parsed = \App\Filament\Resources\RequestResource::parseDescription($record->request->description);
                            $hijamaType = $parsed['hijama_type'] ?? 'none';
                            if ($hijamaType === 'whole_back') {
                                $regions = [1, 3, 5, 7, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 37];
                            } elseif ($hijamaType === 'whole_front') {
                                $regions = [19, 22, 23, 24, 25, 27, 28, 30, 31, 32, 33, 34, 35, 36];
                            } else {
                                $regions = $parsed['hijama_regions'] ?? [];
                                if (empty($regions) && $hijamaType === 'regions') {
                                    $regions = \App\Models\RequestRegion::where('request_id', $record->request_id)
                                        ->pluck('region_number')
                                        ->toArray();
                                }
                            }
                            $set('hijama_regions', $regions);
                        }
                    }),
            ])
            ->columnSpanFull();
    }

    public static function getPreventativeChartsGrid(): Forms\Components\Grid
    {
        $charts = [
            Forms\Components\Section::make('خريطة المساج (Massage Chart)')
                ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                    $allowed = self::getSpecialistAssignedServices($get, $record);
                    return $allowed === null || in_array('massage', $allowed);
                })
                ->schema([
                    Forms\Components\Placeholder::make('massage_chart_img')
                        ->label('')
                        ->content(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                            $selected = array_map('intval', (array)($get('massage_regions') ?? []));
                            $base = self::computeLiveMapBasePrices($get, $record, false);
                            $priceBadge = auth()->user()?->type === 'admin'
                                ? "<div style='margin-bottom: 8px; color: #22c55e; font-weight: bold; font-size: 0.9rem; direction: rtl;'>سعر المساج حسب الخريطة: " . ($base['massage'] ?? 0) . " EGP</div>"
                                : '';
                            $regionCoords = [
                                1 => ['top' => 59, 'left' => 82.8], 2 => ['top' => 69.8, 'left' => 82.2],
                                3 => ['top' => 77.5, 'left' => 82.2], 4 => ['top' => 90.5, 'left' => 82.2],
                                5 => ['top' => 59.5, 'left' => 88.2], 6 => ['top' => 70.5, 'left' => 88.2],
                                7 => ['top' => 78.5, 'left' => 89.2], 8 => ['top' => 91.5, 'left' => 88.2],
                                9 => ['top' => 45.5, 'left' => 82.2], 10 => ['top' => 45.5, 'left' => 88.2],
                                11 => ['top' => 36.5, 'left' => 82.2], 12 => ['top' => 37.5, 'left' => 89.2],
                                13 => ['top' => 25.5, 'left' => 83.2], 14 => ['top' => 26.5, 'left' => 89.2],
                                15 => ['top' => 17.5, 'left' => 83.2], 16 => ['top' => 17.5, 'left' => 88.5],
                                17 => ['top' => 20.5, 'left' => 77.8], 18 => ['top' => 28.5, 'left' => 77],
                                19 => ['top' => 38.5, 'left' => 76.5], 20 => ['top' => 20.5, 'left' => 93.8],
                                21 => ['top' => 29.5, 'left' => 94.6], 22 => ['top' => 39.5, 'left' => 95.2],
                                23 => ['top' => 20.5, 'left' => 64], 24 => ['top' => 18.5, 'left' => 45.2],
                                25 => ['top' => 54.5, 'left' => 10], 26 => ['top' => 69.5, 'left' => 10],
                                27 => ['top' => 78.5, 'left' => 10], 28 => ['top' => 55, 'left' => 17.2],
                                29 => ['top' => 69.5, 'left' => 17.2], 30 => ['top' => 79.5, 'left' => 17.2],
                                31 => ['top' => 23.5, 'left' => 15.5], 32 => ['top' => 23.5, 'left' => 10.5],
                                33 => ['top' => 19.5, 'left' => 20], 34 => ['top' => 26.5, 'left' => 21.5],
                                35 => ['top' => 19.5, 'left' => 6], 36 => ['top' => 27.5, 'left' => 5.5],
                                37 => ['top' => 9.5, 'left' => 85.8], 38 => ['top' => 89.5, 'left' => 16.2],
                                39 => ['top' => 88.5, 'left' => 10],
                            ];

                            $hotspotsHtml = '';
                            foreach ($regionCoords as $num => $coord) {
                                $isSelected = in_array($num, $selected);
                                $class = $isSelected ? 'hotspot selected' : 'hotspot';
                                $hotspotsHtml .= "<div class='{$class}' style='top: {$coord['top']}%; left: {$coord['left']}%;' data-region='{$num}' onclick='toggleFilamentRegion(this, \"massage_regions\")'>{$num}</div>";
                            }

                            return new \Illuminate\Support\HtmlString("
                                {$priceBadge}
                                <div style='text-align: center; display: flex; justify-content: center;'>
                                    <div style='position: relative; display: inline-block; max-width: 600px; width: 100%; aspect-ratio: 438 / 166.32;'>
                                        <img src='/images/body.jpg' alt='Massage Chart' style='width: 100%; height: auto; border-radius: 8px; border: 1px solid rgba(255,255,255,0.05);' />
                                        {$hotspotsHtml}
                                    </div>
                                </div>
                                " . self::getMapStylesAndScript());
                        })
                ])
                ->columnSpan(1)
                ->collapsible()
                ->collapsed(false),

            Forms\Components\Section::make('خريطة التقويم (Cracking Chart)')
                ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                    $allowed = self::getSpecialistAssignedServices($get, $record);
                    return $allowed === null || in_array('cracking', $allowed);
                })
                ->schema([
                    Forms\Components\Placeholder::make('cracking_chart_img')
                        ->label('')
                        ->content(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                            $selected = array_map('intval', (array)($get('cracking_regions') ?? []));
                            $base = self::computeLiveMapBasePrices($get, $record, false);
                            $priceBadge = auth()->user()?->type === 'admin'
                                ? "<div style='margin-bottom: 8px; color: #22c55e; font-weight: bold; font-size: 0.9rem; direction: rtl;'>سعر الكيروبراكتيك حسب الخريطة: " . ($base['cracking'] ?? 0) . " EGP</div>"
                                : '';
                            $crackingRegionCoords = [
                                1 => [['top' => 17.5, 'left' => 50.0]],
                                2 => [['top' => 27.8, 'left' => 29.0], ['top' => 27.8, 'left' => 71.0]],
                                3 => [['top' => 26.0, 'left' => 50.0]],
                                4 => [['top' => 36.5, 'left' => 50.0]],
                                5 => [['top' => 63.8, 'left' => 50.0]],
                            ];

                            $hotspotsHtml = '';
                            foreach ($crackingRegionCoords as $num => $coordsList) {
                                $isSelected = in_array($num, $selected);
                                $class = $isSelected ? 'hotspot selected' : 'hotspot';
                                foreach ($coordsList as $coord) {
                                    $hotspotsHtml .= "<div class='{$class}' style='top: {$coord['top']}%; left: {$coord['left']}%;' data-region='{$num}' onclick='toggleFilamentRegion(this, \"cracking_regions\")'>{$num}</div>";
                                }
                            }

                            return new \Illuminate\Support\HtmlString("
                                {$priceBadge}
                                <div style='text-align: center; display: flex; justify-content: center;'>
                                    <div style='position: relative; display: inline-block; max-width: 250px; width: 100%; aspect-ratio: 200 / 420; margin: 0 auto;'>
                                        <img src='/images/cracking.png' alt='Cracking Chart' style='width: 100%; height: auto; border-radius: 8px; border: 1px solid rgba(255,255,255,0.05);' />
                                        {$hotspotsHtml}
                                    </div>
                                </div>
                                " . self::getMapStylesAndScript());
                        })
                ])
                ->columnSpan(1)
                ->collapsible()
                ->collapsed(false),
            Forms\Components\Section::make('خريطة الحجامة (Hijama Chart)')
                ->visible(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                    $allowed = self::getSpecialistAssignedServices($get, $record);
                    return $allowed === null || in_array('hijama', $allowed);
                })
                ->schema([
                    Forms\Components\Placeholder::make('hijama_chart_img')
                        ->label('')
                        ->content(function (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                            $selected = array_map('intval', (array)($get('hijama_regions') ?? []));
                            $base = self::computeLiveMapBasePrices($get, $record, false);
                            $priceBadge = auth()->user()?->type === 'admin'
                                ? "<div style='margin-bottom: 8px; color: #22c55e; font-weight: bold; font-size: 0.9rem; direction: rtl;'>سعر الحجامة حسب الخريطة: " . ($base['hijama'] ?? 0) . " EGP</div>"
                                : '';
                            $regionCoords = [
                                1 => ['top' => 59, 'left' => 82.8], 2 => ['top' => 69.8, 'left' => 82.2],
                                3 => ['top' => 77.5, 'left' => 82.2], 4 => ['top' => 90.5, 'left' => 82.2],
                                5 => ['top' => 59.5, 'left' => 88.2], 6 => ['top' => 70.5, 'left' => 88.2],
                                7 => ['top' => 78.5, 'left' => 89.2], 8 => ['top' => 91.5, 'left' => 88.2],
                                9 => ['top' => 45.5, 'left' => 82.2], 10 => ['top' => 45.5, 'left' => 88.2],
                                11 => ['top' => 36.5, 'left' => 82.2], 12 => ['top' => 37.5, 'left' => 89.2],
                                13 => ['top' => 25.5, 'left' => 83.2], 14 => ['top' => 26.5, 'left' => 89.2],
                                15 => ['top' => 17.5, 'left' => 83.2], 16 => ['top' => 17.5, 'left' => 88.5],
                                17 => ['top' => 20.5, 'left' => 77.8], 18 => ['top' => 28.5, 'left' => 77],
                                19 => ['top' => 38.5, 'left' => 76.5], 20 => ['top' => 20.5, 'left' => 93.8],
                                21 => ['top' => 29.5, 'left' => 94.6], 22 => ['top' => 39.5, 'left' => 95.2],
                                23 => ['top' => 20.5, 'left' => 64], 24 => ['top' => 18.5, 'left' => 45.2],
                                25 => ['top' => 54.5, 'left' => 10], 26 => ['top' => 69.5, 'left' => 10],
                                27 => ['top' => 78.5, 'left' => 10], 28 => ['top' => 55, 'left' => 17.2],
                                29 => ['top' => 69.5, 'left' => 17.2], 30 => ['top' => 79.5, 'left' => 17.2],
                                31 => ['top' => 23.5, 'left' => 15.5], 32 => ['top' => 23.5, 'left' => 10.5],
                                33 => ['top' => 19.5, 'left' => 20], 34 => ['top' => 26.5, 'left' => 21.5],
                                35 => ['top' => 19.5, 'left' => 6], 36 => ['top' => 27.5, 'left' => 5.5],
                                37 => ['top' => 9.5, 'left' => 85.8], 38 => ['top' => 89.5, 'left' => 16.2],
                                39 => ['top' => 88.5, 'left' => 10],
                            ];
                            $hotspotsHtml = '';
                            foreach ($regionCoords as $num => $coord) {
                                $isSelected = in_array($num, $selected);
                                $class = $isSelected ? 'hotspot selected' : 'hotspot';
                                $hotspotsHtml .= "<div class='{$class}' style='top: {$coord['top']}%; left: {$coord['left']}%;' data-region='{$num}' onclick='toggleFilamentRegion(this, \"hijama_regions\")'>{$num}</div>";
                            }
                            return new \Illuminate\Support\HtmlString("
                                {$priceBadge}
                                <div style='text-align: center; display: flex; justify-content: center;'>
                                    <div style='position: relative; display: inline-block; max-width: 600px; width: 100%; aspect-ratio: 438 / 166.32;'>
                                        <img src='/images/body.jpg' alt='Hijama Chart' style='width: 100%; height: auto; border-radius: 8px; border: 1px solid rgba(255,255,255,0.05);' />
                                        {$hotspotsHtml}
                                    </div>
                                </div>
                                " . self::getMapStylesAndScript());
                        })
                ])
                ->columnSpan(1)
                ->collapsible()
                ->collapsed(false),
        ];

        return Forms\Components\Grid::make(['default' => 1, 'lg' => 3])
            ->visible(fn (callable $get, ?\Illuminate\Database\Eloquent\Model $record = null) => self::isPreventativeVisit($get, $record))
            ->schema($charts)
            ->columnSpanFull();
    }

    public static function updateVisitTotals(callable $set, callable $get, ?array $sessions = null)
    {
        $isInsideRepeater = $get('../../Sessions') !== null || $get('../../sessions') !== null;
        $prefix = $isInsideRepeater ? '../../' : '';

        if ($sessions === null) {
            $sessions = $get($prefix . 'Sessions') ?: ($get($prefix . 'sessions') ?: []);
        }
        $discount = (float)($get($prefix . 'discount_percentage') ?? 0);
        $paid = (float)($get($prefix . 'paid') ?? 0);
        $couponDiscount = (float)($get($prefix . 'coupon_discount') ?? 0);

        $total = collect($sessions)->sum('price');
        $requestId = $get($prefix . 'request_id');
        if ($requestId) {
            $request = \App\Models\Request::find($requestId);
            if ($request && $request->is_urgent) {
                $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
                $total += $urgentFee;
            }
        }
        $discountedTotal = $total - ($total * ($discount / 100)) - $couponDiscount;
        $finalPrice = max(0, round($discountedTotal, 2));

        $set($prefix . 'price', $finalPrice);

        if ($paid > $finalPrice) {
            $set($prefix . 'due_to', round($paid - $finalPrice, 2));
            $set($prefix . 'due_from', 0);
        } else {
            $set($prefix . 'due_from', round($finalPrice - $paid, 2));
            $set($prefix . 'due_to', 0);
        }
    }

    public static function computeLiveMapBasePrices(
        callable $get,
        ?\Illuminate\Database\Eloquent\Model $record = null,
        bool $insideRepeater = true,
        array $overrides = []
    ): array {
        $prefix = $insideRepeater ? '../../' : '';
        $visit = $record instanceof Visit
            ? $record
            : (isset($record->visit) && $record->visit instanceof Visit ? $record->visit : null);

        $requestId = $visit?->request_id ?? $get($prefix . 'request_id');
        $request = $requestId ? \App\Models\Request::find($requestId) : null;
        $visitType = $overrides['type'] ?? $get($prefix . 'type') ?? $visit?->type ?? $request?->booking_type ?? 'وقائية';

        if ($visitType === 'علاجية') {
            $desc = $request?->description ?: $visit?->complaint;
            $parsed = !empty($desc)
                ? \App\Helpers\TherapeuticMassageHelper::parseTherapeuticDescription($desc)
                : [];

            $protocol = $overrides['therapeutic_protocol']
                ?? ($get($prefix . 'therapeutic_protocol') ?: ($parsed['protocol'] ?? ($request?->packages[0] ?? 'intensive')));
            $bloodType = $overrides['therapeutic_blood_type']
                ?? ($get($prefix . 'therapeutic_blood_type') ?: ($parsed['blood_type'] ?? 'O'));
            $weight = (float) ($overrides['therapeutic_weight']
                ?? ($get($prefix . 'therapeutic_weight') ?: ($parsed['weight'] ?? 75)));
            $age = (int) ($overrides['therapeutic_age']
                ?? ($get($prefix . 'therapeutic_age') ?: ($parsed['age'] ?? 30)));

            $severe = array_key_exists('therapeutic_severe_regions', $overrides)
                ? (array) $overrides['therapeutic_severe_regions']
                : $get($prefix . 'therapeutic_severe_regions');
            if ($severe === null) {
                $severe = $parsed['severe_regions'] ?? [];
                if (empty($severe) && empty($parsed['moderate_regions'] ?? []) && $request) {
                    $severe = $request->regions()->pluck('region_number')->toArray();
                }
            }

            $moderate = array_key_exists('therapeutic_moderate_regions', $overrides)
                ? (array) $overrides['therapeutic_moderate_regions']
                : $get($prefix . 'therapeutic_moderate_regions');
            if ($moderate === null) {
                $moderate = $parsed['moderate_regions'] ?? [];
            }

            $isUrgent = (bool) ($get($prefix . 'is_urgent') ?? $request?->is_urgent ?? false);
            $couponCode = $get($prefix . 'coupon_code') ?? $visit?->coupon_code;
            $couponDiscount = (float) ($get($prefix . 'coupon_discount') ?? $visit?->coupon_discount ?? 0);

            $calc = \App\Helpers\TherapeuticMassageHelper::buildTherapeuticDescription(
                $protocol,
                $bloodType,
                $weight,
                $age,
                (array) $severe,
                (array) $moderate,
                $isUrgent,
                $couponCode,
                $couponDiscount
            );

            return [
                'mode' => 'علاجية',
                'calc' => $calc,
                'massage' => round($calc['massage']['total_price'] ?? 0, 2),
                'cracking' => round($calc['chiro']['total_price'] ?? 0, 2),
                'hijama' => 0.0,
            ];
        }

        $parsed = $request
            ? \App\Filament\Resources\RequestResource::parseDescription($request->description)
            : [];

        $packages = array_key_exists('packages', $overrides)
            ? (array) $overrides['packages']
            : $get($prefix . 'packages');
        if ($packages === null) {
            $packages = $request?->packages ?? [];
        }

        $massageRegions = array_key_exists('massage_regions', $overrides)
            ? (array) $overrides['massage_regions']
            : $get($prefix . 'massage_regions');
        if ($massageRegions === null) {
            $massageRegions = $parsed['massage_regions'] ?? [];
            if (empty($massageRegions) && empty($packages) && $requestId) {
                $massageRegions = \App\Models\RequestRegion::where('request_id', $requestId)->pluck('region_number')->toArray();
            }
        }

        $massageStyle = $overrides['massage_style'] ?? ($get($prefix . 'massage_style') ?: ($parsed['massage_style'] ?? 'intensive'));
        $massageIntensity = $overrides['massage_intensity'] ?? ($get($prefix . 'massage_intensity') ?: ($parsed['massage_intensity'] ?? 'medium'));

        $crackingRegions = array_key_exists('cracking_regions', $overrides)
            ? (array) $overrides['cracking_regions']
            : $get($prefix . 'cracking_regions');
        if ($crackingRegions === null) {
            $crackingRegions = $parsed['cracking_regions'] ?? [];
            $parsedCrackingType = $parsed['cracking_type'] ?? 'none';
            if (empty($crackingRegions) && $parsedCrackingType === 'regions' && $requestId) {
                $crackingRegions = \App\Models\RequestRegion::where('request_id', $requestId)->pluck('region_number')->toArray();
            }
        }

        $crackingType = $overrides['cracking_type'] ?? $get($prefix . 'cracking_type');
        if ($crackingType === null) {
            $crackingType = $parsed['cracking_type'] ?? 'none';
        }
        if ((empty($crackingType) || $crackingType === 'none') && !empty($crackingRegions)) {
            $crackingType = 'regions';
        }
        $crackingStyle = $overrides['cracking_style'] ?? ($get($prefix . 'cracking_style') ?: ($parsed['cracking_style'] ?? 'intensive'));

        $hijamaType = $overrides['hijama_type'] ?? $get($prefix . 'hijama_type');
        if ($hijamaType === null) {
            $hijamaType = $parsed['hijama_type'] ?? 'none';
        }
        $hijamaStyle = $overrides['hijama_style'] ?? ($get($prefix . 'hijama_style') ?: ($parsed['hijama_style'] ?? 'intensive'));
        $hijamaRegions = array_key_exists('hijama_regions', $overrides)
            ? (array) $overrides['hijama_regions']
            : $get($prefix . 'hijama_regions');
        if ($hijamaRegions === null) {
            if ($hijamaType === 'whole_back') {
                $hijamaRegions = [1, 3, 5, 7, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 37];
            } elseif ($hijamaType === 'whole_front') {
                $hijamaRegions = [19, 22, 23, 24, 25, 27, 28, 30, 31, 32, 33, 34, 35, 36];
            } else {
                $hijamaRegions = $parsed['hijama_regions'] ?? [];
                if (empty($hijamaRegions) && $hijamaType === 'regions' && $requestId) {
                    $hijamaRegions = \App\Models\RequestRegion::where('request_id', $requestId)->pluck('region_number')->toArray();
                }
            }
        }
        if ((empty($hijamaType) || $hijamaType === 'none') && !empty($hijamaRegions)) {
            $hijamaType = 'regions';
        }

        $tempRecord = (object)[
            'booking_type' => 'وقائية',
            'packages' => (array) $packages,
            'massage_regions' => (array) $massageRegions,
            'massage_style' => $massageStyle,
            'massage_intensity' => $massageIntensity,
            'cracking_type' => $crackingType ?: 'none',
            'cracking_style' => $crackingStyle,
            'cracking_regions' => (array) $crackingRegions,
            'hijama_type' => $hijamaType ?: 'none',
            'hijama_style' => $hijamaStyle,
            'hijama_regions' => (array) $hijamaRegions,
        ];

        $basePrices = \App\Helpers\MassageHelper::calculateServiceBasePrices($tempRecord);

        return [
            'mode' => 'وقائية',
            'massage' => round($basePrices['massage'] ?? 0, 2),
            'cracking' => round($basePrices['cracking'] ?? 0, 2),
            'hijama' => round($basePrices['hijama'] ?? 0, 2),
        ];
    }

    public static function calculateSessionPrice(callable $get, $sessionType, $timeOrNum, ?\Illuminate\Database\Eloquent\Model $record = null)
    {
        if (self::isUnitService($sessionType)) {
            return self::calculateUnitServicePrice($sessionType, (float) ($timeOrNum ?: 1));
        }

        if (!$sessionType) {
            return 0;
        }

        $base = self::computeLiveMapBasePrices($get, $record, true);

        if (str_contains($sessionType, 'مساج')) {
            return $base['massage'] ?? 0;
        }
        if (str_contains($sessionType, 'كيروبراكتيك') || str_contains($sessionType, 'تقويم')) {
            return $base['cracking'] ?? 0;
        }
        if (str_contains($sessionType, 'حجامة')) {
            return $base['hijama'] ?? 0;
        }

        return 0;
    }

    protected static function resolveUnitSessionPrice(string $type, array $session): float
    {
        if (isset($session['price']) && is_numeric($session['price']) && (float) $session['price'] > 0) {
            return round((float) $session['price'], 2);
        }

        return self::calculateUnitServicePrice($type, $session['time_or_num'] ?? 1);
    }

    protected static function applyMapPricesToSessions(callable $set, callable $get, array $mapPrices): void
    {
        $sessionsKey = $get('Sessions') !== null ? 'Sessions' : 'sessions';
        $sessions = $get($sessionsKey) ?: [];

        if (!empty($sessions)) {
            foreach ($sessions as $uuid => $session) {
                $type = $session['type'] ?? '';
                if (self::isUnitService($type)) {
                    $roundedPrice = self::resolveUnitSessionPrice($type, $session);
                } else {
                    $price = 0;
                    if (str_contains($type, 'مساج')) {
                        $price = $mapPrices['massage'] ?? 0;
                    } elseif (str_contains($type, 'كيروبراكتيك') || str_contains($type, 'تقويم')) {
                        $price = $mapPrices['cracking'] ?? 0;
                    } elseif (str_contains($type, 'حجامة')) {
                        $price = $mapPrices['hijama'] ?? 0;
                    }
                    $roundedPrice = round($price, 2);
                }
                $sessions[$uuid]['price'] = $roundedPrice;
                $set("{$sessionsKey}.{$uuid}.price", $roundedPrice);
            }

            $set($sessionsKey, $sessions);
        }

        self::updateVisitTotals($set, $get, $sessions);
    }

    public static function updateSessionRepeaterPrices(callable $set, callable $get, array $overrides = [])
    {
        $basePrices = self::computeLiveMapBasePrices($get, null, false, $overrides);
        self::applyMapPricesToSessions($set, $get, $basePrices);
    }

    public static function updateTherapeuticVisitTotals(callable $set, callable $get)
    {
        $basePrices = self::computeLiveMapBasePrices($get, null, false, ['type' => 'علاجية']);
        if (!empty($basePrices['calc']['description'])) {
            $set('complaint', $basePrices['calc']['description']);
        }
        self::applyMapPricesToSessions($set, $get, $basePrices);
    }

    public static function syncRequestFromForm(array &$data, ?\Illuminate\Database\Eloquent\Model $record = null)
    {
        $requestId = $record?->request_id ?? ($data['request_id'] ?? null);
        $request = $requestId ? \App\Models\Request::find($requestId) : null;

        $bookingType = $data['type'] ?? $record?->type ?? $request?->booking_type ?? 'وقائية';

        if ($bookingType === 'علاجية') {
            $protocol = $data['therapeutic_protocol'] ?? 'intensive';
            $bloodType = $data['therapeutic_blood_type'] ?? 'O';
            $weight = (float)($data['therapeutic_weight'] ?? 75);
            $age = (int)($data['therapeutic_age'] ?? 30);
            $severe = (array)($data['therapeutic_severe_regions'] ?? []);
            $moderate = (array)($data['therapeutic_moderate_regions'] ?? []);

            $calc = \App\Helpers\TherapeuticMassageHelper::buildTherapeuticDescription(
                $protocol,
                $bloodType,
                $weight,
                $age,
                $severe,
                $moderate,
                (bool)($request?->is_urgent ?? false),
                $data['coupon_code'] ?? $request?->coupon_code,
                (float)($data['coupon_discount'] ?? $request?->coupon_discount ?? 0)
            );

            $data['complaint'] = $calc['description'];
            if ($record) {
                $record->update(['complaint' => $calc['description']]);
            }

            if ($request) {
                $request->update([
                    'packages' => [$protocol],
                    'booking_type' => 'علاجية',
                    'service_type' => $calc['service_type'],
                    'description' => $calc['description'],
                    'total_price' => $calc['total_price'],
                    'total_duration' => $calc['total_duration'],
                ]);

                \App\Models\RequestRegion::where('request_id', $request->id)->delete();
                $bloodTypeKey = in_array(strtoupper($bloodType), ['A', 'B', 'AB', 'O']) ? strtoupper($bloodType) : 'O';
                $bracket = \App\Helpers\TherapeuticMassageHelper::getWeightBracket($weight);
                $sevRepMap = \App\Helpers\TherapeuticMassageHelper::$severeTechniqueMap[$bloodTypeKey][$bracket] ?? [];
                $modRepMap = \App\Helpers\TherapeuticMassageHelper::$moderateTechniqueMap ?? [];

                foreach ($severe as $rNum) {
                    $rNum = (int)$rNum;
                    \App\Models\RequestRegion::create([
                        'request_id' => $request->id,
                        'region_number' => $rNum,
                        'repetitions' => $sevRepMap[$rNum] ?? 1,
                    ]);
                }
                foreach ($moderate as $rNum) {
                    $rNum = (int)$rNum;
                    \App\Models\RequestRegion::create([
                        'request_id' => $request->id,
                        'region_number' => $rNum,
                        'repetitions' => $modRepMap[$rNum] ?? 1,
                    ]);
                }
            }
            return;
        }

        if (!$request) return;

        $regionRepetitions = [
            1 => 2, 2 => 1, 3 => 2, 4 => 3, 5 => 2, 6 => 1, 7 => 2, 8 => 3,
            9 => 1, 10 => 1, 11 => 1, 12 => 1, 13 => 1, 14 => 1, 15 => 1, 16 => 1,
            17 => 1, 18 => 1, 19 => 1, 20 => 1, 21 => 1, 22 => 1, 23 => 1, 24 => 1,
            25 => 2, 26 => 3, 27 => 2, 28 => 2, 29 => 3, 30 => 2,
            31 => 1, 32 => 1, 33 => 1, 34 => 1, 35 => 1, 36 => 1,
            37 => 1, 38 => 2, 39 => 2
        ];

        $built = \App\Filament\Resources\RequestResource::buildDescription(
            'وقائية',
            $data['packages'] ?? [],
            $data['massage_regions'] ?? [],
            $data['massage_style'] ?? 'intensive',
            $data['massage_intensity'] ?? 'medium',
            $data['cracking_type'] ?? 'none',
            $data['cracking_regions'] ?? [],
            $data['hijama_type'] ?? 'none',
            $data['hijama_style'] ?? 'intensive',
            $data['hijama_regions'] ?? [],
            $regionRepetitions,
            $data['cracking_style'] ?? 'intensive'
        );

        $request->update([
            'packages' => $data['packages'] ?? [],
            'booking_type' => 'وقائية',
            'service_type' => $built['service_type'],
            'description' => $built['description'],
        ]);

        $basePrices = \App\Helpers\MassageHelper::calculateServiceBasePrices($request);
        $request->update([
            'total_price' => array_sum($basePrices),
        ]);

        if (isset($data['numbness'])) {
            $request->update(['numbness' => $data['numbness']]);
        }

        \App\Models\RequestRegion::where('request_id', $request->id)->delete();
        $allRegions = array_merge(
            $data['massage_regions'] ?? [],
            $data['cracking_regions'] ?? [],
            $data['hijama_regions'] ?? []
        );
        foreach (array_unique($allRegions) as $rNum) {
            \App\Models\RequestRegion::create([
                'request_id' => $request->id,
                'region_number' => $rNum,
            ]);
        }
    }


    protected static function getMapStylesAndScript(): string
    {
        return <<<'HTML'
            <style>
                .hotspot {
                    position: absolute;
                    width: 22px;
                    aspect-ratio: 1;
                    border-radius: 50%;
                    transform: translate(-50%, -50%);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    font-size: 0.65rem;
                    font-weight: 800;
                    user-select: none;
                    z-index: 10;
                    border: 2px solid transparent;
                    background: transparent;
                    color: transparent;
                    transition: all 0.2s ease;
                }
                .hotspot.selected {
                    background: #2ecc71 !important;
                    color: #ffffff !important;
                    box-shadow: 0 0 12px rgba(46, 204, 113, 0.5);
                    border-color: #ffffff !important;
                }
                .hotspot:hover {
                    border-color: rgba(46, 204, 113, 0.5);
                    background: rgba(46, 204, 113, 0.25);
                    color: #2ecc71;
                    cursor: pointer;
                    transform: translate(-50%, -50%) scale(1.15);
                }
            </style>
            <script>
                if (typeof window.toggleFilamentRegion === "undefined") {
                    window.toggleFilamentRegion = function(el, fieldName) {
                        let region = parseInt(el.dataset.region);
                        
                        // Immediate visual feedback
                        if (el.classList.contains("selected")) {
                            el.classList.remove("selected");
                        } else {
                            el.classList.add("selected");
                        }

                        let wireEl = el;
                        while (wireEl && !wireEl.hasAttribute("wire:id")) {
                            wireEl = wireEl.parentElement;
                        }
                        if (!wireEl) {
                            let allElements = document.querySelectorAll("*");
                            for (let i = 0; i < allElements.length; i++) {
                                if (allElements[i].hasAttribute("wire:id")) {
                                    wireEl = allElements[i];
                                    break;
                                }
                            }
                        }

                        let wire = null;
                        if (wireEl && window.Livewire) {
                            wire = window.Livewire.find(wireEl.getAttribute("wire:id"));
                        }
                        if (!wire && window.Livewire && typeof window.Livewire.first === "function") {
                            wire = window.Livewire.first();
                        }
                        if (!wire && typeof window.Alpine !== "undefined" && typeof window.Alpine.$wire === "function") {
                            wire = window.Alpine.$wire(el);
                        }

                        if (wire) {
                            let toNumArray = function(val) {
                                if (!val) return [];
                                if (Array.isArray(val)) return val.map(Number);
                                if (typeof val === "object") return Object.values(val).map(Number);
                                return [Number(val)];
                            };

                            let prefix = "data.";
                            if (wire.get("data." + fieldName) === undefined && wire.get("data.date") === undefined) {
                                if (wire.get("mountedTableActionsData.0") !== undefined) {
                                    prefix = "mountedTableActionsData.0.";
                                } else if (wire.get("mountedActionsData.0") !== undefined) {
                                    prefix = "mountedActionsData.0.";
                                }
                            }

                            let current = toNumArray(wire.get(prefix + fieldName));
                            let idx = current.indexOf(region);
                            if (idx > -1) {
                                current.splice(idx, 1);
                            } else {
                                current.push(region);
                            }

                            if (fieldName === "massage_regions" && current.length > 0) {
                                if (typeof wire.set === "function") {
                                    wire.set(prefix + "packages", [], false);
                                }
                            } else if (fieldName === "cracking_regions" && current.length > 0) {
                                if (typeof wire.set === "function") {
                                    wire.set(prefix + "cracking_type", "regions", false);
                                }
                            } else if (fieldName === "hijama_regions" && current.length > 0) {
                                if (typeof wire.set === "function") {
                                    wire.set(prefix + "hijama_type", "regions", false);
                                }
                            }

                            if (typeof wire.set === "function") {
                                wire.set(prefix + fieldName, current, true);
                            }
                        }
                    };
                }
            </script>
HTML;
    }

    public static function getSpecialistAssignedServices(callable $get, ?\Illuminate\Database\Eloquent\Model $record = null): ?array
    {
        $record = $record instanceof Visit ? $record : null;
        $user = auth()->user();
        if (!$user || !in_array($user->type, ['specialist', 'sr.specialist'])) {
            return null;
        }

        $empIds = SpecialistDayOffResource::getCurrentEmployeeIds();
        if (empty($empIds)) {
            return [];
        }

        $rawSessions = $get('Sessions');
        if (empty($rawSessions)) {
            if ($record) {
                $rawSessions = $record->relationLoaded('sessions') ? $record->sessions : $record->sessions()->get();
            } elseif ($get('id')) {
                $rawSessions = \App\Models\Session::where('visit_id', $get('id'))->get();
            }
        }

        if (empty($rawSessions)) {
            return [];
        }

        $assignedSessions = collect($rawSessions)->filter(function ($s) use ($empIds) {
            $sessionEmpId = is_array($s) ? ($s['employee_id'] ?? null) : ($s->employee_id ?? null);
            return $sessionEmpId !== null && in_array((int)$sessionEmpId, $empIds);
        });

        if ($assignedSessions->isEmpty()) {
            return [];
        }

        $allowed = [];
        foreach ($assignedSessions as $s) {
            $type = is_array($s) ? ($s['type'] ?? '') : ($s->type ?? '');

            if (str_contains($type, 'مساج') || str_contains($type, 'تنشيط عضلي') || str_contains($type, 'تدليك')) {
                $allowed['massage'] = true;
            }
            if (str_contains($type, 'كيروبراكتيك') || str_contains($type, 'تقويم') || str_contains($type, 'شيروث') || str_contains($type, 'توك سين') || str_contains($type, 'تصريف ليمفاوي') || str_contains($type, 'تمارين') || str_contains($type, 'ابرة') || str_contains($type, 'إبر') || str_contains($type, 'فحص')) {
                $allowed['cracking'] = true;
            }
            if (str_contains($type, 'حجامة') || str_contains($type, 'ستون')) {
                $allowed['hijama'] = true;
            }
            if (str_contains($type, 'تأهيل')) {
                $allowed['rehab'] = true;
            }
        }

        return array_keys($allowed);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->orderBy('date', 'asc')
            ->orderBy('hour', 'asc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVisits::route('/'),
            'create' => Pages\CreateVisit::route('/create'),
            'view' => Pages\ViewVisit::route('/{record}'),
            'edit' => Pages\EditVisit::route('/{record}/edit'),
        ];
    }
}
