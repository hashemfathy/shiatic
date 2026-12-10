<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'category',
        'specialist_percentage',
        'supervisor_percentage',
        'wallet_number',
        'age',
        'employment_date',
        'work_days',
    ];

    protected $casts = [
        'work_days' => 'array',
        'specialist_percentage' => 'float',
        'supervisor_percentage' => 'float',
    ];

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function sessions()
    {
        return $this->hasMany(Session::class, 'employee_id');
    }

    public function supervisedSessions()
    {
        return $this->hasMany(Session::class, 'supervisor_id');
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class, 'employee_id');
    }

    public function daysOff()
    {
        return $this->hasMany(SpecialistDayOff::class, 'employee_id');
    }

    /**
     * Get effective specialist percentage (falls back to category default, then first general category default if 0)
     */
    public function getEffectiveSpecialistPercentage(): float
    {
        if ($this->specialist_percentage > 0) {
            return (float) $this->specialist_percentage;
        }
        $cat = Setting::getCategoryPercentages($this->category);
        if ($cat && isset($cat['specialist_percentage'])) {
            return (float) $cat['specialist_percentage'];
        }
        $allCats = Setting::getSpecialistCategories();
        return (float) ($allCats[0]['specialist_percentage'] ?? 30.0);
    }

    /**
     * Get effective supervisor percentage (falls back to category default, then first general category default if 0)
     */
    public function getEffectiveSupervisorPercentage(): float
    {
        if ($this->supervisor_percentage > 0) {
            return (float) $this->supervisor_percentage;
        }
        $cat = Setting::getCategoryPercentages($this->category);
        if ($cat && isset($cat['supervisor_percentage'])) {
            return (float) $cat['supervisor_percentage'];
        }
        $allCats = Setting::getSpecialistCategories();
        return (float) ($allCats[0]['supervisor_percentage'] ?? 5.0);
    }
}
