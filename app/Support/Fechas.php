<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Días del negocio vs. fechas guardadas en UTC.
 *
 * La app guarda `created_at` en UTC (config app.timezone), pero "hoy" para el
 * negocio es el día en su zona horaria (México, UTC-6). Filtrar con
 * whereDate('created_at', $fecha) usaba el día UTC: una venta de las 7 pm se
 * contaba en el día siguiente. Además whereDate() envuelve la columna en DATE()
 * y MySQL no puede usar índices.
 *
 * Usar siempre estos rangos (whereBetween sobre la columna cruda) para filtrar por día.
 */
class Fechas
{
    public static function tz(): string
    {
        return config('app.business_timezone', 'America/Mexico_City');
    }

    /** Fecha de hoy (Y-m-d) en la zona del negocio. */
    public static function hoy(): string
    {
        return now(self::tz())->toDateString();
    }

    /** Inicio del día $fecha (zona del negocio) expresado en UTC. */
    public static function inicioDia(?string $fecha = null): CarbonInterface
    {
        return Carbon::parse($fecha ?? self::hoy(), self::tz())->startOfDay()->utc();
    }

    /** Fin del día $fecha (zona del negocio) expresado en UTC. */
    public static function finDia(?string $fecha = null): CarbonInterface
    {
        return Carbon::parse($fecha ?? self::hoy(), self::tz())->endOfDay()->utc();
    }

    /** [inicio, fin] en UTC para whereBetween. */
    public static function rangoDia(?string $fecha = null): array
    {
        return [self::inicioDia($fecha), self::finDia($fecha)];
    }

    /** Inicio del mes actual del negocio, en UTC. */
    public static function inicioMes(): CarbonInterface
    {
        return now(self::tz())->startOfMonth()->utc();
    }

    /** Hace N días (inicio de ese día del negocio), en UTC. */
    public static function haceDias(int $dias): CarbonInterface
    {
        return now(self::tz())->subDays($dias)->startOfDay()->utc();
    }

    /** Expresión SQL con el día del negocio de una columna UTC (para GROUP BY por día). */
    public static function sqlDia(string $columna): string
    {
        $min = now(self::tz())->utcOffset();          // ej. -360 para México
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "DATE({$columna}, '".($min >= 0 ? '+' : '')."{$min} minutes')";
        }
        $h = sprintf('%s%02d:%02d', $min < 0 ? '-' : '+', intdiv(abs($min), 60), abs($min) % 60);

        return "DATE(CONVERT_TZ({$columna}, '+00:00', '{$h}'))";
    }
}
