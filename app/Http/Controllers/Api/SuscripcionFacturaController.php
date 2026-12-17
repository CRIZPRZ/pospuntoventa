<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\EnviarFacturaFiscor;
use App\Mail\FacturaSuscripcionMail;
use App\Models\RecargaCredito;
use App\Models\SuperAdminConfig;
use App\Models\SuscripcionFactura;
use App\Services\FacturapiService;
use App\Services\Pac\FiscorPac;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Stripe;
use Stripe\Invoice;

class SuscripcionFacturaController extends Controller
{
    public function __construct(private FacturapiService $facturapi) {}

    private function superAdminPac(): \App\Services\Pac\PacContract
    {
        $provider = SuperAdminConfig::get('fiscal_pac_provider', \App\Services\Pac\PacManager::DEFAULT);
        return \App\Services\Pac\PacManager::make($provider);
    }

    private function superAdminCtx(): array
    {
        $ambiente = SuperAdminConfig::get('fiscal_ambiente', 'test');
        return [
            'rfc'            => strtoupper(trim(SuperAdminConfig::get('fiscal_rfc', ''))),
            'nombre'         => SuperAdminConfig::get('fiscal_razon_social', ''),
            'nombre_sat'     => SuperAdminConfig::get('fiscal_razon_social', ''),
            'regimen_fiscal' => SuperAdminConfig::get('fiscal_regimen_fiscal', '601'),
            'codigo_postal'  => SuperAdminConfig::get('fiscal_codigo_postal', ''),
            'serie'          => SuperAdminConfig::get('fiscal_serie', 'SS'),
            'ambiente'       => $ambiente,
            'org_id'         => SuperAdminConfig::get('fiscal_facturapi_org_id'),
            'org_key'        => $ambiente === 'live'
                ? SuperAdminConfig::get('fiscal_facturapi_live_key')
                : SuperAdminConfig::get('fiscal_facturapi_test_key'),
        ];
    }

    private function assertSuperAdminReady(): void
    {
        $provider = SuperAdminConfig::get('fiscal_pac_provider', \App\Services\Pac\PacManager::DEFAULT);
        $csdSubido = SuperAdminConfig::get('fiscal_csd_subido');
        $rfc = SuperAdminConfig::get('fiscal_rfc');

        if ($provider === \App\Services\Pac\FiscorPac::KEY) {
            // Con Fiscor el emisor (RFC, CSD, serie) vive en la cuenta de Fiscor.
            $ambiente = SuperAdminConfig::get('fiscal_ambiente', 'test') === 'live' ? 'live' : 'test';
            if (! (new \App\Services\Pac\FiscorPac())->configurado($ambiente)) {
                abort(422, 'El sistema de facturación no está configurado aún. Contacta al soporte.');
            }
            return;
        }

        if (!$rfc) abort(422, 'El sistema de facturación no está configurado aún. Contacta al soporte.');

        if ($provider === 'facturapi') {
            $ctx = $this->superAdminCtx();
            if (!$ctx['org_key']) abort(422, 'El sistema de facturación no está configurado aún. Contacta al soporte.');
        } else {
            if (!$csdSubido) abort(422, 'El sistema de facturación no está configurado aún. Contacta al soporte.');
        }
    }

    private function getSuperAdminApiKey(): string
    {
        $ambiente = SuperAdminConfig::get('fiscal_ambiente', 'test');
        $key      = $ambiente === 'live'
            ? SuperAdminConfig::get('fiscal_facturapi_live_key')
            : SuperAdminConfig::get('fiscal_facturapi_test_key');

        if (! $key) abort(422, 'El sistema de facturación no está configurado aún. Contacta al soporte.');
        return $key;
    }

    /**
     * POST /api/billing/invoices/{stripeInvoiceId}/solicitar-factura
     * El tenant solicita CFDI por su pago de suscripción.
     */
    public function solicitar(Request $request, string $stripeInvoiceId)
    {
        $data = $request->validate([
            'receptor_rfc'             => 'required|string|max:13',
            'receptor_nombre'          => 'required|string|max:255',
            'receptor_codigo_postal'   => 'required|string|max:10',
            'receptor_regimen_fiscal'  => 'required|string|max:10',
            'receptor_uso_cfdi'        => 'required|string|max:10',
        ]);

        $empresa = $request->user()->empresa;

        // Verificar que este invoice pertenece a esta empresa
        if ($empresa->stripe_customer_id) {
            $stripeKey = config('services.stripe.secret');
            if ($stripeKey) {
                Stripe::setApiKey($stripeKey);
                try {
                    $inv = Invoice::retrieve($stripeInvoiceId);
                    if ($inv->customer !== $empresa->stripe_customer_id) {
                        abort(403, 'Invoice no pertenece a tu empresa');
                    }
                } catch (\Throwable) {
                    // Si Stripe falla, continuar — el invoice_id lo proveyó el propio tenant
                }
            }
        }

        // Verificar no facturado ya
        $existente = SuscripcionFactura::where('stripe_invoice_id', $stripeInvoiceId)
            ->where('empresa_id', $empresa->id)
            ->whereIn('cfdi_status', ['timbrado', \App\Services\Pac\FiscorPac::EN_PROCESO])
            ->first();

        if ($existente) {
            return response()->json([
                'message' => $existente->cfdi_status === 'timbrado' ? 'Este pago ya tiene CFDI generado' : 'El CFDI de este pago se está timbrando. En unos minutos llega a tu correo.',
                'factura' => $existente,
            ], 422);
        }

        // Validar config fiscal del superadmin
        $provider = SuperAdminConfig::get('fiscal_pac_provider', \App\Services\Pac\PacManager::DEFAULT);
        $csdSubido = SuperAdminConfig::get('fiscal_csd_subido');
        if (! $csdSubido && $provider !== \App\Services\Pac\FiscorPac::KEY) {
            abort(422, 'El sistema de facturación aún no está disponible. Intenta más tarde.');
        }

        if ($provider !== 'facturapi') {
            return $this->solicitarConPac($empresa, $stripeInvoiceId, $data, $provider);
        }

        $apiKey = $this->getSuperAdminApiKey();

        // Datos del emisor (superadmin)
        $rfcEmisor      = SuperAdminConfig::get('fiscal_rfc');
        $razonEmisor    = SuperAdminConfig::get('fiscal_razon_social');
        $regimenEmisor  = SuperAdminConfig::get('fiscal_regimen_fiscal');
        $cpEmisor       = SuperAdminConfig::get('fiscal_codigo_postal');
        $serie          = SuperAdminConfig::get('fiscal_serie', 'SS');

        if (! $rfcEmisor || ! $razonEmisor) {
            abort(422, 'Configuración fiscal del emisor incompleta. Contacta al soporte.');
        }

        // Generar CFDI vía Facturapi usando la org del superadmin
        $payload = [
            'type'     => 'I',
            'customer' => [
                'legal_name' => $data['receptor_nombre'],
                'tax_id'     => $data['receptor_rfc'],
                'tax_system' => $data['receptor_regimen_fiscal'],
                'address'    => ['zip' => $data['receptor_codigo_postal']],
                'email'      => $empresa->email,
            ],
            'use'      => $data['receptor_uso_cfdi'],
            'series'   => $serie,
            'items'    => [[
                'quantity'    => 1,
                'product'     => [
                    'description'  => 'Suscripción Ventas POS — ' . ($empresa->plan?->nombre ?? 'Plan'),
                    'product_key'  => '81161500', // SAT: servicios de tecnología de información
                    'unit_key'     => 'E48',      // SAT: unidad de servicio
                    'price'        => $this->getInvoiceAmount($stripeInvoiceId),
                    'tax_included' => true,
                ],
            ]],
            'payment_form' => '28', // SPEI / tarjeta débito/crédito electrónico
        ];

        $facturapiResp = $this->facturapi->crearFactura($apiKey, $payload);

        // Guardar datos del receptor para facturas futuras
        $empresa->update(['datos_facturacion' => $data]);

        $factura = SuscripcionFactura::create([
            'empresa_id'         => $empresa->id,
            'stripe_invoice_id'  => $stripeInvoiceId,
            'cfdi_uuid'          => $facturapiResp['uuid'] ?? null,
            'cfdi_facturapi_id'  => $facturapiResp['id'] ?? null,
            'cfdi_xml'           => $facturapiResp['cfdi_xml'] ?? null,
            'cfdi_status'        => 'timbrado',
            'receptor'           => $data,
            'monto'              => $this->getInvoiceAmount($stripeInvoiceId),
            'moneda'             => 'MXN',
            'concepto'           => 'Suscripción Ventas POS — ' . ($empresa->plan?->nombre ?? ''),
        ]);

        // Enviar email con XML + PDF adjuntos
        try {
            $xmlContent = $factura->cfdi_xml ?? $this->facturapi->descargarXml($apiKey, $factura->cfdi_facturapi_id);
            $pdfRaw     = $this->facturapi->descargarPdf($apiKey, $factura->cfdi_facturapi_id);
            $pdfB64     = base64_encode($pdfRaw); // evita error de UTF-8 al serializar en queue

            $receptorEmail = $empresa->email;
            if ($receptorEmail) {
                Mail::to($receptorEmail)
                    ->queue(new FacturaSuscripcionMail($factura, $xmlContent, $pdfB64));
            }
        } catch (\Throwable $e) {
            Log::error("Error enviando mail factura suscripcion #{$factura->id}: {$e->getMessage()}");
        }

        return response()->json([
            'message' => 'CFDI generado correctamente',
            'factura' => $factura,
        ]);
    }

    /** Timbra el pago de suscripción con el PAC configurado (CFDI Express, SW Sapiens, Facturama). */
    private function solicitarConPac(\App\Models\Empresa $empresa, string $stripeInvoiceId, array $data, string $provider)
    {
        $this->assertSuperAdminReady();

        $monto = $this->getInvoiceAmount($stripeInvoiceId);
        if ($monto <= 0) {
            abort(422, 'No se pudo obtener el monto del pago. Intenta más tarde o contacta a soporte.');
        }

        $ctx      = $this->superAdminCtx();
        $pac      = $this->superAdminPac();
        $folio    = (int) SuperAdminConfig::get('fiscal_folio_actual', 0) + 1;
        $concepto = 'Suscripción Ventas POS — ' . ($empresa->plan?->nombre ?? 'Plan');

        $invoice = [
            'tipo'        => 'I',
            'serie'       => SuperAdminConfig::get('fiscal_serie', 'SS'),
            'folio'       => $folio,
            'referencia'  => $stripeInvoiceId,
            'tasa_iva'    => 0.16,
            'metodo_pago' => 'PUE',
            'forma_pago'  => '28', // Tarjeta de débito/crédito electrónica (Stripe)
            'emisor'      => $ctx,
            'receptor'    => [
                'es_publico'     => false,
                'rfc'            => strtoupper(trim($data['receptor_rfc'])),
                'nombre'         => $data['receptor_nombre'],
                'codigo_postal'  => $data['receptor_codigo_postal'],
                'regimen_fiscal' => $data['receptor_regimen_fiscal'],
                'uso_cfdi'       => $data['receptor_uso_cfdi'],
            ],
            'items' => [[
                'descripcion'    => $concepto,
                'clave_sat'      => '81161500', // Servicios de tecnología de información
                'clave_unidad'   => 'E48',
                'unidad'         => 'Servicio',
                'cantidad'       => 1,
                'precio_con_iva' => $monto,
            ]],
        ];

        try {
            $result = $pac->crearFactura($ctx, $invoice);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        SuperAdminConfig::set('fiscal_folio_actual', $folio);
        $empresa->update(['datos_facturacion' => $data]);

        $xml   = $result['xml'] ?? null;
        $pacId = $result['pac_id'] ?? null;

        $factura = SuscripcionFactura::create([
            'empresa_id'        => $empresa->id,
            'stripe_invoice_id' => $stripeInvoiceId,
            'cfdi_uuid'         => $result['uuid'] ?? null,
            'cfdi_pac_id'       => $pacId,
            'cfdi_pac'          => $provider,
            'cfdi_xml'          => $xml,
            'cfdi_status'       => $result['status'] ?? 'timbrado',
            'receptor'          => $data,
            'monto'             => $monto,
            'moneda'            => 'MXN',
            'concepto'          => $concepto,
        ]);

        if ($factura->cfdi_status !== 'timbrado') {
            // Fiscor aún timbra: `fiscor:sync` completa el UUID y manda el correo.
            return response()->json([
                'message' => 'Tu factura se está timbrando. En unos minutos llega a tu correo.',
                'factura' => $factura,
            ]);
        }

        if ($factura->cfdi_pac === FiscorPac::KEY) {
            if ($empresa->email) {
                EnviarFacturaFiscor::dispatch($factura->id, $empresa->email);
            }

            return response()->json(['message' => 'CFDI generado. Te llegará por correo en un momento.', 'factura' => $factura]);
        }

        try {
            if ($empresa->email) {
                $pdfB64 = base64_encode($pac->descargarPdf(array_merge($ctx, ['cfdi_xml' => $xml]), $pacId));
                Mail::to($empresa->email)->queue(new FacturaSuscripcionMail($factura, $xml ?? '', $pdfB64));
            }
        } catch (\Throwable $e) {
            Log::error("Error enviando mail factura suscripcion #{$factura->id}: {$e->getMessage()}");
        }

        return response()->json([
            'message' => 'CFDI generado correctamente',
            'factura' => $factura,
        ]);
    }

    /**
     * POST /api/billing/invoices/{stripeInvoiceId}/auto-facturar
     * Genera CFDI usando los datos de facturación guardados de la empresa.
     */
    public function autoFacturar(Request $request, string $stripeInvoiceId)
    {
        $empresa = $request->user()->empresa;

        if (! $empresa->datos_facturacion) {
            return response()->json(['message' => 'No hay datos de facturación guardados'], 422);
        }

        // Reusar el mismo flujo de solicitar() con los datos guardados
        $request->merge($empresa->datos_facturacion);
        return $this->solicitar($request, $stripeInvoiceId);
    }

    /**
     * GET /api/billing/invoices/{stripeInvoiceId}/factura
     * Verifica si ya existe CFDI para este invoice.
     */
    public function show(Request $request, string $stripeInvoiceId)
    {
        $empresa = $request->user()->empresa;
        $factura = SuscripcionFactura::where('stripe_invoice_id', $stripeInvoiceId)
            ->where('empresa_id', $empresa->id)
            ->where(fn ($q) => $q->whereNull('cfdi_status')->orWhere('cfdi_status', '!=', 'error'))
            ->latest('id')
            ->first();

        return response()->json(['data' => $factura]);
    }

    /**
     * GET /api/billing/invoices/{stripeInvoiceId}/factura/xml
     */
    public function downloadXml(Request $request, string $stripeInvoiceId)
    {
        $empresa = $request->user()->empresa;
        $factura = SuscripcionFactura::where('stripe_invoice_id', $stripeInvoiceId)
            ->where('empresa_id', $empresa->id)
            ->firstOrFail();
        if ($factura->cfdi_status === \App\Services\Pac\FiscorPac::EN_PROCESO) abort(409, 'El CFDI se está timbrando; intenta en unos minutos.');

        // CFDI Express genera el XML de forma asíncrona: si no se guardó al timbrar, traerlo ahora.
        if (! $factura->cfdi_xml && $factura->cfdi_pac_id && $factura->cfdi_pac !== 'facturapi') {
            $pac = \App\Services\Pac\PacManager::make($factura->cfdi_pac);
            $factura->update(['cfdi_xml' => $pac->descargarXml($this->superAdminCtx(), $factura->cfdi_pac_id)]);
        }

        if (! $factura->cfdi_xml) abort(404, 'XML no disponible');

        return response($factura->cfdi_xml, 200, [
            'Content-Type'        => 'application/xml',
            'Content-Disposition' => "attachment; filename=\"cfdi_{$factura->cfdi_uuid}.xml\"",
        ]);
    }

    /**
     * GET /api/billing/invoices/{stripeInvoiceId}/factura/pdf
     */
    public function downloadPdf(Request $request, string $stripeInvoiceId)
    {
        $empresa = $request->user()->empresa;
        $factura = SuscripcionFactura::where('stripe_invoice_id', $stripeInvoiceId)
            ->where('empresa_id', $empresa->id)
            ->firstOrFail();
        if ($factura->cfdi_status === \App\Services\Pac\FiscorPac::EN_PROCESO) abort(409, 'El CFDI se está timbrando; intenta en unos minutos.');

        if ($factura->cfdi_pac_id && $factura->cfdi_pac && $factura->cfdi_pac !== 'facturapi') {
            $pac = \App\Services\Pac\PacManager::make($factura->cfdi_pac);
            $pdf = $pac->descargarPdf(
                array_merge($this->superAdminCtx(), ['cfdi_xml' => $factura->cfdi_xml]),
                $factura->cfdi_pac_id
            );
        } else {
            if (! $factura->cfdi_facturapi_id) abort(404, 'PDF no disponible');

            $apiKey = $this->getSuperAdminApiKey();
            $pdf    = $this->facturapi->descargarPdf($apiKey, $factura->cfdi_facturapi_id);
        }

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"cfdi_{$factura->cfdi_uuid}.pdf\"",
        ]);
    }

    private function getInvoiceAmount(string $stripeInvoiceId): float
    {
        $stripeKey = config('services.stripe.secret');
        if (! $stripeKey) return 0;

        try {
            Stripe::setApiKey($stripeKey);
            $inv = Invoice::retrieve($stripeInvoiceId);
            return $inv->amount_paid / 100;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * POST /api/superadmin/empresas/{empresa}/facturar-manual
     * Genera CFDI para empresa con plan manual y envía email.
     */
    public function facturarManual(Request $request, \App\Models\Empresa $empresa)
    {
        $data = $request->validate([
            'monto'                   => 'required|numeric|min:0.01',
            'concepto'                => 'required|string|max:255',
            'receptor'                => 'required|array',
            'receptor.rfc'            => 'required|string|max:20',
            'receptor.nombre'         => 'required|string|max:255',
            'receptor.codigo_postal'  => 'required|string|max:10',
            'receptor.regimen_fiscal' => 'required|string|max:10',
            'receptor.uso_cfdi'       => 'required|string|max:10',
            'receptor.email'          => 'required|email',
            'confirmar_duplicado'     => 'sometimes|boolean',
        ]);

        // Cada factura manual es un pago distinto (por eso se puede facturar varias veces),
        // pero una igual (mismo RFC y monto) en las últimas 24 h casi siempre es un doble clic.
        if (! ($data['confirmar_duplicado'] ?? false)) {
            $previa = SuscripcionFactura::where('empresa_id', $empresa->id)
                ->whereNull('stripe_invoice_id')
                ->where('monto', (float) $data['monto'])
                ->whereNotIn('cfdi_status', ['cancelado', 'error'])
                ->where('created_at', '>=', now()->subDay())
                ->latest('id')
                ->get()
                ->first(fn ($f) => strtoupper(trim((string) ($f->receptor['rfc'] ?? ''))) === strtoupper(trim($data['receptor']['rfc'])));
            if ($previa) {
                return response()->json([
                    'code'    => 'posible_duplicado',
                    'message' => 'Ya se facturaron $' . number_format((float) $previa->monto, 2) . ' a ' . $previa->receptor['rfc']
                        . ' hace ' . $previa->created_at->diffForHumans(null, true) . ' (factura #' . $previa->id . '). ¿Es otro pago?',
                ], 409);
            }
        }

        $this->assertSuperAdminReady();

        $provider = SuperAdminConfig::get('fiscal_pac_provider', \App\Services\Pac\PacManager::DEFAULT);
        $ctx      = $this->superAdminCtx();
        $pac      = $this->superAdminPac();
        $serie    = SuperAdminConfig::get('fiscal_serie', 'SS');
        $folio    = (int) (SuperAdminConfig::get('fiscal_folio_actual', 0)) + 1;

        $invoice = [
            'tipo'        => 'I',
            'serie'       => $serie,
            'folio'       => $folio,
            'tasa_iva'    => 0.16,
            'metodo_pago' => 'PUE',
            'forma_pago'  => '03',
            'referencia'  => 'manual-'.$empresa->id.'-'.strtolower((string) \Illuminate\Support\Str::ulid()),
            'emisor'      => $ctx,
            'receptor'    => [
                'es_publico'     => false,
                'rfc'            => $data['receptor']['rfc'],
                'nombre'         => $data['receptor']['nombre'],
                'codigo_postal'  => $data['receptor']['codigo_postal'],
                'regimen_fiscal' => $data['receptor']['regimen_fiscal'],
                'uso_cfdi'       => $data['receptor']['uso_cfdi'],
            ],
            'items' => [[
                'descripcion'    => $data['concepto'],
                'clave_sat'      => '80141600',
                'clave_unidad'   => 'E48',
                'unidad'         => 'Servicio',
                'cantidad'       => 1,
                'precio_con_iva' => (float) $data['monto'],
            ]],
        ];

        try {
            $result = $pac->crearFactura($ctx, $invoice);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        SuperAdminConfig::set('fiscal_folio_actual', $folio);

        $xml    = $result['xml'] ?? null;
        $uuid   = $result['uuid'] ?? null;
        $pacId  = $result['pac_id'] ?? null;

        $factura = SuscripcionFactura::create([
            'empresa_id'        => $empresa->id,
            'stripe_invoice_id' => null,
            'cfdi_uuid'         => $uuid,
            'cfdi_facturapi_id' => $provider === 'facturapi' ? $pacId : null,
            'cfdi_pac_id'       => $pacId,
            'cfdi_pac'          => $provider,
            'cfdi_xml'          => $xml,
            'cfdi_status'       => $result['status'] ?? 'timbrado',
            'receptor'          => $data['receptor'],
            'monto'             => (float) $data['monto'],
            'moneda'            => 'MXN',
            'concepto'          => $data['concepto'],
        ]);

        if ($factura->cfdi_status !== 'timbrado') {
            return response()->json([
                'message' => 'Registrada en Fiscor; se está timbrando. Se enviará a '.$data['receptor']['email'].' en cuanto tenga UUID.',
                'factura' => $factura,
            ]);
        }

        if ($factura->cfdi_pac === FiscorPac::KEY) {
            EnviarFacturaFiscor::dispatch($factura->id, $data['receptor']['email']);

            return response()->json([
                'message' => 'CFDI generado. El XML y PDF se envían a '.$data['receptor']['email'].' en un momento.',
                'factura' => $factura,
            ]);
        }

        try {
            $ctxPdf  = array_merge($ctx, ['cfdi_xml' => $xml]);
            $pdfRaw  = $pac->descargarPdf($ctxPdf, $pacId);
            $pdfB64  = base64_encode($pdfRaw);
            Mail::to($data['receptor']['email'])
                ->queue(new FacturaSuscripcionMail($factura, $xml ?? '', $pdfB64));
        } catch (\Throwable $e) {
            Log::error("Error enviando mail factura manual empresa #{$empresa->id}: {$e->getMessage()}");
        }

        return response()->json([
            'message' => 'CFDI generado y enviado a ' . $data['receptor']['email'],
            'factura' => $factura,
        ]);
    }

    /** GET /api/superadmin/facturas — lista todas las facturas de suscripción */
    public function indexSuperAdmin(Request $request)
    {
        $query = SuscripcionFactura::with('empresa:id,nombre')
            ->orderByDesc('created_at');

        if ($request->filled('cfdi_status')) {
            $query->where('cfdi_status', $request->cfdi_status);
        }
        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', $request->empresa_id);
        }

        $facturas = $query->paginate(50);

        return response()->json($facturas);
    }

    /** GET /api/superadmin/facturas/{factura}/xml */
    public function downloadXmlSuperAdmin(SuscripcionFactura $factura)
    {
        if ($factura->cfdi_status === \App\Services\Pac\FiscorPac::EN_PROCESO) abort(409, 'El CFDI se está timbrando; intenta en unos minutos.');
        $xml = $factura->cfdi_xml;
        if (!$xml && $factura->cfdi_pac_id) {
            $pac = \App\Services\Pac\PacManager::make($factura->cfdi_pac ?? 'sw_sapiens');
            $xml = $pac->descargarXml($this->superAdminCtx(), $factura->cfdi_pac_id);
        }
        if (!$xml) abort(404, 'XML no disponible');
        return response($xml, 200, [
            'Content-Type'        => 'application/xml',
            'Content-Disposition' => "attachment; filename=\"CFDI_{$factura->cfdi_uuid}.xml\"",
        ]);
    }

    /** GET /api/superadmin/facturas/{factura}/pdf */
    public function downloadPdfSuperAdmin(SuscripcionFactura $factura)
    {
        if ($factura->cfdi_status === \App\Services\Pac\FiscorPac::EN_PROCESO) abort(409, 'El CFDI se está timbrando; intenta en unos minutos.');
        $pac = \App\Services\Pac\PacManager::make($factura->cfdi_pac ?? 'sw_sapiens');
        $ctx = array_merge($this->superAdminCtx(), ['cfdi_xml' => $factura->cfdi_xml]);
        $pdf = $pac->descargarPdf($ctx, $factura->cfdi_pac_id);
        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"CFDI_{$factura->cfdi_uuid}.pdf\"",
        ]);
    }

    /** GET /api/superadmin/empresas/{empresa}/recargas */
    public function indexRecargas(\App\Models\Empresa $empresa)
    {
        $recargas = RecargaCredito::with('factura:id,cfdi_uuid,cfdi_status,monto')
            ->where('empresa_id', $empresa->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $recargas]);
    }

    /** POST /api/superadmin/recargas/{recarga}/facturar */
    public function facturarRecarga(Request $request, RecargaCredito $recarga)
    {
        if ($recarga->factura_id) {
            abort(422, 'Esta recarga ya tiene CFDI generado.');
        }

        $data = $request->validate([
            'receptor'                => 'required|array',
            'receptor.rfc'            => 'required|string|max:20',
            'receptor.nombre'         => 'required|string|max:255',
            'receptor.codigo_postal'  => 'required|string|max:10',
            'receptor.regimen_fiscal' => 'required|string|max:10',
            'receptor.uso_cfdi'       => 'required|string|max:10',
            'receptor.email'          => 'required|email',
            'confirmar_duplicado'     => 'sometimes|boolean',
        ]);

        // Cada factura manual es un pago distinto (por eso se puede facturar varias veces),
        // pero una igual (mismo RFC y monto) en las últimas 24 h casi siempre es un doble clic.
        if (! ($data['confirmar_duplicado'] ?? false)) {
            $previa = SuscripcionFactura::where('empresa_id', $empresa->id)
                ->whereNull('stripe_invoice_id')
                ->where('monto', (float) $data['monto'])
                ->whereNotIn('cfdi_status', ['cancelado', 'error'])
                ->where('created_at', '>=', now()->subDay())
                ->latest('id')
                ->get()
                ->first(fn ($f) => strtoupper(trim((string) ($f->receptor['rfc'] ?? ''))) === strtoupper(trim($data['receptor']['rfc'])));
            if ($previa) {
                return response()->json([
                    'code'    => 'posible_duplicado',
                    'message' => 'Ya se facturaron $' . number_format((float) $previa->monto, 2) . ' a ' . $previa->receptor['rfc']
                        . ' hace ' . $previa->created_at->diffForHumans(null, true) . ' (factura #' . $previa->id . '). ¿Es otro pago?',
                ], 409);
            }
        }

        $this->assertSuperAdminReady();

        $provider = SuperAdminConfig::get('fiscal_pac_provider', \App\Services\Pac\PacManager::DEFAULT);
        $ctx      = $this->superAdminCtx();
        $pac      = $this->superAdminPac();
        $serie    = SuperAdminConfig::get('fiscal_serie', 'SS');
        $folio    = (int) SuperAdminConfig::get('fiscal_folio_actual', 0) + 1;

        // Subtotal = pesos recargados. precio_con_iva = pesos * 1.16 → PAC des-IVA → subtotal $pesos + IVA 16%
        $precioConIva = round((float) $recarga->pesos * 1.16, 2);

        $invoice = [
            'tipo'        => 'I',
            'serie'       => $serie,
            'folio'       => $folio,
            'tasa_iva'    => 0.16,
            'metodo_pago' => 'PUE',
            'forma_pago'  => '03',
            'referencia'  => 'recarga-'.$recarga->id,
            'emisor'      => $ctx,
            'receptor'    => [
                'es_publico'     => false,
                'rfc'            => $data['receptor']['rfc'],
                'nombre'         => $data['receptor']['nombre'],
                'codigo_postal'  => $data['receptor']['codigo_postal'],
                'regimen_fiscal' => $data['receptor']['regimen_fiscal'],
                'uso_cfdi'       => $data['receptor']['uso_cfdi'],
            ],
            'items' => [[
                'descripcion'    => 'Recarga de crédito CFDI — ' . $recarga->empresa->nombre,
                'clave_sat'      => '80141600',
                'clave_unidad'   => 'E48',
                'unidad'         => 'Servicio',
                'cantidad'       => 1,
                'precio_con_iva' => $precioConIva,
            ]],
        ];

        try {
            $result = $pac->crearFactura($ctx, $invoice);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        SuperAdminConfig::set('fiscal_folio_actual', $folio);

        $xml   = $result['xml']    ?? null;
        $uuid  = $result['uuid']   ?? null;
        $pacId = $result['pac_id'] ?? null;

        $factura = SuscripcionFactura::create([
            'empresa_id'        => $recarga->empresa_id,
            'stripe_invoice_id' => null,
            'cfdi_uuid'         => $uuid,
            'cfdi_facturapi_id' => $provider === 'facturapi' ? $pacId : null,
            'cfdi_pac_id'       => $pacId,
            'cfdi_pac'          => $provider,
            'cfdi_xml'          => $xml,
            'cfdi_status'       => $result['status'] ?? 'timbrado',
            'receptor'          => $data['receptor'],
            'monto'             => $precioConIva,
            'moneda'            => 'MXN',
            'concepto'          => 'Recarga de crédito CFDI — ' . $recarga->empresa->nombre,
        ]);

        $recarga->update(['factura_id' => $factura->id]);

        // Guardar datos_facturacion para próximas facturas
        $recarga->empresa->update(['datos_facturacion' => $data['receptor']]);

        if ($factura->cfdi_status !== 'timbrado') {
            return response()->json([
                'message' => 'Registrada en Fiscor; se está timbrando. Se enviará a '.$data['receptor']['email'].' en cuanto tenga UUID.',
                'factura' => $factura,
                'recarga' => $recarga->fresh('factura'),
            ]);
        }

        if ($factura->cfdi_pac === FiscorPac::KEY) {
            EnviarFacturaFiscor::dispatch($factura->id, $data['receptor']['email']);

            return response()->json([
                'message' => 'CFDI generado. El XML y PDF se envían a '.$data['receptor']['email'].' en un momento.',
                'factura' => $factura,
                'recarga' => $recarga->fresh('factura'),
            ]);
        }

        try {
            $ctxPdf = array_merge($ctx, ['cfdi_xml' => $xml]);
            $pdfRaw = $pac->descargarPdf($ctxPdf, $pacId);
            $pdfB64 = base64_encode($pdfRaw);
            Mail::to($data['receptor']['email'])
                ->queue(new \App\Mail\FacturaSuscripcionMail($factura, $xml ?? '', $pdfB64));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Error enviando mail recarga #{$recarga->id}: {$e->getMessage()}");
        }

        return response()->json([
            'message' => 'CFDI generado correctamente',
            'factura' => $factura,
            'recarga' => $recarga->fresh('factura'),
        ]);
    }

    /**
     * POST /api/superadmin/facturas/{factura}/cancelar {motivo, uuid_relacionado?}
     * Cancela ante el SAT con el PAC que la emitió. Si el receptor debe aceptar, queda
     * `cancellation_requested` y `fiscor:sync` la concilia.
     */
    public function cancelarSuperAdmin(Request $request, SuscripcionFactura $factura)
    {
        $data = $request->validate([
            'motivo'           => 'required|in:01,02,03,04',
            'uuid_relacionado' => 'required_if:motivo,01|nullable|uuid',
        ]);
        if (! $factura->cfdi_uuid || ! $factura->cfdi_pac_id || $factura->cfdi_status !== 'timbrado') {
            abort(422, $factura->cfdi_status === 'cancelado' ? 'Esta factura ya está cancelada.' : 'Solo se puede cancelar una factura timbrada y vigente.');
        }

        try {
            $pac = \App\Services\Pac\PacManager::make($factura->cfdi_pac ?? 'sw_sapiens');
            $ctx = array_merge($this->superAdminCtx(), ['cfdi_xml' => $factura->cfdi_xml]);
            $r   = $pac->cancelarFactura($ctx, $factura->cfdi_pac_id, $data['motivo'], $data['uuid_relacionado'] ?? null);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $pendiente = ($r['status'] ?? null) === 'cancel_pending';
        $factura->update(['cfdi_status' => $pendiente ? 'cancellation_requested' : 'cancelado']);

        return response()->json([
            'message' => $pendiente ? 'Cancelación solicitada: el receptor debe aceptarla en el SAT.' : 'Factura cancelada.',
            'factura' => $factura->fresh(),
        ]);
    }

    /** POST /api/superadmin/facturas/{factura}/reenviar */
    public function reenviarSuperAdmin(Request $request, SuscripcionFactura $factura)
    {
        $email = $request->input('email', $factura->receptor['email'] ?? null);
        if (!$email) abort(422, 'Email requerido');
        if ($factura->cfdi_status !== 'timbrado') abort(422, 'El CFDI todavía no está timbrado.');

        if ($factura->cfdi_pac === FiscorPac::KEY) {
            EnviarFacturaFiscor::dispatch($factura->id, $email);

            return response()->json(['message' => 'CFDI reenviado a ' . $email]);
        }

        $pac    =\App\Services\Pac\PacManager::make($factura->cfdi_pac ?? 'sw_sapiens');
        $ctx    = array_merge($this->superAdminCtx(), ['cfdi_xml' => $factura->cfdi_xml]);
        $pdfRaw = $pac->descargarPdf($ctx, $factura->cfdi_pac_id);
        $pdfB64 = base64_encode($pdfRaw);

        Mail::to($email)->queue(new FacturaSuscripcionMail($factura, $factura->cfdi_xml ?? '', $pdfB64));

        return response()->json(['message' => 'CFDI reenviado a ' . $email]);
    }
}
