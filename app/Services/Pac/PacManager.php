<?php

namespace App\Services\Pac;

use App\Models\Empresa;

/**
 * Resuelve qué PAC usar para una empresa según `empresa.pac_provider`,
 * controlado solo por superadmin. También resuelve por nombre de PAC
 * (para descarga/cancelación del PAC que originalmente emitió el CFDI).
 *
 * PAC por defecto: CFDI Express (desde 2026-10-07).
 */
class PacManager
{
    public const DEFAULT = 'cfdi_express';

    /**
     * PAC que puede usar un negocio (tenant) para facturar sus ventas.
     * Fiscor: el negocio conecta SU cuenta de Fiscor (API key) y paga ahí sus timbres.
     */
    public const PROVIDERS = ['cfdi_express', 'facturama', 'sw_sapiens', 'facturapi', FiscorPac::KEY];

    /** PAC para las facturas de EventPOS (superadmin). */
    public const ADMIN_PROVIDERS = self::PROVIDERS;

    public static function for(?Empresa $empresa): PacContract
    {
        return self::make($empresa?->pac_provider ?: self::DEFAULT, $empresa);
    }

    /**
     * `$empresa` solo importa para Fiscor, que usa la API key del negocio. Sin empresa,
     * Fiscor es el de EventPOS (facturas de suscripción). Para descargar o cancelar el CFDI
     * de una venta pasar siempre `$venta->empresa`.
     */
    public static function make(?string $provider, ?Empresa $empresa = null): PacContract
    {
        return match ($provider ?: self::DEFAULT) {
            'facturapi'  => new FacturapiPac(),
            'sw_sapiens' => new SwSapiensPac(),
            'facturama'  => new FacturamaPac(),
            FiscorPac::KEY => new FiscorPac($empresa),
            default      => new CfdiExpressPac(),
        };
    }
}
