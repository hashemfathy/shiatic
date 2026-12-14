<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Visit extends Model
{
    use HasFactory;

    protected $fillable = [
        'complaint',
        'price',
        'date',
        'hour',
        'type',
        'status',
        'completed_at',
        'duration',
        'client_id',
        'protocol_id',
        'notes',
        'paid',
        'kashier_paid',
        'cash_paid',
        'due_to',
        'due_from',
        'discount_percentage',
        'improvement_percentage',
        'request_id',
        'coupon_code',
        'coupon_discount',
        'numbness',
    ];

    protected $casts = [
        'price' => 'float',
        'paid' => 'float',
        'kashier_paid' => 'float',
        'cash_paid' => 'float',
        'due_to' => 'float',
        'due_from' => 'float',
        'discount_percentage' => 'float',
        'coupon_discount' => 'float',
        'completed_at' => 'datetime',
    ];

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function markAsCompleted(): void
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => $this->completed_at ?: now(),
        ]);

        // Refresh daily payroll for this visit's date so completed session salaries are reflected immediately
        if ($this->date) {
            try {
                \App\Services\FinancialService::generateDailyPayroll(\Carbon\Carbon::parse($this->date)->toDateString());
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to auto-refresh payroll on visit completion: ' . $e->getMessage());
            }
        }
    }

    protected static function booted()
    {
        static::saving(function (Visit $visit) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('visits', 'status')) {
                if (empty($visit->status)) {
                    $visit->status = 'pending';
                }
            }
            // Ensure kashier_paid and cash_paid are synced if not explicitly set
            $finalPrice = (float) ($visit->price ?? 0);
            $paid = (float) ($visit->paid ?? 0);
            $kashierPaid = (float) ($visit->kashier_paid ?? 0);
            $cashPaid = (float) ($visit->cash_paid ?? 0);
            $dueFrom = (float) ($visit->due_from ?? 0);

            $isExplicitDeferredOrRoomRental = $dueFrom > 0 || ($visit->type === 'حجز غرفة' && $visit->paid !== null);

            if ($isExplicitDeferredOrRoomRental) {
                $visit->kashier_paid = round($kashierPaid, 2);
                if ($cashPaid == 0 && $kashierPaid == 0 && $paid > 0) {
                    $cashPaid = $paid;
                }
                $visit->cash_paid = round($cashPaid, 2);
                $visit->paid = round((float) $visit->kashier_paid + (float) $visit->cash_paid, 2);
                $visit->due_from = max(0.0, round($finalPrice - (float) $visit->paid, 2));
                $visit->due_to = max(0.0, round((float) $visit->paid - $finalPrice, 2));
            } else {
                if ($kashierPaid == 0 && $cashPaid == 0) {
                    if ($visit->request_id) {
                        $req = Request::find($visit->request_id);
                        if ($req && $req->isKashierPaidVerified()) {
                            $kashierPaid = $req->getVerifiedKashierAmount();
                        }
                    }
                    $targetTotal = $paid > 0 ? $paid : $finalPrice;
                    $cashPaid = max(0, round($targetTotal - $kashierPaid, 2));
                    $visit->kashier_paid = round($kashierPaid, 2);
                    $visit->cash_paid = $cashPaid;
                }

                if ($visit->paid === null || $visit->paid == 0) {
                    $visit->paid = round((float)$visit->kashier_paid + (float)$visit->cash_paid, 2);
                }
            }
        });
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function request()
    {
        return $this->belongsTo(Request::class, 'request_id');
    }

    public function protocol()
    {
        return $this->belongsTo(Protocol::class, 'protocol_id');
    }

    public function sessions()
    {
        return $this->hasMany(Session::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'visit_id');
    }

    /**
     * Get the net Kashier portion of the final price.
     * Deposit is ONLY considered paid via Kashier if request payment_status === 'paid' AND transaction_id is present.
     */
    public function getEffectiveKashierAmount(): float
    {
        $finalPrice = (float) ($this->price ?? 0);
        if ((float)$this->kashier_paid > 0 || (float)$this->cash_paid > 0) {
            return round((float) $this->kashier_paid, 2);
        }

        if ($this->request && $this->request->isKashierPaidVerified()) {
            $deposit = $this->request->getVerifiedKashierAmount();
            return round(min($finalPrice, $deposit), 2);
        }

        return 0.0;
    }

    /**
     * Get the Cash portion of the final price
     */
    public function getEffectiveCashAmount(): float
    {
        if ((float) ($this->due_from ?? 0) > 0 || $this->type === 'حجز غرفة') {
            return round((float) ($this->cash_paid ?? 0), 2);
        }

        $finalPrice = (float) ($this->price ?? 0);
        if ((float)$this->kashier_paid > 0 || (float)$this->cash_paid > 0) {
            return round((float) $this->cash_paid, 2);
        }

        $kashier = $this->getEffectiveKashierAmount();
        return max(0.0, round($finalPrice - $kashier, 2));
    }
}
