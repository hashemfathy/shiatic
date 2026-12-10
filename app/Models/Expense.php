<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    use HasFactory;

    protected $fillable = [
        'description',
        'category',
        'value',
        'payment_method',
        'is_automated',
        'employee_id',
        'expense_date',
        'status',
    ];

    protected $casts = [
        'value' => 'float',
        'is_automated' => 'boolean',
        'expense_date' => 'date',
    ];

    protected static function booted()
    {
        static::creating(function (Expense $expense) {
            if (empty($expense->expense_date)) {
                $expense->expense_date = now()->toDateString();
            }
            if (empty($expense->category)) {
                $expense->category = $expense->is_automated ? 'مرتبات' : 'نثريات';
            }
            if (empty($expense->status)) {
                $expense->status = $expense->is_automated ? 'pending' : 'paid';
            }
        });
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function transaction()
    {
        return $this->hasOne(Transaction::class, 'expense_id');
    }
}
