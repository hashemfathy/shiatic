<?php

namespace App\Helpers;

use App\Models\Setting;

class PreventivePricingHelper
{
    public const MASSAGE_SETTING_KEY = 'preventive_massage_pricing';
    public const CRACKING_SETTING_KEY = 'preventive_cracking_pricing';
    public const HIJAMA_SETTING_KEY = 'preventive_hijama_pricing';

    protected static ?array $cachedConfig = null;

    public static function clearCache(): void
    {
        self::$cachedConfig = null;
    }

    public static function defaultMassagePricing(): array
    {
        return [
            'intensive_medium_base' => 1200.00,
            'intensive_hard_base' => 1600.00,
            'intensive_base_duration' => 95.4,
            'intensive_rep_duration' => 1.8,
            'economy_medium_base' => 725.00,
            'economy_hard_base' => 950.00,
            'economy_base_duration' => 57.4,
            'economy_rep_duration' => 1.4,
            'rep_price_medium' => 13.00,
            'rep_price_hard' => 17.00,
        ];
    }

    public static function defaultCrackingPricing(): array
    {
        return [
            'whole_body_intensive_price' => 600.00,
            'whole_body_intensive_duration' => 16.1,
            'whole_body_economy_price' => 450.00,
            'whole_body_economy_duration' => 13.0,
            'price_per_technique' => 12.00,
            'duration_per_rep' => 0.1,
        ];
    }

    public static function defaultHijamaPricing(): array
    {
        return [
            'base_duration' => 10.0,
            'duration_per_cup' => 1.0,
            'tiers' => [
                ['min_cups' => 1, 'max_cups' => 10, 'price_per_cup' => 45.00],
                ['min_cups' => 11, 'max_cups' => 15, 'price_per_cup' => 40.00],
                ['min_cups' => 16, 'max_cups' => 20, 'price_per_cup' => 37.00],
                ['min_cups' => 21, 'max_cups' => null, 'price_per_cup' => 35.00],
            ],
        ];
    }

    public static function getMassagePricing(): array
    {
        $defaults = self::defaultMassagePricing();
        $raw = Setting::get(self::MASSAGE_SETTING_KEY);
        if (!$raw) {
            return $defaults;
        }

        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        $merged = [];
        foreach ($defaults as $key => $defaultVal) {
            $merged[$key] = isset($decoded[$key]) && is_numeric($decoded[$key])
                ? (float) $decoded[$key]
                : (float) $defaultVal;
        }

        return $merged;
    }

    public static function getCrackingPricing(): array
    {
        $defaults = self::defaultCrackingPricing();
        $raw = Setting::get(self::CRACKING_SETTING_KEY);
        if (!$raw) {
            return $defaults;
        }

        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        $merged = [];
        foreach ($defaults as $key => $defaultVal) {
            $merged[$key] = isset($decoded[$key]) && is_numeric($decoded[$key])
                ? (float) $decoded[$key]
                : (float) $defaultVal;
        }

        return $merged;
    }

    public static function getHijamaPricing(): array
    {
        $defaults = self::defaultHijamaPricing();
        $raw = Setting::get(self::HIJAMA_SETTING_KEY);
        if (!$raw) {
            return $defaults;
        }

        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        $tiers = [];
        if (!empty($decoded['tiers']) && is_array($decoded['tiers'])) {
            foreach ($decoded['tiers'] as $tier) {
                if (!isset($tier['price_per_cup']) || !is_numeric($tier['price_per_cup'])) {
                    continue;
                }
                $min = isset($tier['min_cups']) && is_numeric($tier['min_cups']) ? (int) $tier['min_cups'] : 1;
                $max = isset($tier['max_cups']) && $tier['max_cups'] !== '' && $tier['max_cups'] !== null && is_numeric($tier['max_cups'])
                    ? (int) $tier['max_cups']
                    : null;

                $tiers[] = [
                    'min_cups' => $min,
                    'max_cups' => $max,
                    'price_per_cup' => (float) $tier['price_per_cup'],
                ];
            }
        }

        if (empty($tiers)) {
            $tiers = $defaults['tiers'];
        } else {
            usort($tiers, fn ($a, $b) => $a['min_cups'] <=> $b['min_cups']);
        }

        return [
            'base_duration' => isset($decoded['base_duration']) && is_numeric($decoded['base_duration'])
                ? (float) $decoded['base_duration']
                : (float) $defaults['base_duration'],
            'duration_per_cup' => isset($decoded['duration_per_cup']) && is_numeric($decoded['duration_per_cup'])
                ? (float) $decoded['duration_per_cup']
                : (float) $defaults['duration_per_cup'],
            'tiers' => $tiers,
        ];
    }

    public static function getConfig(): array
    {
        if (self::$cachedConfig !== null) {
            return self::$cachedConfig;
        }

        return self::$cachedConfig = [
            'massage' => self::getMassagePricing(),
            'cracking' => self::getCrackingPricing(),
            'hijama' => self::getHijamaPricing(),
        ];
    }

    /**
     * Calculate preventive massage price and duration.
     *
     * @param array $packages ['intensive'] | ['economy'] | []
     * @param int $totalRepetitions
     * @param string $style 'intensive' | 'economy'
     * @param string $intensity 'medium' | 'hard'
     * @return array{price: float, duration: float}
     */
    public static function calculateMassage(array $packages, int $totalRepetitions, string $style = 'intensive', string $intensity = 'medium'): array
    {
        $cfg = self::getConfig()['massage'];
        $isHard = ($intensity === 'hard');
        $repPrice = $isHard ? $cfg['rep_price_hard'] : $cfg['rep_price_medium'];

        if (in_array('intensive', $packages, true)) {
            $basePrice = $isHard ? $cfg['intensive_hard_base'] : $cfg['intensive_medium_base'];
            $duration = $cfg['intensive_base_duration'] + ($totalRepetitions * $cfg['intensive_rep_duration']);
            $price = $basePrice + ($totalRepetitions * $repPrice);
        } elseif (in_array('economy', $packages, true)) {
            $basePrice = $isHard ? $cfg['economy_hard_base'] : $cfg['economy_medium_base'];
            $duration = $cfg['economy_base_duration'] + ($totalRepetitions * $cfg['economy_rep_duration']);
            $price = $basePrice + ($totalRepetitions * $repPrice);
        } else {
            $repDuration = ($style === 'intensive') ? $cfg['intensive_rep_duration'] : $cfg['economy_rep_duration'];
            $duration = $totalRepetitions * $repDuration;
            $price = $totalRepetitions * $repPrice;
        }

        return [
            'price' => round($price, 2),
            'duration' => round($duration, 2),
        ];
    }

    /**
     * Calculate preventive cracking price and duration.
     *
     * @return array{price: float, duration: float}
     */
    public static function calculateCracking(string $crackingType, string $crackingStyle, int $totalTechniquesCount = 0, int $totalReps = 0): array
    {
        $cfg = self::getConfig()['cracking'];

        if ($crackingType === 'whole_body') {
            if ($crackingStyle === 'intensive') {
                return [
                    'price' => round($cfg['whole_body_intensive_price'], 2),
                    'duration' => round($cfg['whole_body_intensive_duration'], 2),
                ];
            }

            return [
                'price' => round($cfg['whole_body_economy_price'], 2),
                'duration' => round($cfg['whole_body_economy_duration'], 2),
            ];
        }

        if ($crackingType === 'regions') {
            return [
                'price' => round($totalTechniquesCount * $cfg['price_per_technique'], 2),
                'duration' => round($totalReps * $cfg['duration_per_rep'], 2),
            ];
        }

        return ['price' => 0.0, 'duration' => 0.0];
    }

    /**
     * Resolve hijama cup price based on dynamic tiers.
     */
    public static function getHijamaCupPrice(int $totalCups): float
    {
        $cfg = self::getConfig()['hijama'];
        $tiers = $cfg['tiers'] ?? [];

        if (empty($tiers)) {
            return 45.0;
        }

        foreach ($tiers as $tier) {
            $min = (int) ($tier['min_cups'] ?? 1);
            $max = $tier['max_cups'];
            if ($totalCups >= $min && ($max === null || $totalCups <= (int) $max)) {
                return (float) $tier['price_per_cup'];
            }
        }

        // Fallback: if totalCups is higher than all finite ranges, use last tier; otherwise first tier
        $lastTier = end($tiers);
        if ($totalCups >= (int) ($lastTier['min_cups'] ?? 1)) {
            return (float) $lastTier['price_per_cup'];
        }

        return (float) $tiers[0]['price_per_cup'];
    }

    /**
     * Calculate preventive hijama total price and duration for a given cup count.
     *
     * @return array{cup_price: float, price: float, duration: float}
     */
    public static function calculateHijamaByCups(int $totalCups): array
    {
        if ($totalCups <= 0) {
            return [
                'cup_price' => self::getHijamaCupPrice(1),
                'price' => 0.0,
                'duration' => 0.0,
            ];
        }

        $cfg = self::getConfig()['hijama'];
        $cupPrice = self::getHijamaCupPrice($totalCups);
        $price = round($totalCups * $cupPrice, 2);
        $duration = round($cfg['base_duration'] + ($totalCups * $cfg['duration_per_cup']), 2);

        return [
            'cup_price' => $cupPrice,
            'price' => $price,
            'duration' => $duration,
        ];
    }
}

