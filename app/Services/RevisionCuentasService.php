<?php

namespace App\Services;

use App\Mail\RevisionCuentasMail;
use App\Models\SuperAdminConfig;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Compara los totales guardados contra los registros de donde salen, en todos los negocios. Solo lee: no corrige.
 * Una función nueva que guarde un saldo o un total que también se pueda calcular debe agregar aquí su revisión.
 */
class RevisionCuentasService
{
    /** Llave de `superadmin_config` con el último resultado. */
    public const LLAVE = 'revision_cuentas';

    private const REVISIONES = ['deudas', 'pagos', 'cajas', 'existencias', 'canceladas', 'facturas', 'pedidos'];

    /** Revisa, guarda el resultado y avisa por correo solo de lo que no estaba la vez anterior. */
    public function ejecutar(bool $avisar = true): array
    {
        $antes = collect(SuperAdminConfig::get(self::LLAVE)['hallazgos'] ?? [])->pluck('clave')->flip();
        $hallazgos = $this->revisar()->map(fn ($h) => $h + ['nuevo' => ! $antes->has($h['clave'])]);
        $resultado = ['revisado_at' => now()->toIso8601String(), 'hallazgos' => $hallazgos->values()->all()];

        $nuevos = $hallazgos->where('nuevo', true)->values();
        if ($avisar && $nuevos->isNotEmpty() && $correos = $this->correos()) {
            Mail::to($correos)->queue(new RevisionCuentasMail($nuevos->all(), $hallazgos->count()));
        }
        // Una revisión sin aviso no cuenta como avisada: lo nuevo sigue siendo nuevo en la noche.
        if ($avisar) {
            SuperAdminConfig::set(self::LLAVE, $resultado);
        }

        return $resultado;
    }

    public function correos(): array
    {
        return User::withoutGlobalScopes()->where('is_superadmin', true)->whereNotNull('email')->pluck('email')->all();
    }

    /** @return Collection<int, array{clave:string, tipo:string, empresa:?string, titulo:string, detalle:string}> */
    public function revisar(): Collection
    {
        $empresas = DB::table('empresas')->pluck('nombre', 'id');

        return collect(self::REVISIONES)->flatMap(fn ($r) => $this->{$r}()->map(fn ($h) => [
            // El importe va en la clave: si la diferencia cambia, vuelve a avisar.
            'clave'   => "{$r}:{$h[1]}:" . md5($h[3]),
            'tipo'    => $r,
            'empresa' => $empresas[$h[0]] ?? null,
            'titulo'  => $h[2],
            'detalle' => $h[3],
        ]))->values();
    }

    /** Lo que debe cada cliente = ventas a crédito vigentes (las devoluciones ya vienen en negativo) − abonos. */
    private function deudas(): Collection
    {
        $credito = DB::table('pagos')->join('ventas', 'ventas.id', '=', 'pagos.venta_id')
            ->where('pagos.metodo', 'credito')->where('ventas.estado', '!=', 'cancelada')
            ->groupBy('ventas.cliente_id')->selectRaw('ventas.cliente_id, SUM(pagos.monto) as monto');
        $abonos = DB::table('abonos')->groupBy('cliente_id')->selectRaw('cliente_id, SUM(monto) as monto');
        $debe = 'COALESCE(cr.monto, 0) - COALESCE(ab.monto, 0)';

        return DB::table('clientes')->leftJoinSub($credito, 'cr', 'cr.cliente_id', '=', 'clientes.id')
            ->leftJoinSub($abonos, 'ab', 'ab.cliente_id', '=', 'clientes.id')
            ->whereNull('clientes.deleted_at')->whereRaw("ABS(clientes.saldo_credito - ({$debe})) >= 0.005")
            ->selectRaw("clientes.id, clientes.empresa_id, clientes.nombre, clientes.saldo_credito as guardado, {$debe} as debe")->get()
            ->map(fn ($c) => [$c->empresa_id, $c->id, "Deuda de {$c->nombre}", "Dice {$this->pesos($c->guardado)} y debería ser {$this->pesos($c->debe)}"]);
    }

    /** Los pagos de cada venta suman su total. Las creadas desde una cotización no registran pagos. */
    private function pagos(): Collection
    {
        return DB::table('ventas')->join('pagos', 'pagos.venta_id', '=', 'ventas.id')->where('ventas.estado', '!=', 'cancelada')
            ->groupBy('ventas.id', 'ventas.empresa_id', 'ventas.folio', 'ventas.total')
            ->havingRaw('ABS(SUM(pagos.monto) - ventas.total) >= 0.005')
            ->selectRaw('ventas.id, ventas.empresa_id, ventas.folio, ventas.total, SUM(pagos.monto) as pagado')->get()
            ->map(fn ($v) => [$v->empresa_id, $v->id, "Venta {$v->folio}", "Total {$this->pesos($v->total)}, pero sus pagos suman {$this->pesos($v->pagado)}"]);
    }

    /** Los totales de cada turno = pagos de sus ventas vigentes. */
    private function cajas(): Collection
    {
        $metodos = ['efectivo', 'tarjeta', 'credito'];
        $sumas = collect($metodos)->map(fn ($m) => "SUM(CASE WHEN pagos.metodo = '{$m}' THEN pagos.monto ELSE 0 END) as {$m}")->implode(', ');
        $pagos = DB::table('pagos')->join('ventas', 'ventas.id', '=', 'pagos.venta_id')
            ->where('ventas.estado', '!=', 'cancelada')->whereNotNull('ventas.caja_id')
            ->groupBy('ventas.caja_id')->selectRaw("ventas.caja_id, {$sumas}");

        return DB::table('cajas')->leftJoinSub($pagos, 'p', 'p.caja_id', '=', 'cajas.id')
            ->whereRaw(collect($metodos)->map(fn ($m) => "ABS(cajas.total_{$m} - COALESCE(p.{$m}, 0)) >= 0.005")->implode(' OR '))
            ->get(['cajas.id', 'cajas.empresa_id', 'cajas.abierta_at', 'cajas.total_efectivo', 'cajas.total_tarjeta', 'cajas.total_credito', 'p.efectivo', 'p.tarjeta', 'p.credito'])
            ->map(fn ($c) => [$c->empresa_id, $c->id, "Turno {$c->id} abierto el " . substr((string) $c->abierta_at, 0, 10),
                collect($metodos)->filter(fn ($m) => abs($c->{"total_{$m}"} - (float) $c->{$m}) >= 0.005)
                    ->map(fn ($m) => "{$m}: dice {$this->pesos($c->{"total_{$m}"})} y sus ventas suman {$this->pesos($c->{$m})}")->implode('; ')]);
    }

    /** La existencia = suma de sus movimientos en el kardex. Los kits no tienen existencia propia. */
    private function existencias(): Collection
    {
        $kardex = DB::table('inventario_movimientos')->groupBy('producto_id')->selectRaw('producto_id, SUM(cantidad) as piezas');

        return DB::table('productos')->leftJoinSub($kardex, 'k', 'k.producto_id', '=', 'productos.id')
            ->whereNull('productos.deleted_at')->where('productos.es_kit', false)
            ->whereRaw('ABS(productos.stock - COALESCE(k.piezas, 0)) >= 0.0005')
            ->get(['productos.id', 'productos.empresa_id', 'productos.nombre', 'productos.stock', 'k.piezas'])
            ->map(fn ($p) => [$p->empresa_id, $p->id, "Existencia de {$p->nombre}", 'Dice ' . (float) $p->stock . ' y su historial suma ' . (float) $p->piezas]);
    }

    /** Una venta cancelada regresa todo lo que había descontado. */
    private function canceladas(): Collection
    {
        return DB::table('inventario_movimientos as m')->join('ventas', 'ventas.id', '=', 'm.venta_id')->join('productos', 'productos.id', '=', 'm.producto_id')
            ->where('ventas.estado', 'cancelada')->whereNull('productos.deleted_at')
            ->groupBy('ventas.id', 'ventas.empresa_id', 'ventas.folio', 'productos.id', 'productos.nombre')
            ->havingRaw("SUM(CASE WHEN m.tipo = 'venta' THEN 1 ELSE 0 END) > 0 AND ABS(SUM(m.cantidad)) >= 0.0005")
            ->selectRaw('ventas.id, ventas.empresa_id, ventas.folio, productos.id as producto_id, productos.nombre, SUM(m.cantidad) as piezas')->get()
            ->map(fn ($v) => [$v->empresa_id, "{$v->id}-{$v->producto_id}", "Venta cancelada {$v->folio}", "{$v->nombre}: el inventario quedó con " . (float) $v->piezas . ' piezas de diferencia']);
    }

    /** Una venta cancelada con factura vigente: se pagan impuestos de algo que no se vendió. */
    private function facturas(): Collection
    {
        return DB::table('ventas')->where('estado', 'cancelada')->whereNotNull('cfdi_uuid')->where('cfdi_status', 'timbrado')
            ->get(['id', 'empresa_id', 'folio', 'total'])
            ->map(fn ($v) => [$v->empresa_id, $v->id, "Factura de {$v->folio}", "La venta de {$this->pesos($v->total)} está cancelada, pero su factura sigue vigente"]);
    }

    /** La venta de un pedido entregado se pagó con lo que el cliente dejó en él. */
    private function pedidos(): Collection
    {
        return DB::table('pedidos')->join('ventas', 'ventas.id', '=', 'pedidos.venta_id')->leftJoin('pedido_pagos', 'pedido_pagos.pedido_id', '=', 'pedidos.id')
            ->where('ventas.estado', '!=', 'cancelada')
            ->groupBy('pedidos.id', 'pedidos.empresa_id', 'pedidos.folio', 'ventas.folio', 'ventas.total')
            ->havingRaw('ABS(COALESCE(SUM(pedido_pagos.monto), 0) - ventas.total) >= 0.005')
            ->selectRaw('pedidos.id, pedidos.empresa_id, pedidos.folio, ventas.folio as venta, ventas.total, COALESCE(SUM(pedido_pagos.monto), 0) as pagado')->get()
            ->map(fn ($p) => [$p->empresa_id, $p->id, "Pedido {$p->folio}", "Su venta {$p->venta} es de {$this->pesos($p->total)}, pero el cliente pagó {$this->pesos($p->pagado)}"]);
    }

    private function pesos(mixed $monto): string
    {
        return ((float) $monto < 0 ? '−$' : '$') . number_format(abs((float) $monto), 2);
    }
}
