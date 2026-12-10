<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'description',
        'type',
        'direction',
        'value',
        'payment_method',
        'status',
        'wallet_number',
        'reference_number',
        'transaction_date',
        'employee_id',
        'visit_id',
        'expense_id',
        'paid_at',
        'meta',
    ];

    protected $casts = [
        'value' => 'float',
        'transaction_date' => 'date',
        'paid_at' => 'datetime',
        'meta' => 'array',
    ];

    protected static function booted()
    {
        static::creating(function (Transaction $transaction) {
            if (empty($transaction->transaction_date)) {
                $transaction->transaction_date = now()->toDateString();
            }
            if ($transaction->employee_id && empty($transaction->wallet_number)) {
                $emp = Employee::find($transaction->employee_id);
                if ($emp && $emp->wallet_number) {
                    $transaction->wallet_number = $emp->wallet_number;
                }
            }
        });
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function visit()
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }
}
