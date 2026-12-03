<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $permisoId = DB::table('permisos')
                ->where('clave', 'gsea.folios')
                ->value('id');

            if (! $permisoId) {
                $permisoId = DB::table('permisos')->insertGetId([
                    'nombre' => 'Folios G-SEA',
                    'descripcion' => 'Consulta de folios de trámites de G-SEA',
                    'clave' => 'gsea.folios',
                ]);
            }

            $rolesAdministrador = DB::table('roles')
                ->where('nombre', 'Administrador')
                ->pluck('id');

            foreach ($rolesAdministrador as $rolId) {
                $asignado = DB::table('rolxpermiso')
                    ->where('id_rol', $rolId)
                    ->where('id_permiso', $permisoId)
                    ->exists();

                if (! $asignado) {
                    DB::table('rolxpermiso')->insert([
                        'id_rol' => $rolId,
                        'id_permiso' => $permisoId,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        $permisoId = DB::table('permisos')
            ->where('clave', 'gsea.folios')
            ->value('id');

        if (! $permisoId) {
            return;
        }

        DB::table('rolxpermiso')->where('id_permiso', $permisoId)->delete();
        DB::table('permisos')->where('id', $permisoId)->delete();
    }
};
