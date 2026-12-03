<?php

namespace Tests\Unit;

use App\Models\Aseguradora;
use App\Models\Cliente;
use App\Models\Empleado;
use App\Models\Evaluacion;
use App\Models\Indemnizaciones;
use App\Models\Poliza;
use App\Models\Reportes;
use App\Models\Siniestro;
use App\Services\EvaluacionPdfService;
use App\Services\IndemnizacionPdfService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiniestroPdfServiceTest extends TestCase
{
    public function test_it_generates_an_evaluation_pdf_from_server_data(): void
    {
        [$evaluacion] = $this->documentos();
        $servicio = app(EvaluacionPdfService::class);
        $datos = $servicio->datos($evaluacion);
        $pdf = $servicio->generar($evaluacion);

        $this->assertStringStartsWith('data:image/png;base64,', $datos['logo']);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_indemnity_pdf_masks_the_full_bank_account(): void
    {
        [, $indemnizacion] = $this->documentos();
        $pdfs = app(IndemnizacionPdfService::class);
        $datos = $pdfs->datos($indemnizacion);
        $pdf = $pdfs->generar($indemnizacion);

        $this->assertStringStartsWith('data:image/png;base64,', $datos['logo']);
        $this->assertSame('•••• 1234', $datos['pago']['cuenta']);
        $this->assertStringNotContainsString('1234567890121234', $datos['pago']['cuenta']);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    private function documentos(): array
    {
        Storage::fake('public');
        $imagen = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($imagen);
        $logo = ob_get_clean();
        imagedestroy($imagen);
        Storage::disk('public')->put('logos/aseguradora.png', $logo);

        $aseguradora = (new Aseguradora)->forceFill([
            'id' => 7,
            'nombre' => 'Aseguradora Ejemplo',
            'logo' => 'logos/aseguradora.png',
        ]);
        $cliente = (new Cliente)->forceFill([
            'id' => 51,
            'id_aseguradora' => 7,
            'nombre' => 'Sabrina',
            'apellidos' => 'Bauch',
            'numero_de_telefono' => '9994207396',
            'correo' => 'sabrina@example.test',
        ]);
        $poliza = (new Poliza)->forceFill([
            'id' => 82,
            'id_cliente' => 51,
            'id_aseguradora' => 7,
            'numero_poliza' => 'POL-000082',
        ]);
        $poliza->setRelation('cliente', $cliente);

        $reporte = (new Reportes)->forceFill([
            'id' => 21,
            'id_poliza' => 82,
            'fecha_ocurrencia' => '2026-02-01',
            'ubicacion_accidente' => 'Mérida, Yucatán',
            'descripcion' => 'Daño reportado.',
        ]);
        $reporte->setRelation('poliza', $poliza);

        $siniestro = (new Siniestro)->forceFill([
            'id' => 17,
            'id_aseguradora' => 7,
            'id_reporte' => 21,
            'numero_siniestro' => 'SIN-000017',
            'tipo' => 'accidente',
            'prioridad' => 'media',
            'monto_reclamado' => 15000,
            'deducible_aplicado' => 1000,
        ]);
        $siniestro->setRelation('aseguradora', $aseguradora);
        $siniestro->setRelation('reporte', $reporte);

        $empleado = (new Empleado)->forceFill(['nombre' => 'Ana', 'apellidos' => 'Ajustadora']);
        $evaluacion = (new Evaluacion)->forceFill([
            'id' => 91,
            'id_siniestro' => 17,
            'fecha_inspeccion' => '2026-02-02',
            'fecha_dictamen' => '2026-02-03',
            'dictamen' => 'Daño procedente.',
            'causas' => 'Colisión.',
            'recomendacion' => 'indemnizar',
            'estatus' => 'aprobada',
            'monto_recomendado' => 9000,
            'monto_evaluado' => 10000,
            'calculo' => ['monto_evaluado' => 10000, 'monto_final' => 9000, 'deducible' => 1000],
        ]);
        $evaluacion->setRelation('siniestro', $siniestro);
        $evaluacion->setRelation('empleado', $empleado);
        $evaluacion->setRelation('cobertura', null);

        $indemnizacion = (new Indemnizaciones)->forceFill([
            'id' => 92,
            'id_siniestro' => 17,
            'id_evaluaciones' => 91,
            'monto_aprobado' => 9000,
            'estatus' => 'pagada',
            'forma_pago' => 'transferencia',
            'cuenta_bancaria' => '1234567890121234',
            'banco' => 'Banco Ejemplo',
            'titular_cuenta' => 'Sabrina Bauch',
            'referencia_pago' => 'REF-92',
            'fecha_autorizacion' => '2026-02-03',
            'fecha_pago' => '2026-02-04',
            'desglose' => ['monto_evaluado' => 10000, 'deducible' => 1000, 'monto_final' => 9000],
        ]);
        $indemnizacion->setRelation('siniestro', $siniestro);
        $indemnizacion->setRelation('evaluacion', $evaluacion);
        $siniestro->setRelation('indemnizaciones', new Collection([$indemnizacion]));

        return [$evaluacion, $indemnizacion];
    }
}
