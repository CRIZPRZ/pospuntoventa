@php
  use Illuminate\Support\Carbon;
  $m = fn ($v) => ((float) $v < 0 ? '−' : '') . '$' . number_format(abs((float) $v), 2);
  $menos = fn ($v) => (float) $v > 0 ? '−$' . number_format((float) $v, 2) : '$0.00';
  $dia = fn ($f, $formato) => Carbon::parse($f)->locale('es')->translatedFormat($formato);
  $esDia = $tipo === 'dia';
  $contado = $corte['ventas_contado'] ?? [];
  $dinero = $corte['dinero_caja'] ?? [];
  $entradas = $corte['entradas_efectivo'] ?? [];
  $deptos = $corte['ventas_departamento'] ?? [];
  $hayCaja = ! $esDia && ((float) $corte['entradas_caja'] > 0 || (float) $corte['salidas_caja'] > 0);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Corte {{ $negocio }}</title>
<style>
  @page { margin: 32px 36px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; margin: 0; }
  table { width: 100%; border-collapse: collapse; }
  td, th { padding: 6px 4px; vertical-align: top; }
  .r { text-align: right; white-space: nowrap; }
  .muted { color: #4b5563; }
  .head td { padding: 0; vertical-align: middle; }
  .head img { height: 52px; max-width: 110px; }
  h1 { font-size: 18px; margin: 2px 0; }
  h2 { font-size: 12px; margin: 20px 0 4px; page-break-after: avoid; }
  .total { font-size: 20px; font-weight: bold; color: #1d4ed8; }
  .rows td { border-bottom: 1px solid #e5e7eb; }
  .rows tr { page-break-inside: avoid; }
  .rows .sum td { font-weight: bold; border-top: 1px solid #111827; border-bottom: 0; }
  .cols > tbody > tr > td { width: 50%; padding: 0; }
  .dias th { font-size: 9px; text-align: right; color: #4b5563; border-bottom: 1px solid #111827; }
  .dias td { font-size: 9px; }
  .foot { margin-top: 24px; font-size: 9px; color: #4b5563; }
</style>
</head>
<body>
<table class="head"><tr>
  @if($logo)<td style="width: 1%; padding-right: 14px"><img src="{{ $logo }}" alt=""></td>@endif
  <td>
    <div class="muted">{{ $negocio }}@if($sucursal && $sucursal !== $negocio) · {{ $sucursal }}@endif</div>
    <h1>{{ $esDia ? 'Corte del Día' : 'Corte del Periodo' }}</h1>
    <div class="muted">{{ $esDia ? $dia($corte['fecha'], 'l, j \d\e F Y') : $dia($corte['fecha_inicio'], 'j \d\e F Y') . ' al ' . $dia($corte['fecha_fin'], 'j \d\e F Y') }}</div>
    <div class="muted">Cajero: {{ $corte['cajero'] ?? 'TODOS' }} · {{ $corte['num_ventas'] }} {{ (int) $corte['num_ventas'] === 1 ? 'venta' : 'ventas' }}</div>
  </td>
  <td class="r"><div class="muted">Ventas totales</div><div class="total">{{ $m($corte['ventas_totales']) }}</div></td>
</tr></table>

@if($esDia)
<table class="cols"><tr>
  <td style="padding-right: 14px">
    <h2>Ventas por forma de pago</h2>
    <table class="rows">
      <tr><td>Efectivo</td><td class="r">{{ $m($contado['efectivo'] ?? 0) }}</td></tr>
      <tr><td>Tarjeta de crédito/débito</td><td class="r">{{ $m($contado['tarjeta'] ?? 0) }}</td></tr>
      <tr><td>Crédito</td><td class="r">{{ $m($contado['credito'] ?? 0) }}</td></tr>
      @if(($contado['pedidos'] ?? 0) != 0)
      <tr><td>Pedidos entregados (cobrados antes)</td><td class="r">{{ $m($contado['pedidos']) }}</td></tr>
      @endif
      <tr class="sum"><td>Total</td><td class="r">{{ $m($corte['ventas_totales']) }}</td></tr>
    </table>
  </td>
  <td style="padding-left: 14px">
    <h2>Dinero en caja</h2>
    <table class="rows">
      <tr><td>Dinero inicial en caja</td><td class="r">{{ $m($entradas['inicio_caja'] ?? 0) }}</td></tr>
      <tr><td>Entrada de dinero (cambio)</td><td class="r">{{ $m($entradas['entrada_cambio'] ?? 0) }}</td></tr>
      <tr><td>Ventas en efectivo</td><td class="r">{{ $m($dinero['pagos_efectivo'] ?? 0) }}</td></tr>
      <tr><td>Pagos de clientes (abonos y anticipos)</td><td class="r">{{ $m($dinero['pagos_clientes'] ?? 0) }}</td></tr>
      <tr><td>Pagos a proveedores</td><td class="r">{{ $menos($dinero['pago_proveedores'] ?? 0) }}</td></tr>
      @if((float) ($dinero['salidas_caja'] ?? 0) > 0)<tr><td>Retiros y gastos</td><td class="r">{{ $menos($dinero['salidas_caja']) }}</td></tr>@endif
      <tr class="sum"><td>Total</td><td class="r">{{ $m($dinero['total'] ?? 0) }}</td></tr>
    </table>
  </td>
</tr></table>
@else
<h2>Totales del periodo</h2>
<table class="rows">
  <tr><td>Efectivo</td><td class="r">{{ $m($corte['efectivo']) }}</td></tr>
  <tr><td>Tarjeta</td><td class="r">{{ $m($corte['tarjeta']) }}</td></tr>
  <tr><td>Crédito</td><td class="r">{{ $m($corte['credito']) }}</td></tr>
  @if($hayPedidos = ($corte['pedidos'] ?? 0) != 0)
  <tr><td>Pedidos entregados (cobrados antes)</td><td class="r">{{ $m($corte['pedidos']) }}</td></tr>
  @endif
  <tr><td>Pagos de clientes (abonos y anticipos)</td><td class="r">{{ $m($corte['pagos_clientes']) }}</td></tr>
  @if(($corte['pagos_clientes_otros'] ?? 0) > 0)
  <tr><td>Otros pagos de clientes (no entraron a la caja)</td><td class="r">{{ $m($corte['pagos_clientes_otros']) }}</td></tr>
  @endif
  <tr><td>Pagos a proveedores</td><td class="r">{{ $menos($corte['pagos_proveedores']) }}</td></tr>
  @if(($corte['pagos_proveedores_otros'] ?? 0) > 0)
  <tr><td>Otros pagos a proveedores (no salieron de la caja)</td><td class="r">{{ $m($corte['pagos_proveedores_otros']) }}</td></tr>
  @endif
  @if($hayCaja)
  <tr><td>Entradas de caja</td><td class="r">{{ $m($corte['entradas_caja']) }}</td></tr>
  <tr><td>Retiros y gastos</td><td class="r">{{ $menos($corte['salidas_caja']) }}</td></tr>
  @endif
  <tr class="sum"><td>Efectivo neto (sin el fondo con que se abre la caja)</td><td class="r">{{ $m($corte['efectivo_neto']) }}</td></tr>
</table>

<h2>Por día</h2>
<table class="rows dias">
  <thead><tr><th style="text-align: left">Día</th><th>Ventas</th><th>Efectivo</th><th>Tarjeta</th><th>Crédito</th>@if($hayPedidos)<th>Pedidos</th>@endif<th>Total</th><th>Proveedores</th>@if($hayCaja)<th>Caja +/−</th>@endif<th>Efectivo neto</th></tr></thead>
  <tbody>
  @foreach($corte['por_dia'] as $d)
    <tr><td>{{ $dia($d['fecha'], 'D j M') }}</td><td class="r">{{ $d['num_ventas'] }}</td><td class="r">{{ $m($d['efectivo']) }}</td><td class="r">{{ $m($d['tarjeta']) }}</td><td class="r">{{ $m($d['credito']) }}</td>@if($hayPedidos)<td class="r">{{ $m($d['pedidos'] ?? 0) }}</td>@endif<td class="r"><strong>{{ $m($d['ventas_totales']) }}</strong></td><td class="r">{{ $menos($d['pagos_proveedores']) }}</td>@if($hayCaja)<td class="r">{{ $m($d['entradas_caja'] - $d['salidas_caja']) }}</td>@endif<td class="r">{{ $m($d['efectivo_neto']) }}</td></tr>
  @endforeach
  </tbody>
</table>
@endif

@if(count($deptos))
<h2>Ventas por proveedor</h2>
<table class="rows">
  @foreach($deptos as $d)<tr><td>{{ $d['nombre'] }}</td><td class="r">{{ $m($d['monto']) }}</td></tr>@endforeach
</table>
@endif

<div class="foot">Datos al {{ $compartido->created_at->copy()->tz(\App\Support\Fechas::tz())->locale('es')->translatedFormat('j \d\e F Y, H:i') }}. Las ventas registradas después no aparecen aquí.</div>
</body>
</html>
