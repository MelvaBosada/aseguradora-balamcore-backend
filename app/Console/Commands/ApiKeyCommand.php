<?php

namespace App\Console\Commands;

use App\Http\Controllers\ApiListadosController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApiKeyCommand extends Command
{
    protected $signature = 'apikey:gestionar
                            {accion : crear | listar | revocar}
                            {valor? : nombre del equipo (crear) o id (revocar)}
                            {--listados=planes : listados permitidos, separados por coma}
                            {--dias= : días de vigencia (opcional)}
                            {--aseguradora= : ID de aseguradora para listados de pólizas}';

    protected $description = 'Crea, lista o revoca API keys para sistemas externos';

    public function handle(): int
    {
        switch ($this->argument('accion')) {
            case 'crear':
                return $this->crear();
            case 'listar':
                return $this->listar();
            case 'revocar':
                return $this->revocar();
            default:
                $this->error('Acción inválida. Usa: crear | listar | revocar');

                return self::FAILURE;
        }
    }

    private function crear(): int
    {
        $nombre = $this->argument('valor');
        if (! $nombre) {
            $this->error('Falta el nombre. Ej: php artisan apikey:gestionar crear "Equipo Contabilidad"');

            return self::FAILURE;
        }

        $listados = array_values(array_filter(array_map('trim', explode(',', $this->option('listados')))));
        $invalidos = array_diff($listados, ApiListadosController::LISTADOS);
        if (empty($listados) || $invalidos) {
            $this->error('Listados inválidos. Disponibles: '.implode(', ', ApiListadosController::LISTADOS));

            return self::FAILURE;
        }

        $idAseguradora = $this->option('aseguradora');
        if (in_array('polizas', $listados, true) && ! $idAseguradora) {
            $this->error('El listado de pólizas requiere --aseguradora=ID.');

            return self::FAILURE;
        }

        if ($idAseguradora !== null && $idAseguradora !== '') {
            if (! ctype_digit((string) $idAseguradora)
                || ! DB::table('aseguradoras')->where('id', (int) $idAseguradora)->exists()) {
                $this->error('La aseguradora indicada no existe.');

                return self::FAILURE;
            }
        } else {
            $idAseguradora = null;
        }

        $plano = 'bc_live_'.Str::random(40);

        DB::table('api_keys')->insert([
            'nombre' => $nombre,
            'prefijo' => substr($plano, 0, 12),
            'hash' => hash('sha256', $plano),
            'listados' => json_encode($listados),
            'id_aseguradora' => $idAseguradora,
            'expira_en' => $this->option('dias') ? now()->addDays((int) $this->option('dias')) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->info('API key creada para: '.$nombre);
        $this->line('');
        $this->line($plano);
        $this->line('');
        $this->warn('Guárdala ahora: no se vuelve a mostrar (en la BD solo queda el hash).');

        return self::SUCCESS;
    }

    private function listar(): int
    {
        $rows = DB::table('api_keys')->orderBy('id')->get()->map(fn ($k) => [
            $k->id,
            $k->nombre,
            $k->id_aseguradora ?? '-',
            $k->prefijo.'...',
            implode(',', json_decode($k->listados, true) ?? []),
            $k->activa ? 'sí' : 'no',
            $k->expira_en ?? '-',
            $k->ultimo_uso ?? '-',
        ])->all();

        $this->table(['ID', 'Equipo', 'ID Aseguradora', 'Prefijo', 'Listados', 'Activa', 'Expira', 'Último uso'], $rows);

        return self::SUCCESS;
    }

    private function revocar(): int
    {
        $id = $this->argument('valor');
        $n = DB::table('api_keys')->where('id', $id)->update(['activa' => false, 'updated_at' => now()]);
        $n ? $this->info("API key {$id} revocada.") : $this->error('No existe esa key.');

        return $n ? self::SUCCESS : self::FAILURE;
    }
}
