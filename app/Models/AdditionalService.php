<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class AdditionalService extends Model
{
    protected $fillable = [
        'name',
        'pricing_type',
        'unit_price',
        'unit_label',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'unit_price' => 'float',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * In-request cache of all services keyed by name.
     *
     * @var array<string, array{name: string, pricing_type: string, unit_price: float, unit_label: string, is_active: bool, sort_order: int}>|null
     */
    protected static ?array $cachedMap = null;

    protected static function booted(): void
    {
        static::saved(fn () => self::clearCache());
        static::deleted(fn () => self::clearCache());
    }

    public static function clearCache(): void
    {
        self::$cachedMap = null;
    }

    /**
     * Fallback defaults used only if the table does not exist yet.
     */
    public static function defaultServicesMap(): array
    {
        return [
            'إبر جافة' => [
                'name' => 'إبر جافة',
                'pricing_type' => 'per_unit',
                'unit_price' => 50.00,
                'unit_label' => 'عدد الإبر',
                'is_active' => true,
                'sort_order' => 1,
            ],
            'إبر تنشيطية' => [
                'name' => 'إبر تنشيطية',
                'pricing_type' => 'per_unit',
                'unit_price' => 100.00,
                'unit_label' => 'عدد الإبر',
                'is_active' => true,
                'sort_order' => 2,
            ],
            'تأهيل' => [
                'name' => 'تأهيل',
                'pricing_type' => 'per_unit',
                'unit_price' => 10.00,
                'unit_label' => 'المدة (بالدقائق)',
                'is_active' => true,
                'sort_order' => 3,
            ],
            'فحص' => [
                'name' => 'فحص',
                'pricing_type' => 'per_unit',
                'unit_price' => 10.00,
                'unit_label' => 'المدة (بالدقائق)',
                'is_active' => true,
                'sort_order' => 4,
            ],
            'حجامة تشريطية' => [
                'name' => 'حجامة تشريطية',
                'pricing_type' => 'per_unit',
                'unit_price' => 45.00,
                'unit_label' => 'عدد الكاسات',
                'is_active' => true,
                'sort_order' => 5,
            ],
            'حجامة سليكونية' => [
                'name' => 'حجامة سليكونية',
                'pricing_type' => 'per_unit',
                'unit_price' => 25.00,
                'unit_label' => 'عدد الكاسات',
                'is_active' => true,
                'sort_order' => 6,
            ],
        ];
    }

    /**
     * Return all additional services (active & inactive) keyed by service name.
     */
    public static function getAllMap(): array
    {
        if (self::$cachedMap !== null) {
            return self::$cachedMap;
        }

        try {
            if (!Schema::hasTable('additional_services')) {
                return self::$cachedMap = self::defaultServicesMap();
            }

            $rows = self::query()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $map[$row->name] = [
                    'name' => $row->name,
                    'pricing_type' => $row->pricing_type ?: 'per_unit',
                    'unit_price' => (float) $row->unit_price,
                    'unit_label' => $row->unit_label ?: 'العدد / الدقائق',
                    'is_active' => (bool) $row->is_active,
                    'sort_order' => (int) $row->sort_order,
                ];
            }

            return self::$cachedMap = $map;
        } catch (\Throwable $e) {
            return self::defaultServicesMap();
        }
    }

    public static function findByName(?string $name): ?array
    {
        if ($name === null || $name === '') {
            return null;
        }

        $map = self::getAllMap();
        return $map[$name] ?? null;
    }

    /**
     * Return active additional services as [name => name] options for Filament selects.
     */
    public static function getActiveOptions(): array
    {
        $options = [];
        foreach (self::getAllMap() as $name => $service) {
            if ($service['is_active']) {
                $options[$name] = $name;
            }
        }
        return $options;
    }

    public static function calculatePrice(?string $name, float|int|null $quantity = 1): float
    {
        $service = self::findByName($name);
        if (!$service) {
            return 0.0;
        }

        if ($service['pricing_type'] === 'fixed') {
            return round((float) $service['unit_price'], 2);
        }

        $qty = max(0, (float) ($quantity ?? 0));
        return round((float) $service['unit_price'] * $qty, 2);
    }

    public static function requiresQuantity(?string $name): bool
    {
        $service = self::findByName($name);
        return $service !== null && ($service['pricing_type'] ?? 'per_unit') !== 'fixed';
    }

    public static function getQuantityLabel(?string $name): string
    {
        $service = self::findByName($name);
        if ($service && !empty($service['unit_label'])) {
            return $service['unit_label'];
        }

        return 'العدد / الدقائق';
    }
}

