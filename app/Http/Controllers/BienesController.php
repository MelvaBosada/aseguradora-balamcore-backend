<?php

namespace App\Http\Controllers;

use App\Models\Bienes;
use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Bienes asegurables de los clientes.
 *
 * El vínculo con una póliza (id_poliza) NO se captura aquí: lo maneja el módulo de pólizas al asegurar el bien.
 * La aseguradora siempre sale del usuario que inicia sesión, nunca del formulario.
 */
class BienesController extends Controller
{
    // Columnas del cliente que viajan junto con cada bien
    private const CLIENTE_COLUMNAS = 'cliente:id,nombre,apellidos,rfc,curp,correo,numero_de_telefono,domicilio';

    /** Lo que el formulario nunca puede fijar: lo decide el servidor. */
    private const PROTEGIDOS = ['foto', 'id', 'id_poliza', 'id_aseguradora'];

    /** Estatus de póliza en los que el bien se considera asegurado. */
    private const ESTATUS_VIGENTES = ['activa', 'suspendida', 'en_renovacion'];

    private function idAseg(): int
    {
        return (int) auth()->user()->id_aseguradora;
    }

    /** Solo bienes de MI aseguradora; si no, 404. */
    private function buscar($id): ?Bienes
    {
        return Bienes::where('id_aseguradora', $this->idAseg())->find($id);
    }

    /** Datos de la foto (se guarda en base64 dentro del registro, como antes). */
    private function datosFoto(Request $request): array
    {
        if (!$request->hasFile('foto')) {
            return [];
        }

        $file = $request->file('foto');

        return [
            'foto'         => base64_encode(file_get_contents($file->getRealPath())),
            'foto_nombre'  => $file->getClientOriginalName(),
            'foto_tipo'    => $file->getMimeType(),
            'foto_tamanio' => $file->getSize(),
        ];
    }

    /** ¿El bien está hoy asegurado en una póliza vigente? */
    private function polizaVigenteDe(Bienes $bien): ?string
    {
        if (!$bien->id_poliza) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::table('polizas')
            ->where('id', $bien->id_poliza)
            ->whereIn('estatus', self::ESTATUS_VIGENTES)
            ->whereDate('fecha_fin', '>=', now()->toDateString())
            ->value('numero_poliza');
    }

    public function index()
    {
        return response()->json(
            Bienes::with(self::CLIENTE_COLUMNAS)
                ->where('id_aseguradora', $this->idAseg())
                ->orderBy('id', 'asc')
                ->get()
        );
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id_cliente' => ['required', 'integer', Rule::exists('clientes', 'id')->where('id_aseguradora', $this->idAseg())],
            'tipo'       => 'required|string',
            'valor'      => 'required|numeric',
            'foto'       => 'nullable|image|max:5120', // máx 5MB
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            // Un bien nuevo nace SIN póliza y en la aseguradora de quien lo registra
            $data = $request->except(self::PROTEGIDOS)
                + $this->datosFoto($request)
                + ['id_aseguradora' => $this->idAseg(), 'id_poliza' => null];

            $bien = Bienes::create($data);

            return response()->json([
                'message' => 'Success',
                'data' => $bien->load(self::CLIENTE_COLUMNAS)
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function show($id)
    {
        $bien = Bienes::with(self::CLIENTE_COLUMNAS)
            ->where('id_aseguradora', $this->idAseg())
            ->find($id);

        if (!$bien) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json($bien);
    }

    public function update(Request $request, $id)
    {
        $bien = $this->buscar($id);

        if (!$bien) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'id_cliente' => ['sometimes', 'integer', Rule::exists('clientes', 'id')->where('id_aseguradora', $this->idAseg())],
            'foto'       => 'nullable|image|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Un bien asegurado no cambia de dueño: la póliza es del cliente original
        if ($request->filled('id_cliente') && (int) $request->id_cliente !== (int) $bien->id_cliente && $bien->id_poliza) {
            return response()->json([
                'message' => 'Este bien está ligado a una póliza y no se puede cambiar de cliente. Quítalo de la póliza primero.',
            ], 422);
        }

        try {
            // id_poliza y id_aseguradora NO se aceptan del formulario: los maneja el servidor
            $data = $request->except(self::PROTEGIDOS) + $this->datosFoto($request);

            $bien->update($data);

            return response()->json([
                'message' => 'Updated',
                'data' => $bien->load(self::CLIENTE_COLUMNAS)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        $bien = $this->buscar($id);

        if (!$bien) {
            return response()->json(['message' => 'Not found'], 404);
        }

        if ($numero = $this->polizaVigenteDe($bien)) {
            return response()->json([
                'message' => "Este bien está asegurado en la póliza {$numero}. Quítalo de la póliza (con un endoso) antes de eliminarlo.",
            ], 422);
        }

        try {
            $bien->delete();
            return response()->json(['message' => 'Deleted']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // Borra solo la foto, sin eliminar el bien completo
    public function destroyFoto($id)
    {
        $bien = $this->buscar($id);

        if (!$bien) {
            return response()->json(['message' => 'Not found'], 404);
        }

        try {
            $bien->update([
                'foto' => null,
                'foto_nombre' => null,
                'foto_tipo' => null,
                'foto_tamanio' => null,
            ]);

            return response()->json(['message' => 'Foto eliminada']);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getByRfcCliente(Request $request)
    {
        try {
            $request->validate(['rfc' => 'required|string|max:13']);

            $cliente = Cliente::where('rfc', $request->rfc)
                ->where('id_aseguradora', $this->idAseg())
                ->first();

            if (!$cliente) {
                return response()->json(['message' => 'Cliente no encontrado'], 404);
            }

            $bienes = Bienes::where('id_cliente', $cliente->id)
                ->where('id_aseguradora', $this->idAseg())
                ->where(function ($query) {
                    $query->whereNull('id_poliza')
                          ->orWhere('id_poliza', 0);
                })
                ->get()
                ->makeHidden(['foto', 'foto_url']);

            return response()->json([
                'cliente_id' => $cliente->id,
                'cliente_nombre' => $cliente->nombre . ' ' . $cliente->apellidos,
                'bienes' => $bienes
            ]);

        } catch (\Exception $e) {
            return response()->json(['message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    public function getByClienteId($clienteId)
    {
        try {
            $cliente = Cliente::where('id_aseguradora', $this->idAseg())->find($clienteId);

            if (!$cliente) {
                return response()->json(['message' => 'Cliente no encontrado'], 404);
            }

            $bienes = Bienes::where('id_cliente', $clienteId)
                ->where('id_aseguradora', $this->idAseg())
                ->get()
                ->makeHidden(['foto', 'foto_url']);

            return response()->json($bienes);

        } catch (\Exception $e) {
            return response()->json(['message' => 'Error: ' . $e->getMessage()], 500);
        }
    }
}