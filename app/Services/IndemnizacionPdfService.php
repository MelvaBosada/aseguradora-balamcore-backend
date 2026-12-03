<?php

namespace App\Services;

use App\Models\Indemnizaciones;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use RuntimeException;

class IndemnizacionPdfService
{
    public function __construct(private AseguradoraLogoService $logos) {}

    public function generar(Indemnizaciones $indemnizacion): string
    {
        return Pdf::loadView('pdf.indemnizacion', $this->datos($indemnizacion))
            ->setPaper('letter', 'portrait')
            ->output();
    }

    public function nombreArchivo(Indemnizaciones $indemnizacion): string
    {
        return 'Indemnizacion-'.str_pad((string) $indemnizacion->id, 6, '0', STR_PAD_LEFT).'.pdf';
    }

    public function datos(Indemnizaciones $indemnizacion): array
    {
        $indemnizacion->loadMissing([
            'siniestro.aseguradora',
            'siniestro.reporte.poliza.cliente',
            'evaluacion.empleado',
            'evaluacion.cobertura',
        ]);

        $siniestro = $indemnizacion->siniestro;
        $evaluacion = $indemnizacion->evaluacion;
        $poliza = $siniestro?->reporte?->poliza;
        $cliente = $poliza?->cliente;
        $aseguradora = $siniestro?->aseguradora;

        if (
            ! $siniestro
            || ! $evaluacion
            || ! $poliza
            || ! $cliente
            || ! $aseguradora
            || (int) $indemnizacion->id_siniestro !== (int) $siniestro->id
            || (int) $evaluacion->id_siniestro !== (int) $siniestro->id
            || (int) $evaluacion->id !== (int) $indemnizacion->id_evaluaciones
            || (int) $siniestro->id_aseguradora !== (int) $poliza->id_aseguradora
            || (int) $cliente->id_aseguradora !== (int) $siniestro->id_aseguradora
        ) {
            throw new RuntimeException('La indemnización no tiene una relación válida con su cliente y aseguradora.');
        }

        $calculo = $indemnizacion->desglose ?? $evaluacion->calculo ?? [];
        if (! isset($calculo['cobertura']) && $evaluacion->cobertura) {
            $calculo['cobertura'] = $evaluacion->cobertura->nombre;
        }
        $calculo['topes'] = array_values(array_filter(
            is_array($calculo['topes'] ?? null) ? $calculo['topes'] : [],
            fn ($tope) => is_array($tope) && ! empty($tope['aplicado'])
        ));

        return [
            'aseguradora' => $aseguradora->nombre ?: ($aseguradora->razon_social ?: 'Aseguradora'),
            'logo' => $this->logos->paraPdf($aseguradora->logo),
            'tituloDocumento' => 'Indemnización por Siniestro',
            'numeroDocumento' => 'IND-'.str_pad((string) $indemnizacion->id, 6, '0', STR_PAD_LEFT),
            'numeroSiniestro' => $siniestro->numero_siniestro ?: 'SIN-'.$siniestro->id,
            'numeroPoliza' => $poliza->numero_poliza ?: 'S/N',
            'fechaEmision' => now()->format('d/m/Y'),
            'cliente' => [
                'nombre' => trim($cliente->nombre.' '.$cliente->apellidos) ?: ($indemnizacion->titular_cuenta ?: '—'),
                'rfc' => $cliente->rfc ?: '—',
                'domicilio' => $cliente->domicilio ?: '—',
                'telefono' => $cliente->numero_de_telefono ?: '—',
                'correo' => $cliente->correo ?: '—',
            ],
            'siniestro' => [
                'tipo' => $this->etiqueta($siniestro->tipo),
                'fechaOcurrencia' => $this->fecha($siniestro->reporte->fecha_ocurrencia),
                'ubicacion' => $siniestro->reporte->ubicacion_accidente ?: '—',
                'descripcion' => $siniestro->reporte->descripcion ?: 'Sin observaciones registradas.',
            ],
            'evaluacion' => [
                'numero' => 'EVA-'.str_pad((string) $evaluacion->id, 6, '0', STR_PAD_LEFT),
                'ajustador' => $evaluacion->empleado?->nombre_completo ?: 'Asignado por Sistema',
                'fechaEvaluacion' => $this->fecha($evaluacion->fecha_dictamen),
                'resultado' => $evaluacion->dictamen ?: 'Procedente según evaluación técnica de daños.',
                'prioridad' => $this->etiqueta($siniestro->prioridad),
            ],
            'calculo' => $calculo,
            'pago' => [
                'formaPago' => $indemnizacion->forma_pago ? $this->etiqueta($indemnizacion->forma_pago) : 'Por definir',
                'banco' => $indemnizacion->banco ?: '—',
                'titular' => $indemnizacion->titular_cuenta ?: '—',
                'cuenta' => $this->cuentaOculta($indemnizacion->cuenta_bancaria),
                'fechaAutorizacion' => $this->fecha($indemnizacion->fecha_autorizacion),
                'fechaPago' => $this->fecha($indemnizacion->fecha_pago),
                'referencia' => $indemnizacion->referencia_pago ?: '—',
            ],
            'estatus' => [
                'indemnizacion' => $this->estatusIndemnizacion($indemnizacion->estatus),
                'pago' => $indemnizacion->estatus === 'pagada' ? 'Pagado' : 'Pendiente',
            ],
            'montoReclamado' => $this->dinero($siniestro->monto_reclamado),
            'montoAprobado' => $this->dinero($indemnizacion->monto_aprobado),
            'deducible' => $this->dinero($calculo['deducible'] ?? $siniestro->deducible_aplicado),
            'montoTotal' => $this->dinero($indemnizacion->monto_aprobado),
        ];
    }

    private function fecha($valor): string
    {
        return $valor ? Carbon::parse($valor)->format('d/m/Y') : '—';
    }

    private function dinero($valor): string
    {
        return '$'.number_format((float) $valor, 2).' MXN';
    }

    private function etiqueta(?string $valor): string
    {
        return $valor ? ucfirst(str_replace('_', ' ', $valor)) : '—';
    }

    private function estatusIndemnizacion(string $estatus): string
    {
        return [
            'pendiente' => 'Pendiente de datos de pago',
            'autorizada' => 'Lista para pagar',
            'pagada' => 'Pagada',
            'rechazada' => 'Anulada',
        ][$estatus] ?? $this->etiqueta($estatus);
    }

    private function cuentaOculta(?string $cuenta): string
    {
        return $cuenta ? '•••• '.substr($cuenta, -4) : '—';
    }
}
