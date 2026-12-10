<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $table = 'settings';
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
    ];

    public static function get(string $key, $default = null)
    {
        try {
            $setting = self::find($key);
            return $setting ? $setting->value : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public static function set(string $key, $value): void
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        self::updateOrCreate(['key' => $key], ['value' => (string) $value]);
    }

    /**
     * Get specialist categories with default percentages
     *
     * @return array<int, array{name: string, specialist_percentage: float, supervisor_percentage: float}>
     */
    public static function getSpecialistCategories(): array
    {
        $defaultCategories = [
            [
                'name' => 'مختص مبتدئ (Junior)',
                'specialist_percentage' => 30.0,
                'supervisor_percentage' => 5.0,
            ],
            [
                'name' => 'مختص متقدم (Senior)',
                'specialist_percentage' => 40.0,
                'supervisor_percentage' => 10.0,
            ],
            [
                'name' => 'مختص خبير (Master)',
                'specialist_percentage' => 50.0,
                'supervisor_percentage' => 15.0,
            ],
            [
                'name' => 'استشاري (Consultant)',
                'specialist_percentage' => 60.0,
                'supervisor_percentage' => 20.0,
            ],
        ];

        $raw = self::get('specialist_categories');
        if (!$raw) {
            return $defaultCategories;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded)) {
            return $defaultCategories;
        }

        return array_values($decoded);
    }

    /**
     * Get associative options array [name => label] for Filament Select
     */
    public static function getSpecialistCategoryOptions(): array
    {
        $categories = self::getSpecialistCategories();
        $options = [];
        foreach ($categories as $cat) {
            $name = $cat['name'] ?? '';
            if ($name !== '') {
                $specPct = (float) ($cat['specialist_percentage'] ?? 0);
                $supPct = (float) ($cat['supervisor_percentage'] ?? 0);
                $options[$name] = "{$name} (مختص: {$specPct}% | مشرف: {$supPct}%)";
            }
        }
        return $options;
    }

    /**
     * Find category percentages by category name
     */
    public static function getCategoryPercentages(?string $categoryName): ?array
    {
        if (!$categoryName) {
            return null;
        }
        foreach (self::getSpecialistCategories() as $cat) {
            if (($cat['name'] ?? '') === $categoryName) {
                return [
                    'specialist_percentage' => (float) ($cat['specialist_percentage'] ?? 0),
                    'supervisor_percentage' => (float) ($cat['supervisor_percentage'] ?? 0),
                ];
            }
        }
        return null;
    }
}
