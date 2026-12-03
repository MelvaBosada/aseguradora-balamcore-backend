<?php

namespace App\Services;

use App\Models\Evaluacion;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use RuntimeException;

class EvaluacionPdfService
{
    public function __construct(private AseguradoraLogoService $logos) {}

    public function generar(Evaluacion $evaluacion): string
    {
        return Pdf::loadView('pdf.evaluacion', $this->datos($evaluacion))
            ->setPaper('letter', 'portrait')
            ->output();
    }

    public function nombreArchivo(Evaluacion $evaluacion): string
    {
        return 'Evaluacion-EV-'.str_pad((string) $evaluacion->id, 6, '0', STR_PAD_LEFT).'.pdf';
    }

    public function datos(Evaluacion $evaluacion): array
    {
        $evaluacion->loadMissing([
            'siniestro.aseguradora',
            'siniestro.reporte.poliza.cliente',
            'empleado',
            'cobertura',
            'siniestro.indemnizaciones',
        ]);

        $siniestro = $evaluacion->siniestro;
        $poliza = $siniestro?->reporte?->poliza;
        $cliente = $poliza?->cliente;
        $aseguradora = $siniestro?->aseguradora;

        if (
            ! $siniestro
            || ! $poliza
            || ! $cliente
            || ! $aseguradora
            || (int) $evaluacion->id_siniestro !== (int) $siniestro->id
            || (int) $siniestro->id_aseguradora !== (int) $poliza->id_aseguradora
            || (int) $cliente->id_aseguradora !== (int) $siniestro->id_aseguradora
        ) {
            throw new RuntimeException('La evaluación no tiene una relación válida con su cliente y aseguradora.');
        }

        $indemnizacion = $siniestro->indemnizaciones->firstWhere('id_evaluaciones', $evaluacion->id);
        $calculo = $evaluacion->calculo ?? [];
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
            'tituloDocumento' => 'Evaluación de Siniestro',
            'numeroDocumento' => 'EV-'.str_pad((string) $evaluacion->id, 6, '0', STR_PAD_LEFT),
            'numeroSiniestro' => $siniestro->numero_siniestro ?: 'SIN-'.$siniestro->id,
            'numeroPoliza' => $poliza->numero_poliza ?: 'S/N',
            'fechaEmision' => now()->format('d/m/Y'),
            'cliente' => [
                'nombre' => trim($cliente->nombre.' '.$cliente->apellidos) ?: '—',
                'rfc' => $cliente->rfc ?: '—',
                'domicilio' => $cliente->domicilio ?: '—',
                'telefono' => $cliente->numero_de_telefono ?: '—',
                'correo' => $cliente->correo ?: '—',
            ],
            'siniestro' => [
                'tipo' => $this->etiqueta($siniestro->tipo),
                'fechaOcurrencia' => $this->fecha($siniestro->reporte->fecha_ocurrencia),
                'ubicacion' => $siniestro->reporte->ubicacion_accidente ?: '—',
                'causas' => $evaluacion->causas ?: '—',
                'descripcion' => $siniestro->reporte->descripcion ?: '—',
            ],
            'evaluacion' => [
                'ajustador' => $evaluacion->empleado?->nombre_completo ?: 'Asignado por Sistema',
                'fechaInspeccion' => $this->fecha($evaluacion->fecha_inspeccion),
                'fechaEvaluacion' => $this->fecha($evaluacion->fecha_dictamen),
                'prioridad' => $this->etiqueta($siniestro->prioridad),
                'resultado' => $evaluacion->dictamen ?: 'Procedente según evaluación técnica de daños.',
                'estatus' => $this->estatusEvaluacion($evaluacion->estatus),
                'dictamen' => $evaluacion->dictamen ?: '—',
                'recomendacion' => $this->etiqueta($evaluacion->recomendacion),
                'fechaDictamen' => $this->fecha($evaluacion->fecha_dictamen),
                'nivelAutorizacion' => $this->nivelAutorizacion($evaluacion->nivel_autorizacion),
                'motivoResolucion' => $evaluacion->motivo_resolucion,
                'costoReparacion' => $this->dinero($evaluacion->costo_reparacion),
                'valorResidual' => $this->dinero($evaluacion->valor_residual),
            ],
            'calculo' => $calculo,
            'montoReclamado' => $this->dinero($siniestro->monto_reclamado),
            'montoAprobado' => $this->dinero($evaluacion->monto_recomendado),
            'deducible' => $this->dinero($siniestro->deducible_aplicado),
            'montoTotal' => $this->montoEnLetras($evaluacion->monto_recomendado),
            'pago' => [
                'formaPago' => $indemnizacion?->forma_pago ? $this->etiqueta($indemnizacion->forma_pago) : 'No especificado',
                'banco' => $indemnizacion?->banco ?: '—',
                'titular' => $indemnizacion?->titular_cuenta ?: '—',
                'cuenta' => $this->cuentaOculta($indemnizacion?->cuenta_bancaria),
                'fechaAutorizacion' => $this->fecha($indemnizacion?->fecha_autorizacion),
                'fechaPago' => $this->fecha($indemnizacion?->fecha_pago),
                'referencia' => $indemnizacion?->referencia_pago ?: '—',
                'estatus' => $indemnizacion ? $this->etiqueta($indemnizacion->estatus) : 'Pendiente',
            ],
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

    private function estatusEvaluacion(string $estatus): string
    {
        return [
            'borrador' => 'Borrador',
            'en_revision' => 'Por autorizar',
            'aprobada' => 'Aprobada',
            'rechazada' => 'Devuelta',
        ][$estatus] ?? $this->etiqueta($estatus);
    }

    private function nivelAutorizacion(?string $nivel): string
    {
        return [
            'auto' => 'Automática (dentro del límite del ajustador)',
            'supervisor' => 'Supervisor',
            'gerente' => 'Gerencia',
        ][$nivel ?? ''] ?? '—';
    }

    private function cuentaOculta(?string $cuenta): string
    {
        return $cuenta ? '•••• '.substr($cuenta, -4) : '—';
    }

    private function montoEnLetras($monto): string
    {
        $monto = (float) $monto;
        $entero = (int) floor($monto);
        $centavos = (int) round(($monto - $entero) * 100);

        return number_format($entero, 0, '', ' ').' pesos '.str_pad((string) $centavos, 2, '0', STR_PAD_LEFT).'/100 M.N.';
    }
}
