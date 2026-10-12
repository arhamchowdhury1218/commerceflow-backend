<?php

namespace App\Services;

use App\Models\Business;

/**
 * Knows which couriers exist, which settings each one needs, and builds the
 * right service for a given seller using THAT seller's credentials.
 *
 * Adding a 4th courier: write the service class, add its entry to FIELDS and
 * one line to for(). Nothing else changes.
 */
class CourierManager
{
    /**
     * secret   — never sent back to the browser; shown as "saved" only.
     * plain    — non-secret settings (IDs); safe to show in the form.
     * required — everything that must be filled in before the courier can
     *            be used for real bookings.
     */
    public const FIELDS = [
        'steadfast' => [
            'label'    => 'SteadFast',
            'secret'   => ['api_key', 'secret_key'],
            'plain'    => [],
            'required' => ['api_key', 'secret_key'],
        ],
        'pathao' => [
            'label'    => 'Pathao',
            'secret'   => ['client_id', 'client_secret', 'password'],
            'plain'    => ['username', 'store_id', 'city_id', 'zone_id'],
            'required' => ['client_id', 'client_secret', 'username', 'password', 'store_id', 'city_id', 'zone_id'],
        ],
        'redx' => [
            'label'    => 'RedX',
            'secret'   => ['api_token'],
            'plain'    => ['pickup_store_id', 'default_area', 'default_area_id'],
            'required' => ['api_token', 'pickup_store_id', 'default_area', 'default_area_id'],
        ],
    ];

    /** @return string[] */
    public static function names(): array
    {
        return array_keys(self::FIELDS);
    }

    public static function isKnown(string $courier): bool
    {
        return isset(self::FIELDS[$courier]);
    }

    /** Does this settings array have every required field filled in? */
    public static function isComplete(string $courier, array $config): bool
    {
        foreach (self::FIELDS[$courier]['required'] ?? [] as $field) {
            if (!filled($config[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The service for $courier, loaded with $business's own credentials.
     *
     * An unknown or empty courier name falls back to SteadFast: it was the
     * only courier before Pathao/RedX existed, so older orders with no (or a
     * legacy) courier_name keep working.
     */
    public function for(Business $business, ?string $courier): SteadFastService|PathaoService|RedxService
    {
        return match ($courier) {
            'pathao' => new PathaoService($business->courierConfig('pathao')),
            'redx'   => new RedxService($business->courierConfig('redx')),
            default  => new SteadFastService($business->courierConfig('steadfast')),
        };
    }
}
