@extends('pdf.siniestro_layout')

@section('contenido')
<h2>DATOS DEL ASEGURADO</h2>
<table class="datos">
    <tr>
        <td class="k">Nombre completo</td><td class="v">{{ $cliente['nombre'] }}</td>
        <td class="k">RFC</td><td class="v">{{ $cliente['rfc'] }}</td>
    </tr>
    <tr>
        <td class="k">Domicilio</td><td class="v">{{ $cliente['domicilio'] }}</td>
        <td class="k">Teléfono</td><td class="v">{{ $cliente['telefono'] }}</td>
    </tr>
    <tr>
        <td class="k">Correo electrónico</td><td class="v" colspan="3">{{ $cliente['correo'] }}</td>
    </tr>
</table>

<h2>DATOS DEL SINIESTRO</h2>
<table class="datos">
    <tr>
        <td class="k">Tipo</td><td class="v">{{ $siniestro['tipo'] }}</td>
        <td class="k">Fecha de ocurrencia</td><td class="v">{{ $siniestro['fechaOcurrencia'] }}</td>
    </tr>
    <tr>
        <td class="k">Ubicación</td><td class="v" colspan="3">{{ $siniestro['ubicacion'] }}</td>
    </tr>
    <tr><td class="k">Causas</td><td class="v" colspan="3">{{ $siniestro['causas'] }}</td></tr>
    <tr><td class="k">Descripción</td><td class="v" colspan="3">{{ $siniestro['descripcion'] }}</td></tr>
</table>

<h2>EVALUACIÓN Y DICTAMEN</h2>
<table class="datos">
    <tr>
        <td class="k">N° de evaluación</td><td class="v">{{ $numeroDocumento }}</td>
        <td class="k">Ajustador asignado</td><td class="v">{{ $evaluacion['ajustador'] }}</td>
    </tr>
    <tr>
        <td class="k">Fecha de inspección</td><td class="v">{{ $evaluacion['fechaInspeccion'] }}</td>
        <td class="k">Fecha de evaluación</td><td class="v">{{ $evaluacion['fechaEvaluacion'] }}</td>
    </tr>
    <tr>
        <td class="k">Prioridad</td><td class="v">{{ $evaluacion['prioridad'] }}</td>
        <td class="k">Estatus</td><td class="v">{{ $evaluacion['estatus'] }}</td>
    </tr>
    <tr><td class="k">Resultado</td><td class="v" colspan="3">{{ $evaluacion['resultado'] }}</td></tr>
    <tr>
        <td class="k">Recomendación</td><td class="v">{{ $evaluacion['recomendacion'] }}</td>
        <td class="k">Fecha de dictamen</td><td class="v">{{ $evaluacion['fechaDictamen'] }}</td>
    </tr>
    <tr>
        <td class="k">Valor residual</td><td class="v">{{ $evaluacion['valorResidual'] }}</td>
        <td class="k">Costo de reparación</td><td class="v">{{ $evaluacion['costoReparacion'] }}</td>
    </tr>
    @if($evaluacion['motivoResolucion'])
        <tr><td class="k">Resolución</td><td class="v" colspan="3">{{ $evaluacion['motivoResolucion'] }}</td></tr>
    @endif
</table>

@if($calculo)
    <h2>CÁLCULO DEL MONTO</h2>
    <table class="grid">
        <tbody>
            <tr><td>Cobertura aplicada</td><td>{{ $calculo['cobertura'] ?? 'Sin cobertura asignada' }}</td></tr>
            <tr><td>Daño evaluado</td><td>{{ '$'.number_format((float) ($calculo['monto_evaluado'] ?? 0), 2) }} MXN</td></tr>
            <tr><td>Deducible</td><td>{{ '$'.number_format((float) ($calculo['deducible'] ?? 0), 2) }} MXN</td></tr>
            @if((float) ($calculo['coaseguro'] ?? 0) > 0)
                <tr><td>Coaseguro (paga {{ $calculo['porcentaje_cobertura'] ?? 0 }}%)</td><td>{{ '$'.number_format((float) $calculo['coaseguro'], 2) }} MXN</td></tr>
            @endif
            @foreach(($calculo['topes'] ?? []) as $tope)
                <tr><td>Tope aplicado</td><td>{{ $tope['concepto'] ?? '—' }}</td></tr>
            @endforeach
            @if((float) ($calculo['pagos_siniestro'] ?? 0) > 0)
                <tr><td>Ya indemnizado en este siniestro</td><td>{{ '$'.number_format((float) $calculo['pagos_siniestro'], 2) }} MXN</td></tr>
            @endif
            <tr class="total"><td>Monto a indemnizar</td><td>{{ '$'.number_format((float) ($calculo['monto_final'] ?? 0), 2) }} MXN</td></tr>
            @if($evaluacion['nivelAutorizacion'] !== '—')
                <tr><td>Autorización</td><td>{{ $evaluacion['nivelAutorizacion'] }}</td></tr>
            @endif
        </tbody>
    </table>
@endif

<h2>MONTO RECLAMADO</h2>
<table class="datos">
    <tr>
        <td class="k">Monto reclamado</td><td class="v">{{ $montoReclamado }}</td>
        <td class="k">Monto aprobado</td><td class="v">{{ $montoAprobado }}</td>
    </tr>
    <tr><td class="k">Deducible</td><td class="v" colspan="3">{{ $deducible }}</td></tr>
    <tr><td class="total" colspan="4">{{ $montoTotal }}</td></tr>
</table>

<h2>DATOS DE PAGO</h2>
<table class="datos">
    <tr>
        <td class="k">Forma de pago</td><td class="v">{{ $pago['formaPago'] }}</td>
        <td class="k">Banco</td><td class="v">{{ $pago['banco'] }}</td>
    </tr>
    <tr>
        <td class="k">Titular</td><td class="v">{{ $pago['titular'] }}</td>
        <td class="k">Cuenta</td><td class="v">{{ $pago['cuenta'] }}</td>
    </tr>
    <tr>
        <td class="k">Fecha de autorización</td><td class="v">{{ $pago['fechaAutorizacion'] }}</td>
        <td class="k">Fecha de pago</td><td class="v">{{ $pago['fechaPago'] }}</td>
    </tr>
    <tr>
        <td class="k">Referencia</td><td class="v">{{ $pago['referencia'] }}</td>
        <td class="k">Estatus de pago</td><td class="v">{{ $pago['estatus'] }}</td>
    </tr>
</table>

<table class="firma">
    <tr>
        <td><div>Responsable: {{ $evaluacion['ajustador'] }}</div></td>
        <td><div>Firma y sello</div></td>
    </tr>
</table>
@endsection
