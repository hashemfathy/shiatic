<?php

namespace App\Http\Controllers;

use App\Models\Request as BookingRequest;
use App\Models\RequestRegion;
use App\Models\Visit;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    // List clickable sections
    public function index()
    {
        return view('booking.index');
    }

    // Interactive booking form
    public function form()
    {
        $urgentBookingFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        $minBookingAmount = (int)\App\Models\Setting::get('min_booking_amount', 2100);

        // Fetch Dynamic Chiropractic Data from Database
        $chiroRegions = \App\Models\ChiropracticRegion::with(['techniques' => fn($q) => $q->where('is_active', true)])
            ->where('is_active', true)
            ->get();

        $chiroConfig = [
            'groupPrices' => ['intensive' => [], 'economy' => []],
            'groupDurations' => ['intensive' => [], 'economy' => []],
            'groupTechniques' => ['intensive' => [], 'economy' => []],
            'regionToGroup' => [],
        ];

        foreach ($chiroRegions as $cr) {
            $plan = $cr->plan_type === 'economy' ? 'economy' : 'intensive';
            $gNum = (int)$cr->region_number;
            $chiroConfig['groupPrices'][$plan][$gNum] = (float)$cr->price_per_technique;
            $chiroConfig['groupDurations'][$plan][$gNum] = ((int)$cr->duration_seconds) / 60.0;
            $chiroConfig['groupTechniques'][$plan][$gNum] = $cr->techniques->count();

            if (is_array($cr->diagram_numbers)) {
                foreach ($cr->diagram_numbers as $diagNum) {
                    $chiroConfig['regionToGroup'][(int)$diagNum] = $gNum;
                }
            }
        }

        // Fetch Dynamic Massage Data from Database
        $massageProtocols = \App\Models\MassageProtocol::with(['techniques' => fn($q) => $q->where('is_active', true)])
            ->where('is_active', true)
            ->get();

        $massageConfig = [
            'params' => [],
            'techniqueCounts' => [
                'severe' => [],
                'moderate' => [],
            ],
        ];

        foreach ($massageProtocols as $mp) {
            $bType = $mp->blood_type;
            $pLevel = $mp->pain_level;
            $wBracket = $mp->weight_bracket;

            $massageConfig['params'][$bType][$pLevel][$wBracket] = [
                'intensive' => [
                    'price' => (float)$mp->luxury_price_per_technique,
                    'duration' => (float)$mp->luxury_duration_minutes,
                    'reps' => (int)$mp->luxury_reps,
                ],
                'economy' => [
                    'price' => (float)$mp->economy_price_per_technique,
                    'duration' => (float)$mp->economy_duration_minutes,
                    'reps' => (int)$mp->economy_reps,
                ],
                'intensity' => (int)$mp->intensity_percent,
                'speed' => (int)$mp->speed_percent,
            ];

            // Count techniques per region
            $counts = [];
            foreach ($mp->techniques as $tech) {
                $rNum = (int)$tech->region_number;
                $counts[$rNum] = ($counts[$rNum] ?? 0) + 1;
            }
            $massageConfig['techniqueCounts'][$pLevel][$bType][$wBracket] = $counts;
        }

        $kashierService = app(\App\Services\KashierService::class);
        $kashierCommissionPercent = $kashierService->getCommissionPercent();
        $kashierCommissionFixed = $kashierService->getCommissionFixed();
        $preventiveConfig = \App\Helpers\PreventivePricingHelper::getConfig();

        return view('booking.form', compact(
            'urgentBookingFee',
            'minBookingAmount',
            'chiroConfig',
            'massageConfig',
            'preventiveConfig',
            'kashierCommissionPercent',
            'kashierCommissionFixed'
        ));
    }

    // Store the booking request
    public function store(Request $request)
    {
        if ($request->input('active_tab') === 'consultation' || $request->input('booking_type') === 'موعد مع مختص') {
            return $this->storeConsultation($request);
        }

        if ($request->input('active_tab') === 'علاجية' || $request->input('booking_type') === 'علاجية') {
            return $this->storeTherapeutic($request);
        }

        $request->validate([
            'date' => 'required|date',
            'time' => 'required|string',
            'user_agreement' => 'required|string|in:موافق',
            'is_urgent' => 'nullable|boolean',
            'coupon_code' => 'nullable|string',
            'attendees' => 'required|array|min:1',
            'attendees.*.name' => 'required|string|max:255',
            'attendees.*.phone' => 'required|string|max:255',
            'attendees.*.gender' => 'required|string|in:male,female',
            'attendees.*.booking_type' => 'required|string|in:وقائية,علاجية,رياضية',
            'attendees.*.packages' => 'nullable|array',
            'attendees.*.packages.*' => 'string|in:intensive,economy',
            'attendees.*.regions' => 'nullable|array',
            'attendees.*.regions.*' => 'integer|between:1,39',
            'attendees.*.treatment_style' => 'nullable|string|in:intensive,economy',
            'attendees.*.massage_intensity' => 'nullable|string|in:medium,hard',
            'attendees.*.cracking_type' => 'nullable|string|in:none,whole_body,regions',
            'attendees.*.cracking_regions' => 'nullable|array',
            'attendees.*.cracking_regions.*' => 'integer|between:1,5',
            'attendees.*.hijama_type' => 'nullable|string|in:none,whole_back,whole_front,regions',
            'attendees.*.hijama_style' => 'nullable|string|in:intensive,economy',
            'attendees.*.hijama_regions' => 'nullable|array',
            'attendees.*.hijama_regions.*' => 'integer|between:1,39',
        ]);

        $bookingDate = $request->input('date');
        $bookingTime = $request->input('time');
        $isUrgent = $request->boolean('is_urgent', false);
        $userAgreement = $request->input('user_agreement');

        // Check date in past
        $today = date('Y-m-d');
        if ($bookingDate < $today) {
            return redirect()->back()->withInput()->withErrors(['date' => 'لا يمكن حجز موعد في الماضي.']);
        }

        // Check 40-minute lead time validation (cross-midnight absolute timestamp check)
        $bookingTimestamp = strtotime($bookingDate . ' ' . $bookingTime);
        if (($bookingTimestamp - time()) < (40 * 60)) {
            return redirect()->back()->withInput()->withErrors(['time' => 'يجب أن يكون موعد الحجز بعد 40 دقيقة من الآن على الأقل.']);
        }

        $processedAttendees = [];
        $totalSessionsPrice = 0;
        $totalGroupDuration = 0;
        $groupGendersAndDurations = [];

        foreach ($request->input('attendees') as $index => $attData) {
            $bookingType = $attData['booking_type'];
            $packages = $attData['packages'] ?? [];
            $selectedRegions = $attData['regions'] ?? [];
            $treatmentStyle = $attData['treatment_style'] ?? 'intensive';
            $massageIntensity = $attData['massage_intensity'] ?? 'medium';
            $crackingType = $attData['cracking_type'] ?? 'none';
            $crackingStyle = $attData['cracking_style'] ?? 'intensive';
            $crackingRegions = $attData['cracking_regions'] ?? [];
            $hijamaType = $attData['hijama_type'] ?? 'none';
            $hijamaStyle = $attData['hijama_style'] ?? 'intensive';
            $hijamaRegions = $attData['hijama_regions'] ?? [];

            $style = 'economy';
            if (in_array('intensive', $packages)) {
                $style = 'intensive';
            } elseif (in_array('economy', $packages)) {
                $style = 'economy';
            } else {
                $style = $treatmentStyle;
            }
            $regionRepetitions = \App\Helpers\MassageHelper::getRegionRepetitions($style);

            if ($bookingType === 'وقائية') {
                $massageActive = !empty($packages) || !empty($selectedRegions);
                $crackingActive = ($crackingType === 'whole_body' || $crackingType === 'regions');
                $hijamaActive = ($hijamaType !== 'none');

                if (!$massageActive && !$crackingActive && !$hijamaActive) {
                    return redirect()->back()->withInput()->withErrors(["attendees.{$index}.packages" => 'يرجى اختيار خدمة واحدة على الأقل للشخص رقم ' . ($index + 1)]);
                }
                if ($crackingActive && $crackingType === 'regions' && empty($crackingRegions)) {
                    return redirect()->back()->withInput()->withErrors(["attendees.{$index}.cracking_regions" => 'يرجى تحديد منطقة واحدة على الأقل من صورة تقويم العمود الفقري للشخص رقم ' . ($index + 1)]);
                }
                if ($hijamaActive && $hijamaType === 'regions' && empty($hijamaRegions)) {
                    return redirect()->back()->withInput()->withErrors(["attendees.{$index}.hijama_regions" => 'يرجى تحديد منطقة واحدة على الأقل من صورة الحجامة للشخص رقم ' . ($index + 1)]);
                }
            } else {
                $massageActive = false;
                $crackingActive = false;
                $hijamaActive = false;
                $packages = [];
                $selectedRegions = [];
                $crackingRegions = [];
                $hijamaRegions = [];
            }

            $validRegions = [];
            foreach ($selectedRegions as $rNum) {
                $rNum = (int)$rNum;
                if (isset($regionRepetitions[$rNum])) {
                    $validRegions[] = $rNum;
                }
            }

            // Calculate pricing
            $pricing = \App\Filament\Resources\RequestResource::calculatePricing([
                'booking_type' => $bookingType,
                'packages' => $packages,
                'massage_regions' => $validRegions,
                'massage_style' => $treatmentStyle,
                'massage_intensity' => $massageIntensity,
                'cracking_type' => $crackingType,
                'cracking_style' => $crackingStyle,
                'cracking_regions' => $crackingRegions,
                'hijama_type' => $hijamaType,
                'hijama_style' => $hijamaStyle,
                'hijama_regions' => $hijamaRegions,
                'is_urgent' => false,
            ]);

            $totalPrice = $pricing['total_price'];
            $totalDuration = $pricing['total_duration'];

            $built = \App\Filament\Resources\RequestResource::buildDescription(
                $bookingType,
                $packages,
                $validRegions,
                $treatmentStyle,
                $massageIntensity,
                $crackingType,
                $crackingRegions,
                $hijamaType,
                $hijamaStyle,
                $hijamaRegions,
                $regionRepetitions,
                $crackingStyle
            );

            $processedAttendees[] = [
                'name' => $attData['name'],
                'phone' => $attData['phone'],
                'gender' => $attData['gender'],
                'booking_type' => $bookingType,
                'service_type' => $built['service_type'],
                'packages' => $packages,
                'total_price' => $totalPrice,
                'total_duration' => $totalDuration,
                'description' => $built['description'],
                'massage_active' => $massageActive,
                'valid_regions' => $validRegions,
                'style' => $style,
            ];

            $totalSessionsPrice += $totalPrice;
            $groupGendersAndDurations[] = [
                'gender' => $attData['gender'],
                'duration' => $totalDuration
            ];
            if ($totalDuration > $totalGroupDuration) {
                $totalGroupDuration = $totalDuration;
            }
        }

        // Apply group-level Urgent fee once if the booking is urgent
        $urgentFee = 0;
        if ($isUrgent) {
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        }

        // 1. Validate Minimum Booking Session Price Limit (Only for group bookings)
        $minBookingAmount = (int)\App\Models\Setting::get('min_booking_amount', 2100);
        $countAttendees = count($processedAttendees);
        $groupMinAmount = $countAttendees * ($minBookingAmount / 3);
        if ($countAttendees > 1 && $totalSessionsPrice < $groupMinAmount) {
            $formattedGroupMin = round($groupMinAmount);
            return redirect()->back()->withInput()->withErrors(['booking_limit' => "يجب أن لا يقل إجمالي سعر جلسات المجموعة عن {$formattedGroupMin} ج.م لتأكيد الحجز."]);
        }

        // 2. Blocked Day Check: Any booking on a blocked day/time automatically becomes an urgent booking
        //    so that every separate booking on a vacation day pays the urgent fee (and for a group booking, applied once on the first attendee).
        $matchingBlockedDays = \App\Models\BlockedDay::getMatchingBlockedDays($bookingDate);
        $isBlocked = false;
        $startMin = $this->timeToMinutes($bookingTime);
        $endMin = $startMin + $totalGroupDuration;

        foreach ($matchingBlockedDays as $bd) {
            if (is_null($bd->start_time) && is_null($bd->end_time)) {
                $isBlocked = true;
                break;
            } else {
                $bStart = $this->timeToMinutes($bd->start_time);
                $bEnd = $this->timeToMinutes($bd->end_time);
                if (max($startMin, $bStart) < min($endMin, $bEnd)) {
                    $isBlocked = true;
                    break;
                }
            }
        }

        if ($isBlocked && !$isUrgent) {
            $isUrgent = true;
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        }

        // 3. Duplicate submission guard & Concurrent Capacity Check for the entire group
        $lock = \Illuminate\Support\Facades\Cache::lock('booking_submit_' . md5(($processedAttendees[0]['phone'] ?? '') . '_' . $bookingDate), 10);
        $lock->block(5);
        try {
            if ($existingBooking = $this->findRecentDuplicateBooking($processedAttendees, $bookingDate, $bookingTime, $processedAttendees[0]['booking_type'] ?? 'وقائية')) {
                return redirect()->route('payment.kashier.pay', ['id' => $existingBooking->id]);
            }
        } finally {
            optional($lock)->release();
        }
        $startMin = $this->timeToMinutes($bookingTime);
        if (!$this->isSlotAvailable($bookingDate, $groupGendersAndDurations, $startMin)) {
            return redirect()->back()->withInput()->withErrors(['time' => 'عذراً، هذا الوقت غير متاح لتجاوز الحد الأقصى للحجوزات المتزامنة لمجموعتكم.']);
        }

        // Process coupon if submitted
        $couponCode = $request->input('coupon_code');
        $coupon = null;
        $couponDiscount = 0;
        if ($couponCode) {
            $coupon = \App\Models\Coupon::where('code', trim($couponCode))->first();
            if (!$coupon) {
                $coupon = \App\Models\Coupon::whereRaw('UPPER(code) = ?', [strtoupper(trim($couponCode))])->first();
            }
            if ($coupon && $coupon->isValidFor($bookingDate, $totalSessionsPrice)) {
                $couponDiscount = $coupon->calculateDiscountFor($totalSessionsPrice);
            }
        }

        // 4. Save requests to database
        $parentBooking = null;

        // Calculate total net deposit across all attendees to determine group gross commission
        $totalNetDeposit = 0;
        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);
            $indPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            if ($isFirst && $couponDiscount > 0) {
                $indPrice = max(0, $indPrice - $couponDiscount);
            }
            $totalNetDeposit += (int) ceil($indPrice * 0.40);
        }

        $kashierService = app(\App\Services\KashierService::class);
        $totalGrossDeposit = (int) $kashierService->calculateGrossAmount($totalNetDeposit);
        $commissionDiff = $totalGrossDeposit - $totalNetDeposit;

        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);

            // Deposit calculation: 40% of the total price (including urgent fee on the parent request only)
            $individualPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            
            // Subtract coupon discount from parent request only
            if ($isFirst && $couponDiscount > 0) {
                $individualPrice = max(0, $individualPrice - $couponDiscount);
            }
            
            $deposit = (int) ceil($individualPrice * 0.40);

            // Add commission difference to parent booking total_price and deposit
            if ($isFirst && $commissionDiff > 0) {
                $individualPrice += $commissionDiff;
                $deposit += $commissionDiff;
            }

            $booking = BookingRequest::create([
                'parent_id' => $isFirst ? null : $parentBooking->id,
                'name' => $att['name'],
                'phone' => $att['phone'],
                'booking_type' => $att['booking_type'],
                'service_type' => $att['service_type'],
                'packages' => $att['packages'],
                'total_price' => $individualPrice,
                'total_duration' => $att['total_duration'],
                'description' => $att['description'],
                'date' => $bookingDate,
                'time' => $bookingTime,
                'gender' => $att['gender'],
                'status' => 'pending',
                'deposit' => $deposit,
                'user_agreement' => $userAgreement,
                'is_urgent' => $isUrgent,
                'coupon_code' => $isFirst && $coupon ? $coupon->code : null,
                'coupon_discount' => $isFirst ? $couponDiscount : 0,
                'payment_status' => 'unpaid',
                'payment_method' => 'kashier',
            ]);

            if ($isFirst) {
                $parentBooking = $booking;
                if ($coupon && $couponDiscount > 0) {
                    $coupon->increment('uses');
                }
            }

            // Save regions for this attendee
            if ($att['massage_active']) {
                $regionRepetitions = \App\Helpers\MassageHelper::getRegionRepetitions($att['style'] ?? 'intensive');
                foreach ($att['valid_regions'] as $rNum) {
                    $booking->regions()->create([
                        'region_number' => $rNum,
                        'repetitions' => $regionRepetitions[$rNum],
                    ]);
                }
            }
        }

        // Trigger manual email notification for the parent booking now that children are stored in database
        try {
            $recipient = config('mail.to_address') ?? config('mail.from.address') ?? 'ninjahunted26@gmail.com';
            if ($recipient && $parentBooking) {
                // Refresh parentBooking to load children relationship
                $parentBooking->load('children');
                $isGroup = $parentBooking->children && $parentBooking->children->count() > 0;
                $emailSubject = ($isGroup ? 'طلب حجز جماعي جديد - ' : 'طلب حجز جديد - ') . $parentBooking->name;

                \Illuminate\Support\Facades\Mail::to($recipient)
                    ->send(new \App\Mail\NewRequestMail($parentBooking, $emailSubject));
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to send group request email notification: ' . $e->getMessage());
        }

        return redirect()->route('payment.kashier.pay', ['id' => $parentBooking->id]);
    }

    protected function storeTherapeutic(Request $request)
    {
        if ($request->has('therapeutic_attendees') && is_array($request->input('therapeutic_attendees'))) {
            $request->validate([
                'therapeutic_attendees' => 'required|array|min:1',
                'therapeutic_attendees.*.name' => 'required|string|max:255',
                'therapeutic_attendees.*.phone' => 'required|string|max:255',
                'therapeutic_attendees.*.gender' => 'required|string|in:male,female',
                'therapeutic_attendees.*.age' => 'required|numeric|min:1|max:120',
                'therapeutic_attendees.*.weight' => 'required|numeric|min:20|max:300',
                'therapeutic_attendees.*.blood_type' => 'nullable|string',
                'therapeutic_attendees.*.protocol' => 'required|string|in:intensive,economy',
                'therapeutic_attendees.*.numbness' => 'nullable|string',
            ]);
            $attendeesInput = $request->input('therapeutic_attendees');
        } else {
            $request->validate([
                'therapeutic_name' => 'required|string|max:255',
                'therapeutic_phone' => 'required|string|max:255',
                'therapeutic_gender' => 'required|string|in:male,female',
                'therapeutic_age' => 'nullable|numeric|min:1|max:120',
                'therapeutic_weight' => 'required|numeric|min:20|max:300',
                'therapeutic_blood_type' => 'nullable|string',
                'therapeutic_protocol' => 'required|string|in:intensive,economy',
                'therapeutic_numbness' => 'nullable|string',
            ]);
            $attendeesInput = [
                [
                    'name' => $request->input('therapeutic_name'),
                    'phone' => $request->input('therapeutic_phone'),
                    'gender' => $request->input('therapeutic_gender'),
                    'age' => $request->input('therapeutic_age', 30),
                    'weight' => $request->input('therapeutic_weight'),
                    'blood_type' => $request->input('therapeutic_blood_type'),
                    'protocol' => $request->input('therapeutic_protocol'),
                    'numbness' => $request->input('therapeutic_numbness', 'لا يوجد'),
                    'severe_regions' => $request->input('therapeutic_severe_regions', ''),
                    'moderate_regions' => $request->input('therapeutic_moderate_regions', ''),
                ]
            ];
        }

        $bookingDate = $request->input('therapeutic_date') ?? $request->input('date');
        $bookingTime = $request->input('therapeutic_time') ?? $request->input('time');
        $isUrgent = $request->boolean('therapeutic_is_urgent', false) || $request->boolean('is_urgent', false);
        $userAgreement = $request->input('therapeutic_user_agreement') ?? $request->input('user_agreement');

        if (!$bookingDate) {
            return redirect()->back()->withInput()->withErrors(['therapeutic_date' => 'يرجى اختيار تاريخ موعد السيشن.']);
        }
        if (!$bookingTime) {
            return redirect()->back()->withInput()->withErrors(['therapeutic_time' => 'يرجى اختيار وقت السيشن المتاح.']);
        }
        if ($userAgreement !== 'موافق') {
            return redirect()->back()->withInput()->withErrors(['therapeutic_user_agreement' => 'يجب الموافقة على شروط الحجز والمقدم المالي لتأكيد الحجز.']);
        }

        $today = date('Y-m-d');
        if ($bookingDate < $today) {
            return redirect()->back()->withInput()->withErrors(['therapeutic_date' => 'لا يمكن حجز موعد في الماضي.']);
        }

        $bookingTimestamp = strtotime($bookingDate . ' ' . $bookingTime);
        if (($bookingTimestamp - time()) < (40 * 60)) {
            return redirect()->back()->withInput()->withErrors(['therapeutic_time' => 'يجب أن يكون موعد الحجز بعد 40 دقيقة من الآن على الأقل.']);
        }

        $processedAttendees = [];
        $totalSessionsPrice = 0;
        $totalGroupDuration = 0;
        $groupGendersAndDurations = [];

        foreach ($attendeesInput as $index => $attData) {
            $name = $attData['name'];
            $phone = $attData['phone'];
            $gender = $attData['gender'];
            $age = (int)($attData['age'] ?? 30);
            $weight = (float)$attData['weight'];
            $bloodType = $attData['blood_type'] ?? 'O';
            if ($bloodType === 'dont_know' || empty($bloodType)) {
                $bloodType = 'O';
            }
            $protocol = $attData['protocol'] ?? 'economy';

            $severeInput = $attData['severe_regions'] ?? '';
            $moderateInput = $attData['moderate_regions'] ?? '';

            $severeRegions = array_values(array_filter(array_map('intval', is_array($severeInput) ? $severeInput : explode(',', (string)$severeInput))));
            $moderateRegions = array_values(array_filter(array_map('intval', is_array($moderateInput) ? $moderateInput : explode(',', (string)$moderateInput))));

            // 1. Calculate Massage
            $massageCalc = \App\Helpers\TherapeuticMassageHelper::calculate($bloodType, $weight, $severeRegions, $moderateRegions, $protocol);

            // 2. Calculate Chiropractic
            $allPainRegions = array_unique(array_merge($severeRegions, $moderateRegions));
            $chiroCalc = \App\Helpers\TherapeuticChiropracticHelper::calculate($allPainRegions, $protocol);

            // 3. Total Calculation (Rehabilitation removed)
            $totalDuration = (int)round($massageCalc['duration'] + $chiroCalc['duration']);
            $totalAttendeePrice = $massageCalc['total_price'] + $chiroCalc['total_price'];

            // Build detailed description for Filament
            $descParts = [];
            $protocolLabel = ($protocol === 'intensive') ? 'مكثف' : 'اقتصادي';
            $descParts[] = "نوع الجلسة: سيشن علاجية [البروتوكول: {$protocolLabel}]";
            $descParts[] = "بيانات المريض: السن ({$age}) | فصيلة الدم ({$bloodType}) | الوزن ({$weight} كجم)";
            $numbness = $attData['numbness'] ?? 'لا يوجد';
            if (!empty($numbness) && $numbness !== 'لا يوجد') {
                $descParts[] = "تنميل أو خدر بالقدمين أو اليدين: {$numbness}";
            } else {
                $descParts[] = "تنميل أو خدر بالقدمين أو اليدين: لا يوجد";
            }
            $severeStr = !empty($severeRegions) ? implode(', ', $severeRegions) : 'لا يوجد';
            $moderateStr = !empty($moderateRegions) ? implode(', ', $moderateRegions) : 'لا يوجد';
            $descParts[] = "مناطق الألم: شديد [{$severeStr}] | متوسط [{$moderateStr}]";
            $descParts[] = "المساج العلاجي [التكنيك: {$massageCalc['technique']} | عدد التكنيكات: {$massageCalc['total_techniques']} | السعر: {$massageCalc['total_price']} ج.م | المدة: {$massageCalc['duration']} دقيقة]";
            $chiroNames = $chiroCalc['active_group_names'] ?? $chiroCalc['active_groups_names'] ?? [];
            $chiroGroupsStr = !empty($chiroNames) ? implode(' + ', $chiroNames) : 'لا يوجد';
            $descParts[] = "الكيروبراكتيك العلاجي [المناطق: {$chiroGroupsStr} | عدد التكنيكات: {$chiroCalc['total_techniques']} | السعر: {$chiroCalc['total_price']} ج.م | المدة: {$chiroCalc['duration']} دقيقة]";
            
            $hasSevere = count($severeRegions) > 0;
            if ($protocol === 'intensive') {
                $expectedSessionsPlan = $hasSevere ? '5 إلى 7 سيشن (ويفضل 3 سيشن أسبوعياً)' : '3 إلى 5 سيشن (ويفضل 2 سيشن أسبوعياً)';
            } else {
                $expectedSessionsPlan = $hasSevere ? '9 إلى 12 سيشن (ويفضل 3 سيشن أسبوعياً)' : '5 إلى 7 سيشن (ويفضل 2 سيشن أسبوعياً)';
            }
            $descParts[] = "الخطة المقترحة [عدد السيشن المتوقعة: {$expectedSessionsPlan}]";

            $serviceType = 'مساج علاجي + كيروبراكتيك علاجي';

            // Region repetitions maps
            $bloodTypeKey = in_array(strtoupper($bloodType), ['A', 'B', 'AB', 'O']) ? strtoupper($bloodType) : 'O';
            $bracket = \App\Helpers\TherapeuticMassageHelper::getWeightBracket($weight);
            $sevRepMap = \App\Helpers\TherapeuticMassageHelper::$severeTechniqueMap[$bloodTypeKey][$bracket] ?? [];
            $modRepMap = \App\Helpers\TherapeuticMassageHelper::$moderateTechniqueMap ?? [];

            $processedAttendees[] = [
                'name' => $name,
                'phone' => $phone,
                'gender' => $gender,
                'numbness' => $numbness,
                'total_price' => $totalAttendeePrice,
                'total_duration' => $totalDuration,
                'protocol' => $protocol,
                'service_type' => $serviceType,
                'description' => implode(' | ', $descParts),
                'severe_regions' => $severeRegions,
                'moderate_regions' => $moderateRegions,
                'sev_rep_map' => $sevRepMap,
                'mod_rep_map' => $modRepMap,
            ];

            $totalSessionsPrice += $totalAttendeePrice;
            $groupGendersAndDurations[] = [
                'gender' => $gender,
                'duration' => $totalDuration
            ];
            if ($totalDuration > $totalGroupDuration) {
                $totalGroupDuration = $totalDuration;
            }
        }

        $urgentFee = 0;
        if ($isUrgent) {
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        }

        // Blocked day check: Any booking on a blocked day/time automatically becomes urgent and incurs the urgent fee
        $matchingBlockedDays = \App\Models\BlockedDay::getMatchingBlockedDays($bookingDate);
        $isBlocked = false;
        $startMin = $this->timeToMinutes($bookingTime);
        $endMin = $startMin + $totalGroupDuration;

        foreach ($matchingBlockedDays as $bd) {
            if (is_null($bd->start_time) && is_null($bd->end_time)) {
                $isBlocked = true;
                break;
            } else {
                $bStart = $this->timeToMinutes($bd->start_time);
                $bEnd = $this->timeToMinutes($bd->end_time);
                if (max($startMin, $bStart) < min($endMin, $bEnd)) {
                    $isBlocked = true;
                    break;
                }
            }
        }

        if ($isBlocked && !$isUrgent) {
            $isUrgent = true;
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        }

        // Duplicate submission guard & Capacity check for all group attendees
        $lock = \Illuminate\Support\Facades\Cache::lock('booking_submit_' . md5(($processedAttendees[0]['phone'] ?? '') . '_' . $bookingDate), 10);
        $lock->block(5);
        try {
            if ($existingBooking = $this->findRecentDuplicateBooking($processedAttendees, $bookingDate, $bookingTime, 'علاجية')) {
                return redirect()->route('payment.kashier.pay', ['id' => $existingBooking->id]);
            }
        } finally {
            optional($lock)->release();
        }
        $startMin = $this->timeToMinutes($bookingTime);
        if (!$this->isSlotAvailable($bookingDate, $groupGendersAndDurations, $startMin)) {
            return redirect()->back()->withInput()->withErrors(['therapeutic_time' => 'عذراً، هذا الوقت غير متاح لتجاوز الحد الأقصى للحجوزات المتزامنة لمجموعتكم.']);
        }

        // Coupon discount
        $couponCode = $request->input('therapeutic_coupon_code') ?? $request->input('coupon_code');
        $coupon = null;
        $couponDiscount = 0;
        if ($couponCode) {
            $coupon = \App\Models\Coupon::where('code', trim($couponCode))->first();
            if (!$coupon) {
                $coupon = \App\Models\Coupon::whereRaw('UPPER(code) = ?', [strtoupper(trim($couponCode))])->first();
            }
            if ($coupon && $coupon->isValidFor($bookingDate, $totalSessionsPrice)) {
                $couponDiscount = $coupon->calculateDiscountFor($totalSessionsPrice);
            }
        }

        // Save requests to database (parent + children)
        $parentBooking = null;

        // Calculate total net deposit across all attendees to determine group gross commission
        $totalNetDeposit = 0;
        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);
            $indPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            if ($isFirst && $couponDiscount > 0) {
                $indPrice = max(0, $indPrice - $couponDiscount);
            }
            $totalNetDeposit += (int) ceil($indPrice * 0.40);
        }

        $kashierService = app(\App\Services\KashierService::class);
        $totalGrossDeposit = (int) $kashierService->calculateGrossAmount($totalNetDeposit);
        $commissionDiff = $totalGrossDeposit - $totalNetDeposit;

        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);

            $individualPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            if ($isFirst && $couponDiscount > 0) {
                $individualPrice = max(0, $individualPrice - $couponDiscount);
            }
            $deposit = (int) ceil($individualPrice * 0.40);

            // Add commission difference to parent booking
            if ($isFirst && $commissionDiff > 0) {
                $individualPrice += $commissionDiff;
                $deposit += $commissionDiff;
            }

            $bookingDesc = $att['description'];
            if ($isFirst && $isUrgent) {
                $bookingDesc .= " | الحجز المستعجل [رسوم إضافية: {$urgentFee} ج.م]";
            }
            if ($isFirst && $couponDiscount > 0 && $coupon) {
                $bookingDesc .= " | كوبون الخصم [الكود: {$coupon->code} | الخصم: {$couponDiscount} ج.م]";
            }

            $booking = BookingRequest::create([
                'parent_id' => $isFirst ? null : $parentBooking->id,
                'name' => $att['name'],
                'phone' => $att['phone'],
                'gender' => $att['gender'],
                'numbness' => $att['numbness'] ?? 'لا يوجد',
                'booking_type' => 'علاجية',
                'service_type' => $att['service_type'],
                'packages' => [$att['protocol']],
                'total_price' => $individualPrice,
                'total_duration' => $att['total_duration'],
                'description' => $bookingDesc,
                'date' => $bookingDate,
                'time' => $bookingTime,
                'status' => 'pending',
                'deposit' => $deposit,
                'user_agreement' => $userAgreement,
                'is_urgent' => $isUrgent,
                'coupon_code' => $isFirst && $coupon ? $coupon->code : null,
                'coupon_discount' => $isFirst ? $couponDiscount : 0,
                'payment_status' => 'unpaid',
                'payment_method' => 'kashier',
            ]);

            if ($isFirst) {
                $parentBooking = $booking;
                if ($coupon && $couponDiscount > 0) {
                    $coupon->increment('uses');
                }
            }

            // Save regions for this attendee
            foreach ($att['severe_regions'] as $rNum) {
                $booking->regions()->create([
                    'region_number' => $rNum,
                    'repetitions' => $att['sev_rep_map'][$rNum] ?? 1,
                ]);
            }
            foreach ($att['moderate_regions'] as $rNum) {
                $booking->regions()->create([
                    'region_number' => $rNum,
                    'repetitions' => $att['mod_rep_map'][$rNum] ?? 1,
                ]);
            }
        }

        // Email notification
        try {
            $recipient = config('mail.to_address') ?? config('mail.from.address') ?? 'ninjahunted26@gmail.com';
            if ($recipient && $parentBooking) {
                $parentBooking->load('children');
                $isGroup = $parentBooking->children && $parentBooking->children->count() > 0;
                $emailSubject = ($isGroup ? 'طلب حجز سيشن علاجية جماعية جديدة - ' : 'طلب حجز سيشن علاجية جديدة - ') . $parentBooking->name;

                \Illuminate\Support\Facades\Mail::to($recipient)
                    ->send(new \App\Mail\NewRequestMail($parentBooking, $emailSubject));
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to send therapeutic request email notification: ' . $e->getMessage());
        }

        return redirect()->route('payment.kashier.pay', ['id' => $parentBooking->id]);
    }

    // Store Consultation (موعد مع مختص)
    public function storeConsultation(Request $request)
    {
        $request->validate([
            'attendees' => 'required|array|min:1',
            'attendees.*.name' => 'required|string|max:255',
            'attendees.*.phone' => 'required|string|max:255',
            'attendees.*.gender' => 'required|string|in:male,female',
            'attendees.*.age' => 'nullable|numeric|between:1,120',
            'attendees.*.blood_type' => 'nullable|string',
            'attendees.*.weight' => 'nullable|numeric|between:10,350',
            'attendees.*.notes' => 'nullable|string|max:2000',
            'attendees.*.numbness' => 'nullable|string',
            'consultation_date' => 'nullable|date',
            'consultation_time' => 'nullable|string',
            'date' => 'nullable|date',
            'time' => 'nullable|string',
            'consultation_user_agreement' => 'nullable|string',
            'user_agreement' => 'nullable|string',
            'consultation_is_urgent' => 'nullable|boolean',
            'is_urgent' => 'nullable|boolean',
            'consultation_coupon_code' => 'nullable|string',
            'coupon_code' => 'nullable|string',
        ]);

        $bookingDate = $request->input('consultation_date') ?? $request->input('date');
        $bookingTime = $request->input('consultation_time') ?? $request->input('time');
        $isUrgent = $request->boolean('consultation_is_urgent', false) || $request->boolean('is_urgent', false);
        $userAgreement = $request->input('consultation_user_agreement') ?? $request->input('user_agreement');
        $urgentFee = $isUrgent ? (int)\App\Models\Setting::get('urgent_booking_fee', 200) : 0;

        if (!$bookingDate) {
            return redirect()->back()->withInput()->withErrors(['consultation_date' => 'يرجى اختيار تاريخ الموعد.']);
        }
        if (!$bookingTime) {
            return redirect()->back()->withInput()->withErrors(['consultation_time' => 'يرجى اختيار وقت الموعد المتاح.']);
        }
        if ($userAgreement !== 'موافق') {
            return redirect()->back()->withInput()->withErrors(['consultation_user_agreement' => 'يجب الموافقة على شروط الحجز ومقدم الجدية لتأكيد الحجز.']);
        }

        $today = date('Y-m-d');
        if ($bookingDate < $today) {
            return redirect()->back()->withInput()->withErrors(['consultation_date' => 'لا يمكن حجز موعد في الماضي.']);
        }

        $bookingTimestamp = strtotime($bookingDate . ' ' . $bookingTime);
        if (($bookingTimestamp - time()) < (40 * 60)) {
            return redirect()->back()->withInput()->withErrors(['consultation_time' => 'يجب أن يكون موعد الحجز بعد 40 دقيقة من الآن على الأقل.']);
        }

        $attendeesInput = $request->input('attendees', []);
        $processedAttendees = [];
        $totalSessionsPrice = 0;
        $totalGroupDuration = 20;
        $groupGendersAndDurations = [];

        foreach ($attendeesInput as $index => $attData) {
            $name = $attData['name'];
            $phone = $attData['phone'];
            $gender = $attData['gender'];
            $age = !empty($attData['age']) ? (int)$attData['age'] : 30;
            $weight = !empty($attData['weight']) ? (float)$attData['weight'] : 70;
            $bloodType = $attData['blood_type'] ?? 'O';
            if ($bloodType === 'dont_know' || empty($bloodType)) {
                $bloodType = 'O';
            }
            $notes = trim($attData['notes'] ?? ($attData['complaint'] ?? ''));
            $numbness = $attData['numbness'] ?? 'لا يوجد';

            $duration = 20;
            $price = 200.0;

            $descParts = [];
            $descParts[] = "نوع الجلسة: موعد مع مختص [استشارة]";
            $descParts[] = "بيانات المريض: السن ({$age}) | فصيلة الدم ({$bloodType}) | الوزن ({$weight} كجم)";
            if (!empty($numbness) && $numbness !== 'لا يوجد') {
                $descParts[] = "تنميل أو خدر بالقدمين أو اليدين: {$numbness}";
            } else {
                $descParts[] = "تنميل أو خدر بالقدمين أو اليدين: لا يوجد";
            }
            if (!empty($notes)) {
                $descParts[] = "الشكوى أو سبب الاستشارة: {$notes}";
            }
            $descParts[] = "مدة الموعد: 20 دقيقة | السعر: 200.00 ج.م";

            $processedAttendees[] = [
                'name' => $name,
                'phone' => $phone,
                'gender' => $gender,
                'age' => $age,
                'weight' => $weight,
                'blood_type' => $bloodType,
                'notes' => $notes,
                'numbness' => $numbness,
                'total_price' => $price,
                'total_duration' => $duration,
                'description' => implode(' | ', $descParts),
            ];

            $totalSessionsPrice += $price;
            $groupGendersAndDurations[] = [
                'gender' => $gender,
                'duration' => $duration
            ];
        }

        // Validate blocked day: Any booking on a blocked day/time automatically becomes urgent and incurs the urgent fee
        $matchingBlockedDays = \App\Models\BlockedDay::getMatchingBlockedDays($bookingDate);
        $isBlocked = false;
        $startMin = $this->timeToMinutes($bookingTime);
        $endMin = $startMin + $totalGroupDuration;

        foreach ($matchingBlockedDays as $bd) {
            if (is_null($bd->start_time) && is_null($bd->end_time)) {
                $isBlocked = true;
                break;
            } else {
                $bStart = $this->timeToMinutes($bd->start_time);
                $bEnd = $this->timeToMinutes($bd->end_time);
                if (max($startMin, $bStart) < min($endMin, $bEnd)) {
                    $isBlocked = true;
                    break;
                }
            }
        }

        if ($isBlocked && !$isUrgent) {
            $isUrgent = true;
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
        }

        // Duplicate submission guard & Capacity check
        $lock = \Illuminate\Support\Facades\Cache::lock('booking_submit_' . md5(($processedAttendees[0]['phone'] ?? '') . '_' . $bookingDate), 10);
        $lock->block(5);
        try {
            if ($existingBooking = $this->findRecentDuplicateBooking($processedAttendees, $bookingDate, $bookingTime, 'موعد مع مختص')) {
                return redirect()->route('payment.kashier.pay', ['id' => $existingBooking->id]);
            }
        } finally {
            optional($lock)->release();
        }
        $startMin = $this->timeToMinutes($bookingTime);
        if (!$this->isSlotAvailable($bookingDate, $groupGendersAndDurations, $startMin)) {
            return redirect()->back()->withInput()->withErrors(['consultation_time' => 'عذراً، هذا الوقت غير متاح لتجاوز الحد الأقصى للحجوزات المتزامنة لمجموعتكم.']);
        }

        // Coupon discount
        $couponCode = $request->input('consultation_coupon_code') ?? $request->input('coupon_code');
        $coupon = null;
        $couponDiscount = 0;
        if ($couponCode) {
            $coupon = \App\Models\Coupon::where('code', trim($couponCode))->first();
            if (!$coupon) {
                $coupon = \App\Models\Coupon::whereRaw('UPPER(code) = ?', [strtoupper(trim($couponCode))])->first();
            }
            if ($coupon && $coupon->isValidFor($bookingDate, $totalSessionsPrice)) {
                $couponDiscount = $coupon->calculateDiscountFor($totalSessionsPrice);
            }
        }

        // Save requests (parent + children)
        $parentBooking = null;

        // Calculate total net deposit across all attendees to determine group gross commission
        $totalNetDeposit = 0;
        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);
            $indPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            if ($isFirst && $couponDiscount > 0) {
                $indPrice = max(0, $indPrice - $couponDiscount);
            }
            $totalNetDeposit += (int) $indPrice;
        }

        $kashierService = app(\App\Services\KashierService::class);
        $totalGrossDeposit = (int) $kashierService->calculateGrossAmount($totalNetDeposit);
        $commissionDiff = $totalGrossDeposit - $totalNetDeposit;

        foreach ($processedAttendees as $index => $att) {
            $isFirst = ($index === 0);

            $individualPrice = $att['total_price'] + ($isFirst ? $urgentFee : 0);
            if ($isFirst && $couponDiscount > 0) {
                $individualPrice = max(0, $individualPrice - $couponDiscount);
            }
            // Deposit is 100% of the total price (200 EGP per person + urgent fee)
            $deposit = (int)$individualPrice;

            if ($isFirst && $commissionDiff > 0) {
                $individualPrice += $commissionDiff;
                $deposit += $commissionDiff;
            }

            $bookingDesc = $att['description'];
            if ($isFirst && $isUrgent) {
                $bookingDesc .= " | الحجز المستعجل [رسوم إضافية: {$urgentFee} ج.م]";
            }
            if ($isFirst && $couponDiscount > 0 && $coupon) {
                $bookingDesc .= " | كوبون الخصم [الكود: {$coupon->code} | الخصم: {$couponDiscount} ج.م]";
            }

            $booking = BookingRequest::create([
                'parent_id' => $isFirst ? null : $parentBooking->id,
                'name' => $att['name'],
                'phone' => $att['phone'],
                'gender' => $att['gender'],
                'numbness' => $att['numbness'] ?? 'لا يوجد',
                'booking_type' => 'موعد مع مختص',
                'service_type' => 'موعد مع مختص',
                'packages' => ['consultation'],
                'total_price' => $individualPrice,
                'total_duration' => $att['total_duration'],
                'description' => $bookingDesc,
                'date' => $bookingDate,
                'time' => $bookingTime,
                'status' => 'pending',
                'deposit' => $deposit,
                'user_agreement' => $userAgreement,
                'is_urgent' => $isUrgent,
                'coupon_code' => $isFirst && $coupon ? $coupon->code : null,
                'coupon_discount' => $isFirst ? $couponDiscount : 0,
                'payment_status' => 'unpaid',
                'payment_method' => 'kashier',
            ]);

            if ($isFirst) {
                $parentBooking = $booking;
                if ($coupon && $couponDiscount > 0) {
                    $coupon->increment('uses');
                }
            }
        }

        // Email notification
        try {
            $recipient = config('mail.to_address') ?? config('mail.from.address') ?? 'ninjahunted26@gmail.com';
            if ($recipient && $parentBooking) {
                $parentBooking->load('children');
                $isGroup = $parentBooking->children && $parentBooking->children->count() > 0;
                $emailSubject = ($isGroup ? 'طلب حجز موعد جماعي مع مختص جديد - ' : 'طلب حجز موعد مع مختص جديد - ') . $parentBooking->name;

                \Illuminate\Support\Facades\Mail::to($recipient)
                    ->send(new \App\Mail\NewRequestMail($parentBooking, $emailSubject));
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to send consultation request email notification: ' . $e->getMessage());
        }

        return redirect()->route('payment.kashier.pay', ['id' => $parentBooking->id]);
    }

    // AJAX Endpoint to get available times for a date and duration
    public function availableTimes(Request $request)
    {
        $date = $request->input('date');
        $isUrgent = $request->boolean('is_urgent', false);

        if (!$date) {
            return response()->json([]);
        }

        $attendeesInput = $request->input('attendees');
        if ($attendeesInput) {
            $attendees = is_string($attendeesInput) ? json_decode($attendeesInput, true) : $attendeesInput;
        } else {
            $attendees = [[
                'gender' => $request->input('gender'),
                'duration' => (int)$request->input('duration', 60)
            ]];
        }

        $attendees = array_filter($attendees, function($att) {
            return isset($att['gender']) && in_array($att['gender'], ['male', 'female']);
        });

        if (empty($attendees)) {
            return response()->json([]);
        }

        if (!$isUrgent && \App\Models\BlockedDay::isDateBlocked($date)) {
            $urgentFee = (int)\App\Models\Setting::get('urgent_booking_fee', 200);
            return response()->json([
                'is_blocked_day' => true,
                'urgent_required' => true,
                'urgent_fee' => $urgentFee,
                'error' => "هذا اليوم إجازة رسمية، وتم تفعيل الحجز المستعجل تلقائياً برسوم إضافية ({$urgentFee} ج.م) على الحجز."
            ]);
        }

        $hasFemale = false;
        $hasMale = false;
        $maxDuration = 0;
        foreach ($attendees as $att) {
            if ($att['gender'] === 'female') $hasFemale = true;
            if ($att['gender'] === 'male') $hasMale = true;
            if ($att['duration'] > $maxDuration) {
                $maxDuration = (int)$att['duration'];
            }
        }

        $duration = $maxDuration;

        // Boundary times
        if ($isUrgent) {
            $minHour = 0;      // Midnight
            $maxHour = 1410;   // 11:30 PM
        } else {
            $minHour = 0;
            $maxHour = 2400;

            if ($hasFemale) {
                $minHour = max($minHour, 870);  // 2:30 PM
                $maxHour = min($maxHour, 1260); // 9:00 PM
            }
            if ($hasMale) {
                $minHour = max($minHour, 540);  // 9:00 AM
                $maxHour = min($maxHour, 1500); // 1:00 AM next day
            }
        }

        // Base slot: Summer (3:00 PM only - removed 7:30 PM) vs Winter (2:00 PM only)
        $timeVal = strtotime($date);
        $month = (int)date('m', $timeVal);
        $day = (int)date('d', $timeVal);
        $isSummer = (($month >= 5 && $month <= 11) || ($month == 12 && $day == 1));
        $baseSlots = $isSummer ? [900] : [840];

        // Filter base slots to only include those within the gender's boundary
        $baseSlots = array_filter($baseSlots, function($base) use ($minHour, $maxHour) {
            return $base >= $minHour && $base <= $maxHour;
        });

        // Load partial block intervals (only if not urgent)
        $intervals = [];
        if (!$isUrgent) {
            $blockedDays = \App\Models\BlockedDay::getMatchingBlockedDays($date);
            foreach ($blockedDays as $bd) {
                if ($bd->start_time && $bd->end_time) {
                    $bStart = $this->timeToMinutes($bd->start_time);
                    $bEnd = $this->timeToMinutes($bd->end_time);
                    $intervals[] = [$bStart, $bEnd];
                }
            }
        }

        $isSlotFree = function($start, $duration) use ($date, $attendees, $intervals, $isUrgent) {
            // Check existing bookings concurrent capacity
            if (!$this->isSlotAvailable($date, $attendees, $start)) {
                return false;
            }
            // Check partial blocked days (only if not urgent)
            if (!$isUrgent) {
                $end = $start + $duration;
                foreach ($intervals as $interval) {
                    if (max($start, $interval[0]) < min($end, $interval[1]) - 5) {
                        return false;
                    }
                }
            }
            return true;
        };

        // Scan and generate available times
        $availableStartTimes = [];
        if ($isUrgent) {
            // Scan the entire 24h day in 30-min steps
            for ($time = $minHour; $time <= $maxHour; $time += 30) {
                if ($isSlotFree($time, $duration)) {
                    $availableStartTimes[] = $time;
                }
            }
        } else {
            // Standard slots: contiguous around existing bookings, base slots, and increment scans
            // Fetch visits intervals for this date
            [$visitIntervals, $handledRequestIds] = self::getVisitIntervalsForDate($date);

            // Fetch existing requests starts/ends for contiguous checking
            $existing = BookingRequest::whereDate('date', $date)
                ->where(function($query) {
                    $query->whereIn('status', ['pending', 'confirmed'])
                          ->orWhereNull('status');
                })
                ->where(function($query) use ($hasFemale, $hasMale) {
                    $genders = [];
                    if ($hasFemale) $genders[] = 'female';
                    if ($hasMale) $genders[] = 'male';
                    $query->whereIn('gender', $genders);
                    if ($hasMale) {
                        $query->orWhereNull('gender')->orWhere('gender', '');
                    }
                })
                ->get(['id', 'time', 'total_duration', 'duration']);

            $existingIntervals = [];

            // Add matching visit intervals
            foreach ($visitIntervals as $vInt) {
                if (($hasFemale && $vInt['gender'] === 'female') || ($hasMale && $vInt['gender'] === 'male')) {
                    $existingIntervals[] = [$vInt['start'], $vInt['end']];
                }
            }

            // Add request intervals (excluding those with a visit already)
            foreach ($existing as $booking) {
                if (!$booking->time) continue;
                if ($booking->id && in_array((int)$booking->id, $handledRequestIds)) continue;
                $startMin = self::timeToMinutes($booking->time);
                $dur = $booking->total_duration ?: (int)$booking->duration ?: 30;
                $existingIntervals[] = [$startMin, $startMin + $dur];
            }
            usort($existingIntervals, function($a, $b) { return $a[0] <=> $b[0]; });

            if (count($existingIntervals) === 0) {
                $availableStartTimes = $baseSlots;
            } else {
                // 1. First candidate: before the first booked session
                $firstInterval = $existingIntervals[0];
                $slot1 = $firstInterval[0] - $duration;
                if ($slot1 < $minHour) {
                    $slot1 = $minHour;
                }
                if ($isSlotFree($slot1, $duration)) {
                    $availableStartTimes[] = $slot1;
                }

                // 2. Second candidate: after the last booked session
                $lastInterval = $existingIntervals[count($existingIntervals) - 1];
                $slot2 = $lastInterval[1];
                if ($slot2 >= $minHour && $slot2 <= $maxHour && $isSlotFree($slot2, $duration)) {
                    $availableStartTimes[] = $slot2;
                }

                // 3. Try expanding adjacent slots contiguously
                if (count($availableStartTimes) < 2 && in_array($slot1, $availableStartTimes)) {
                    $slot1_prev = $slot1 - $duration;
                    if ($slot1_prev >= $minHour && $isSlotFree($slot1_prev, $duration)) {
                        $availableStartTimes[] = $slot1_prev;
                    }
                }

                if (count($availableStartTimes) < 2 && in_array($slot2, $availableStartTimes)) {
                    $slot2_next = $slot2 + $duration;
                    if ($slot2_next >= $minHour && $slot2_next <= $maxHour && $isSlotFree($slot2_next, $duration)) {
                        $availableStartTimes[] = $slot2_next;
                    }
                }

                // 4. Supplement with base slots
                foreach ($baseSlots as $base) {
                    if (count($availableStartTimes) >= 2) {
                        break;
                    }
                    if ($isSlotFree($base, $duration) && !in_array($base, $availableStartTimes)) {
                        $availableStartTimes[] = $base;
                    }
                }

                // 5. General fallback: scan in 30-minute increments from minHour
                if (count($availableStartTimes) < 2) {
                    for ($time = $minHour; $time <= $maxHour; $time += 30) {
                        if (count($availableStartTimes) >= 2) {
                            break;
                        }
                        if ($isSlotFree($time, $duration) && !in_array($time, $availableStartTimes)) {
                            $availableStartTimes[] = $time;
                        }
                    }
                }
                sort($availableStartTimes);
            }
        }

        // Filter out times that are less than 40 minutes from now (handles midnight transitions)
        $now = time();
        $availableStartTimes = array_values(array_filter($availableStartTimes, function($minutes) use ($date, $now) {
            $slotTimestamp = strtotime($date) + ($minutes * 60);
            return ($slotTimestamp - $now) >= 40 * 60;
        }));

        // For standard bookings, if all primary slots were filtered out (e.g. passed 40-min window),
        // scan forward in 30-min steps to find the first available slot
        if (!$isUrgent && empty($availableStartTimes)) {
            for ($time = $minHour; $time <= $maxHour; $time += 30) {
                $slotTimestamp = strtotime($date) + ($time * 60);
                if (($slotTimestamp - $now) >= 40 * 60 && $isSlotFree($time, $duration)) {
                    $availableStartTimes[] = $time;
                    break;
                }
            }
        }

        // Sort chronologically and return ONLY the first available slot for regular bookings
        sort($availableStartTimes);
        if (!$isUrgent && count($availableStartTimes) > 1) {
            $availableStartTimes = array_slice($availableStartTimes, 0, 1);
        }

        // Format output
        $formattedTimes = [];
        foreach ($availableStartTimes as $minutes) {
            $hrs = floor($minutes / 60);
            $mins = $minutes % 60;
            $timeStr = sprintf('%02d:%02d', $hrs, $mins);
            
            $displayHrs = $hrs % 12;
            if ($displayHrs === 0) {
                $displayHrs = 12;
            }
            $amPm = (($hrs % 24) >= 12) ? 'PM' : 'AM';
            
            $displayLabel = sprintf('%02d:%02d %s', $displayHrs, $mins, $amPm);
            if ($hrs >= 24) {
                $displayLabel .= ' (اليوم التالي)';
            }
            $formattedTimes[$timeStr] = $displayLabel;
        }

        return response()->json($formattedTimes);
    }

    public function checkTimeAvailability(Request $request)
    {
        $date = $request->input('date');
        $timeStr = $request->input('time');
        $isUrgent = $request->boolean('is_urgent', false);

        $attendeesInput = $request->input('attendees');
        if ($attendeesInput) {
            $attendees = is_string($attendeesInput) ? json_decode($attendeesInput, true) : $attendeesInput;
        } else {
            $attendees = [[
                'gender' => $request->input('gender'),
                'duration' => (int)$request->input('duration', 60)
            ]];
        }

        $attendees = array_filter($attendees, function($att) {
            return isset($att['gender']) && in_array($att['gender'], ['male', 'female']);
        });

        if (!$date || !$timeStr || empty($attendees)) {
            return response()->json(['available' => false, 'message' => 'الرجاء ملء جميع الحقول المطلوبة (التاريخ، تفاصيل الأشخاص، والوقت).']);
        }

        // 1. Check 40-minute lead time validation (cross-midnight absolute timestamp check)
        $bookingTimestamp = strtotime($date . ' ' . $timeStr);
        if (($bookingTimestamp - time()) < (40 * 60)) {
            return response()->json(['available' => false, 'message' => 'يجب أن يكون موعد الحجز بعد 40 دقيقة من الآن على الأقل.']);
        }

        $today = date('Y-m-d');
        if ($date < $today) {
            return response()->json(['available' => false, 'message' => 'لا يمكن حجز موعد في الماضي.']);
        }

        $startMin = $this->timeToMinutes($timeStr);

        $hasFemale = false;
        $hasMale = false;
        $maxDuration = 0;
        foreach ($attendees as $att) {
            if ($att['gender'] === 'female') $hasFemale = true;
            if ($att['gender'] === 'male') $hasMale = true;
            if ($att['duration'] > $maxDuration) {
                $maxDuration = (int)$att['duration'];
            }
        }

        // 2. Business hours check (only if not urgent)
        if (!$isUrgent) {
            if (\App\Models\BlockedDay::isDateBlocked($date)) {
                return response()->json(['available' => false, 'message' => 'عذراً، هذا اليوم إجازة ولا تتوفر به حجوزات رسمية.']);
            }

            // Boundary times
            $minHour = 0;
            $maxHour = 2400;
            $minLabel = '';
            $maxLabel = '';

            if ($hasFemale) {
                $minHour = max($minHour, 870);  // 2:30 PM
                $maxHour = min($maxHour, 1260); // 9:00 PM
                $minLabel = '2:30 PM';
                $maxLabel = '9:00 PM';
            }
            if ($hasMale) {
                $minHour = max($minHour, 540);  // 9:00 AM
                $maxHour = min($maxHour, 1500); // 1:00 AM next day
                if (empty($minLabel)) {
                    $minLabel = '9:00 AM';
                    $maxLabel = '1:00 AM (اليوم التالي)';
                } else {
                    $minLabel = '2:30 PM';
                    $maxLabel = '9:00 PM';
                }
            }

            $endMin = $startMin + $maxDuration;
            if ($startMin < $minHour || $startMin > $maxHour) {
                return response()->json(['available' => false, 'message' => "مواعيد العمل الرسمية لهذا الحجز الجماعي تبدأ من {$minLabel} وتصل حتى {$maxLabel}."]);
            }

            // Check partial blocked days
            $blockedDays = \App\Models\BlockedDay::getMatchingBlockedDays($date);
            foreach ($blockedDays as $bd) {
                if ($bd->start_time && $bd->end_time) {
                    $bStart = $this->timeToMinutes($bd->start_time);
                    $bEnd = $this->timeToMinutes($bd->end_time);
                    if (max($startMin, $bStart) < min($endMin, $bEnd)) {
                        return response()->json(['available' => false, 'message' => 'هذا الوقت يتقاطع مع فترة استراحة أو وقت مغلق بالنظام.']);
                    }
                }
            }
        }

        // 3. Concurrent capacity check
        if (!$this->isSlotAvailable($date, $attendees, $startMin)) {
            return response()->json(['available' => false, 'message' => 'عذراً، تم تجاوز الحد الأقصى للحجوزات المتزامنة في هذا الوقت لمجموعتكم.']);
        }

        return response()->json(['available' => true, 'message' => 'هذا الوقت متاح للحجز!']);
    }

    public function isSlotAvailable($date, $genderOrAttendees, $candidateStart, $duration = null, $excludeId = null)
    {
        if (is_array($genderOrAttendees)) {
            $attendees = $genderOrAttendees;
            $excludeIds = is_array($excludeId) ? $excludeId : ($excludeId ? [$excludeId] : []);
        } else {
            $attendees = [[
                'gender' => $genderOrAttendees,
                'duration' => $duration ?: 60
            ]];
            $excludeIds = $excludeId ? [$excludeId] : [];
        }

        $maxGroupDuration = collect($attendees)->max('duration') ?: 60;
        $candidateEnd = $candidateStart + $maxGroupDuration;

        // Fetch settings
        $maxFemaleBookings = (int)\App\Models\Setting::get('max_female_bookings', 1);
        $maxMaleBookings = (int)\App\Models\Setting::get('max_male_bookings', 3);
        $maxTotalBookings = (int)\App\Models\Setting::get('max_total_bookings', 3);

        // Fetch visits intervals for this date
        [$visitIntervals, $handledRequestIds] = self::getVisitIntervalsForDate($date);

        // Fetch existing requests
        $existing = BookingRequest::whereDate('date', $date)
            ->when(!empty($excludeIds), fn($q) => $q->whereNotIn('id', $excludeIds))
            ->where(function($query) {
                $query->whereIn('status', ['pending', 'confirmed'])
                      ->orWhereNull('status');
            })
            ->get(['id', 'time', 'total_duration', 'duration', 'gender']);

        $overlapping = [];

        // 1. Overlapping visits (skip if visit belongs to an excluded request)
        foreach ($visitIntervals as $vInt) {
            if (!empty($vInt['request_id']) && in_array((int)$vInt['request_id'], $excludeIds)) {
                continue;
            }

            if (max($candidateStart, $vInt['start']) < min($candidateEnd, $vInt['end']) - 5) {
                $overlapping[] = [
                    'start' => $vInt['start'],
                    'end' => $vInt['end'],
                    'gender' => $vInt['gender'] ?: 'male',
                ];
            }
        }

        // 2. Overlapping requests (skip if already accounted for by a visit)
        foreach ($existing as $booking) {
            if (!$booking->time) continue;
            if ($booking->id && in_array((int)$booking->id, $handledRequestIds)) {
                continue;
            }

            $startMin = self::timeToMinutes($booking->time);
            $dur = $booking->total_duration ?: (int)$booking->duration ?: 30;
            $endMin = $startMin + $dur;

            if (max($candidateStart, $startMin) < min($candidateEnd, $endMin) - 5) {
                $overlapping[] = [
                    'start' => $startMin,
                    'end' => $endMin,
                    'gender' => $booking->gender ?: 'male',
                ];
            }
        }

        $testPoints = [$candidateStart];
        foreach ($overlapping as $o) {
            if ($o['start'] > $candidateStart && $o['start'] < $candidateEnd) {
                $testPoints[] = $o['start'];
            }
        }
        foreach ($attendees as $att) {
            $attEnd = $candidateStart + $att['duration'];
            if ($attEnd > $candidateStart && $attEnd < $candidateEnd) {
                $testPoints[] = $attEnd;
            }
        }
        $testPoints = array_unique($testPoints);
        sort($testPoints);

        foreach ($testPoints as $t) {
            $femalesCount = 0;
            $malesCount = 0;

            // Count group attendees that overlap this test point
            foreach ($attendees as $att) {
                $attStart = $candidateStart;
                $attEnd = $candidateStart + $att['duration'];
                if ($t >= $attStart && $t < $attEnd - 5) {
                    if ($att['gender'] === 'female') {
                        $femalesCount++;
                    } else {
                        $malesCount++;
                    }
                }
            }

            // Count database bookings & visits that overlap this test point
            foreach ($overlapping as $o) {
                if ($t >= $o['start'] && $t < $o['end'] - 5) {
                    if ($o['gender'] === 'female') {
                        $femalesCount++;
                    } else {
                        $malesCount++;
                    }
                }
            }

            if ($femalesCount > $maxFemaleBookings) {
                return false;
            }
            if ($malesCount > $maxMaleBookings) {
                return false;
            }
            if (($femalesCount + $malesCount) > $maxTotalBookings) {
                return false;
            }
        }

        return true;
    }

    public function validateCoupon(Request $request)
    {
        $code = $request->input('code');
        $totalPrice = (float)$request->input('total_price', 0);
        $date = $request->input('date');

        if (!$code) {
            return response()->json([
                'valid' => false,
                'message' => 'يرجى إدخال كود الكوبون.'
            ]);
        }

        $coupon = \App\Models\Coupon::where('code', trim($code))->first();
        if (!$coupon) {
            $coupon = \App\Models\Coupon::whereRaw('UPPER(code) = ?', [strtoupper(trim($code))])->first();
        }

        if (!$coupon) {
            return response()->json([
                'valid' => false,
                'message' => 'كود الكوبون غير صحيح.'
            ]);
        }

        if (!$coupon->is_active) {
            return response()->json([
                'valid' => false,
                'message' => 'هذا الكوبون غير نشط حالياً.'
            ]);
        }

        if ($coupon->expires_at && \Carbon\Carbon::parse($date)->greaterThan($coupon->expires_at)) {
            return response()->json([
                'valid' => false,
                'message' => 'انتهت صلاحية هذا الكوبون.'
            ]);
        }

        if ($coupon->max_uses !== null && $coupon->uses >= $coupon->max_uses) {
            return response()->json([
                'valid' => false,
                'message' => 'تم استهلاك الحد الأقصى لاستخدام هذا الكوبون.'
            ]);
        }

        if ($totalPrice < $coupon->min_booking_value) {
            return response()->json([
                'valid' => false,
                'message' => 'قيمة الحجز أقل من الحد الأدنى لتفعيل هذا الكوبون (' . $coupon->min_booking_value . ' ج.م).'
            ]);
        }

        $discount = $coupon->calculateDiscountFor($totalPrice);

        return response()->json([
            'valid' => true,
            'code' => $coupon->code,
            'type' => $coupon->type,
            'value' => $coupon->value,
            'discount' => $discount,
            'discount_amount' => $discount,
            'message' => 'تم تطبيق الكوبون بنجاح! خصم بقيمة ' . $discount . ' ج.م.'
        ]);
    }

    public static function timeToMinutes($timeStr)
    {
        if (is_null($timeStr) || $timeStr === '') return 0;
        $timeStr = trim((string)$timeStr);

        if (stripos($timeStr, 'PM') !== false || stripos($timeStr, 'AM') !== false) {
            $timestamp = strtotime($timeStr);
            return ((int)date('H', $timestamp) * 60) + (int)date('i', $timestamp);
        }

        if (str_contains($timeStr, ':')) {
            $parts = explode(':', $timeStr);
            $hrs = (int)$parts[0];
            $mins = (int)($parts[1] ?? 0);
            if ($hrs >= 1 && $hrs <= 8) {
                $hrs += 12;
            }
            return ($hrs * 60) + $mins;
        }

        if (is_numeric($timeStr)) {
            $floatVal = (float)$timeStr;
            $hrs = (int)floor($floatVal);
            $fraction = $floatVal - $hrs;
            if ($hrs >= 1 && $hrs <= 8) {
                $hrs += 12;
            }
            return (int)round(($hrs * 60) + ($fraction * 60));
        }

        return 0;
    }

    /**
     * Get booked intervals and attendee genders from visits table for a given date.
     *
     * @param string $date
     * @return array [array $intervals, array $handledRequestIds]
     */
    public static function getVisitIntervalsForDate($date)
    {
        $visits = Visit::whereDate('date', $date)
            ->with(['client', 'request'])
            ->get();

        $intervals = [];
        $handledRequestIds = [];

        foreach ($visits as $visit) {
            if ($visit->request_id) {
                $handledRequestIds[] = (int)$visit->request_id;
            }

            $startMin = self::timeToMinutes($visit->hour);
            if ($startMin <= 0 && empty($visit->hour)) {
                continue;
            }

            $dur = 30;
            if ($visit->request_id && $visit->request) {
                $dur = (int)($visit->request->total_duration ?: $visit->request->duration ?: 30);
            } elseif (!empty($visit->complaint)) {
                if (preg_match('/المدة:\s*(\d+(?:\.\d+)?)\s*دقيقة/u', $visit->complaint, $m)) {
                    $dur = (int)$m[1];
                } elseif (preg_match('/مدة الموعد:\s*(\d+(?:\.\d+)?)\s*دقيقة/u', $visit->complaint, $m)) {
                    $dur = (int)$m[1];
                }
            }

            if ($visit->type === 'حجز غرفة' && $dur < 15) {
                $dur = (int)\App\Models\Setting::get('room_rental_duration', 60);
            }
            if ($dur <= 0) {
                $dur = 30;
            }

            $endMin = $startMin + $dur;

            // Check if multiple attendees exist in room rental notes
            if ($visit->type === 'حجز غرفة' && !empty($visit->notes)) {
                $maleCount = substr_count($visit->notes, '(ذكر)');
                $femaleCount = substr_count($visit->notes, '(أنثى)');
                if ($maleCount + $femaleCount > 0) {
                    for ($i = 0; $i < $maleCount; $i++) {
                        $intervals[] = [
                            'start' => $startMin,
                            'end' => $endMin,
                            'gender' => 'male',
                            'request_id' => $visit->request_id,
                            'source' => 'visit',
                        ];
                    }
                    for ($i = 0; $i < $femaleCount; $i++) {
                        $intervals[] = [
                            'start' => $startMin,
                            'end' => $endMin,
                            'gender' => 'female',
                            'request_id' => $visit->request_id,
                            'source' => 'visit',
                        ];
                    }
                    continue;
                }
            }

            $gender = $visit->client?->gender ?: 'male';
            $intervals[] = [
                'start' => $startMin,
                'end' => $endMin,
                'gender' => $gender,
                'request_id' => $visit->request_id,
                'source' => 'visit',
            ];
        }

        return [$intervals, array_unique($handledRequestIds)];
    }

    protected function findRecentDuplicateBooking(array $processedAttendees, string $bookingDate, string $bookingTime, string $bookingType): ?BookingRequest
    {
        if (empty($processedAttendees)) {
            return null;
        }
        $first = $processedAttendees[0];
        return BookingRequest::whereNull('parent_id')
            ->where('phone', trim($first['phone']))
            ->where('name', trim($first['name']))
            ->whereDate('date', $bookingDate)
            ->where('time', $bookingTime)
            ->where('booking_type', $bookingType)
            ->where('payment_status', 'unpaid')
            ->where('status', '!=', 'canceled')
            ->where('created_at', '>=', now()->subMinutes(15))
            ->latest('id')
            ->first();
    }
}