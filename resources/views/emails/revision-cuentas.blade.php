@extends('emails.layout')

@section('title', 'Revisión de cuentas')

@section('content')

<h1 style="margin:0 0 8px;font-size:22px;font-weight:800;color:#111827;">Hay cuentas que no cuadran</h1>
<p style="margin:0 0 24px;font-size:15px;color:#6b7280;line-height:1.6;">
  La revisión de anoche encontró {{ count($nuevos) }} {{ count($nuevos) === 1 ? 'diferencia nueva' : 'diferencias nuevas' }}. No se cambió nada.
</p>

@foreach (array_slice($nuevos, 0, 30) as $h)
<div style="border-top:1px solid #e5e7eb;padding:12px 0;">
  <p style="margin:0;font-size:12px;color:#6b7280;">{{ $h['empresa'] ?? 'Sin negocio' }}</p>
  <p style="margin:2px 0;font-size:15px;font-weight:700;color:#111827;">{{ $h['titulo'] }}</p>
  <p style="margin:0;font-size:14px;color:#374151;line-height:1.5;">{{ $h['detalle'] }}</p>
</div>
@endforeach

@if (count($nuevos) > 30)
<p style="margin:12px 0 0;font-size:14px;color:#6b7280;">Y {{ count($nuevos) - 30 }} más en el panel.</p>
@endif

<p style="margin:28px 0 0;">
  <a href="{{ $panel }}" style="display:inline-block;background:#2563eb;color:white;text-decoration:none;padding:12px 24px;border-radius:10px;font-weight:700;font-size:15px;">Ver las {{ $total }} en el panel</a>
</p>

@endsection
