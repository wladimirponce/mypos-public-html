<?php

declare(strict_types=1);

namespace Mypos\Support;

final class PlanCatalog
{
    private const PLANS = [
        'mypos-start' => ['nombre' => 'MyPOS Start', 'max_pos' => 1, 'max_sucursales' => 1, 'max_usuarios' => 9999, 'price_clp' => 35688, 'price_usd' => 38.00],
        'mypos-pro' => ['nombre' => 'MyPOS Pro', 'max_pos' => 2, 'max_sucursales' => 2, 'max_usuarios' => 9999, 'price_clp' => 59488, 'price_usd' => 63.00],
        'mypos-cadena' => ['nombre' => 'MyPOS Cadena', 'max_pos' => 3, 'max_sucursales' => 3, 'max_usuarios' => 9999, 'price_clp' => 83288, 'price_usd' => 88.00],
        'mypos-escala' => ['nombre' => 'MyPOS Escala', 'max_pos' => 4, 'max_sucursales' => 4, 'max_usuarios' => 9999, 'price_clp' => 107088, 'price_usd' => 113.00],
    ];

    private const ALIASES = [
        'pos' => 'mypos-start',
        'multisucursal' => 'mypos-pro',
    ];

    public static function normalize(string $planId): string
    {
        $planId = strtolower(trim($planId));
        return self::ALIASES[$planId] ?? (isset(self::PLANS[$planId]) ? $planId : 'mypos-start');
    }

    public static function get(string $planId): array
    {
        $normalized = self::normalize($planId);
        return ['id' => $normalized, 'dispositivos_ilimitados' => true] + self::PLANS[$normalized];
    }

    public static function isValid(string $planId): bool
    {
        $planId = strtolower(trim($planId));
        return isset(self::PLANS[$planId]) || isset(self::ALIASES[$planId]);
    }
}
