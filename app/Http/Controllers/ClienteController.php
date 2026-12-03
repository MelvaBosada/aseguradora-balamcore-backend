<?php
// app/Http/Controllers/ClienteController.php

namespace App\Http\Controllers;

use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ClienteController extends Controller
{
    /**
     * Mensajes de validación en español
     */
    private function mensajes(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'email' => 'El campo :attribute debe ser un correo válido.',
            'date' => 'El campo :attribute debe ser una fecha válida.',
            'in' => 'El valor seleccionado en :attribute no es válido.',
            'max.string' => 'El campo :attribute no debe tener más de :max caracteres.',
            'size.string' => 'El campo :attribute debe tener exactamente :size caracteres.',
            'unique' => 'El :attribute ya está registrado.',
        ];
    }

    /**
     * Nombres amigables de los campos
     */
    private function atributos(): array
    {
        return [
            'nombre' => 'nombre',
            'apellido' => 'apellido',
            'telefono' => 'teléfono',
            'correo' => 'correo',
            'rfc' => 'RFC',
            'curp' => 'CURP',
            'domicilio' => 'domicilio',
            'fechaAlta' => 'fecha de alta',
            'fecha_nacimiento' => 'fecha de nacimiento',
            'genero' => 'género',
            'estado_civil' => 'estado civil',
            'nacionalidad' => 'nacionalidad',
            'tipo_identificacion' => 'tipo de identificación',
            'numero_identificacion' => 'número de identificación',
            'telefono_alternativo' => 'teléfono alternativo',
            'municipio' => 'municipio',
            'estado' => 'estado',
            'codigo_postal' => 'código postal',
            'ocupacion' => 'ocupación',
            'estatus' => 'estatus',
        ];
    }

    /**
     * Obtener listado de clientes con paginación
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        $query = Cliente::where('id_aseguradora', $user->id_aseguradora);

        // Filtro por búsqueda
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'LIKE', "%{$search}%")
                  ->orWhere('apellidos', 'LIKE', "%{$search}%")
                  ->orWhere('rfc', 'LIKE', "%{$search}%")
                  ->orWhere('curp', 'LIKE', "%{$search}%")
                  ->orWhere('numero_de_telefono', 'LIKE', "%{$search}%")
                  ->orWhere('correo', 'LIKE', "%{$search}%");
            });
        }

        // Filtro por estatus
        if ($request->has('estatus') && $request->estatus !== 'Todos') {
            $query->where('estatus', $request->estatus);
        }

        // Paginación
        $perPage = $request->get('per_page', 8);
        $clientes = $query->orderBy('id', 'desc')->paginate($perPage);

        // Transformar datos para que coincidan con el frontend (TODOS los campos)
        $clientes->getCollection()->transform(function ($cliente) {
            return [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellidos,
                'telefono' => $cliente->numero_de_telefono,
                'whatsapp_opt_in' => $cliente->whatsapp_opt_in,
                'whatsapp_telefono' => $cliente->whatsapp_telefono,
                'curp' => $cliente->curp,
                'rfc' => $cliente->rfc,
                'domicilio' => $cliente->domicilio,
                'correo' => $cliente->correo,
                'estatus' => $cliente->estatus,
                'fechaAlta' => $cliente->fecha_registro ? $cliente->fecha_registro->format('Y-m-d') : null,
                // Campos adicionales para el detalle
                'fecha_nacimiento' => $cliente->fecha_nacimiento,
                'genero' => $cliente->genero,
                'estado_civil' => $cliente->estado_civil,
                'nacionalidad' => $cliente->nacionalidad,
                'tipo_identificacion' => $cliente->tipo_identificacion,
                'numero_identificacion' => $cliente->numero_identificacion,
                'telefono_alternativo' => $cliente->telefono_alternativo,
                'municipio' => $cliente->municipio,
                'estado' => $cliente->estado,
                'codigo_postal' => $cliente->codigo_postal,
                'ocupacion' => $cliente->ocupacion,
            ];
        });

        return response()->json([
            'data' => $clientes->items(),
            'current_page' => $clientes->currentPage(),
            'last_page' => $clientes->lastPage(),
            'per_page' => $clientes->perPage(),
            'total' => $clientes->total(),
        ]);
    }

    /**
     * Obtener un cliente específico
     */
    public function show($id)
    {
        $user = auth()->user();

        $cliente = Cliente::where('id', $id)
            ->where('id_aseguradora', $user->id_aseguradora)
            ->firstOrFail();

        return response()->json([
            'id' => $cliente->id,
            'nombre' => $cliente->nombre,
            'apellido' => $cliente->apellidos,
            'telefono' => $cliente->numero_de_telefono,
            'whatsapp_opt_in' => $cliente->whatsapp_opt_in,
            'whatsapp_telefono' => $cliente->whatsapp_telefono,
            'curp' => $cliente->curp,
            'rfc' => $cliente->rfc,
            'domicilio' => $cliente->domicilio,
            'correo' => $cliente->correo,
            'estatus' => $cliente->estatus,
            'fechaAlta' => $cliente->fecha_registro ? $cliente->fecha_registro->format('Y-m-d') : null,
            'fecha_nacimiento' => $cliente->fecha_nacimiento,
            'genero' => $cliente->genero,
            'estado_civil' => $cliente->estado_civil,
            'nacionalidad' => $cliente->nacionalidad,
            'tipo_identificacion' => $cliente->tipo_identificacion,
            'numero_identificacion' => $cliente->numero_identificacion,
            'telefono_alternativo' => $cliente->telefono_alternativo,
            'municipio' => $cliente->municipio,
            'estado' => $cliente->estado,
            'codigo_postal' => $cliente->codigo_postal,
            'ocupacion' => $cliente->ocupacion,
        ]);
    }

    /**
     * Crear un nuevo cliente
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nombre' => 'required|string|max:150',
            'apellido' => 'required|string|max:150',
            'telefono' => 'required|string|max:15',
            'whatsapp_opt_in' => 'sometimes|boolean',
            'whatsapp_telefono' => 'nullable|string|max:20',
            'correo' => 'required|email|max:100|unique:clientes,correo',
            'rfc' => 'required|string|max:13|unique:clientes,rfc',
            'curp' => 'required|string|size:18|unique:clientes,curp',
            'domicilio' => 'required|string|max:255',
            'fechaAlta' => 'nullable|date',
            'fecha_nacimiento' => 'nullable|date',
            'genero' => 'nullable|in:masculino,femenino,otro',
            'estado_civil' => 'nullable|in:soltero,casado,divorciado,viudo,union_libre',
            'nacionalidad' => 'nullable|string|max:50',
            'tipo_identificacion' => 'nullable|in:ine,pasaporte,cedula_profesional,licencia',
            'numero_identificacion' => 'nullable|string|max:30',
            'telefono_alternativo' => 'nullable|string|max:15',
            'municipio' => 'nullable|string|max:100',
            'estado' => 'nullable|string|max:50',
            'codigo_postal' => 'nullable|string|max:10',
            'ocupacion' => 'nullable|string|max:100',
        ], $this->mensajes(), $this->atributos());

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Obtener id_aseguradora e id_usuario del usuario autenticado
        $user = auth()->user();

        $cliente = Cliente::create([
            'id_aseguradora' => $user->id_aseguradora,
            'id_usuario' => $user->id,
            'nombre' => $request->nombre,
            'apellidos' => $request->apellido,
            'fecha_nacimiento' => $request->fecha_nacimiento,
            'genero' => $request->genero,
            'estado_civil' => $request->estado_civil,
            'nacionalidad' => $request->nacionalidad ?? 'Mexicana',
            'curp' => $request->curp,
            'rfc' => $request->rfc,
            'tipo_identificacion' => $request->tipo_identificacion,
            'numero_identificacion' => $request->numero_identificacion,
            'numero_de_telefono' => $request->telefono,
            'whatsapp_opt_in' => $request->boolean('whatsapp_opt_in'),
            'whatsapp_telefono' => $request->whatsapp_telefono,
            'telefono_alternativo' => $request->telefono_alternativo,
            'correo' => $request->correo,
            'domicilio' => $request->domicilio,
            'municipio' => $request->municipio,
            'estado' => $request->estado,
            'codigo_postal' => $request->codigo_postal,
            'ocupacion' => $request->ocupacion,
            'fecha_registro' => $request->fechaAlta ?? now(),
            'estatus' => 'activo',
        ]);

        return response()->json([
            'message' => 'Cliente creado exitosamente',
            'cliente' => $cliente
        ], 201);
    }

    /**
     * Actualizar un cliente
     */
    public function update(Request $request, $id)
    {
        $user = auth()->user();

        $cliente = Cliente::where('id', $id)
            ->where('id_aseguradora', $user->id_aseguradora)
            ->firstOrFail();

        $validator = Validator::make($request->all(), [
            'nombre' => 'string|max:150',
            'apellido' => 'string|max:150',
            'telefono' => 'string|max:15',
            'whatsapp_opt_in' => 'sometimes|boolean',
            'whatsapp_telefono' => 'nullable|string|max:20',
            'correo' => 'email|max:100|unique:clientes,correo,' . $id,
            'rfc' => 'string|max:13|unique:clientes,rfc,' . $id,
            'curp' => 'string|size:18|unique:clientes,curp,' . $id,
            'domicilio' => 'string|max:255',
            'fecha_nacimiento' => 'nullable|date',
            'genero' => 'nullable|in:masculino,femenino,otro',
            'estado_civil' => 'nullable|in:soltero,casado,divorciado,viudo,union_libre',
            'nacionalidad' => 'nullable|string|max:50',
            'tipo_identificacion' => 'nullable|in:ine,pasaporte,cedula_profesional,licencia',
            'numero_identificacion' => 'nullable|string|max:30',
            'telefono_alternativo' => 'nullable|string|max:15',
            'municipio' => 'nullable|string|max:100',
            'estado' => 'nullable|string|max:50',
            'codigo_postal' => 'nullable|string|max:10',
            'ocupacion' => 'nullable|string|max:100',
            'estatus' => 'nullable|in:activo,inactivo,suspendido',
        ], $this->mensajes(), $this->atributos());

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $cliente->update([
            'nombre' => $request->nombre ?? $cliente->nombre,
            'apellidos' => $request->apellido ?? $cliente->apellidos,
            'fecha_nacimiento' => $request->fecha_nacimiento ?? $cliente->fecha_nacimiento,
            'genero' => $request->genero ?? $cliente->genero,
            'estado_civil' => $request->estado_civil ?? $cliente->estado_civil,
            'nacionalidad' => $request->nacionalidad ?? $cliente->nacionalidad,
            'curp' => $request->curp ?? $cliente->curp,
            'rfc' => $request->rfc ?? $cliente->rfc,
            'tipo_identificacion' => $request->tipo_identificacion ?? $cliente->tipo_identificacion,
            'numero_identificacion' => $request->numero_identificacion ?? $cliente->numero_identificacion,
            'numero_de_telefono' => $request->telefono ?? $cliente->numero_de_telefono,
            'whatsapp_opt_in' => $request->has('whatsapp_opt_in') ? $request->boolean('whatsapp_opt_in') : $cliente->whatsapp_opt_in,
            'whatsapp_telefono' => $request->has('whatsapp_telefono') ? $request->whatsapp_telefono : $cliente->whatsapp_telefono,
            'telefono_alternativo' => $request->telefono_alternativo ?? $cliente->telefono_alternativo,
            'correo' => $request->correo ?? $cliente->correo,
            'domicilio' => $request->domicilio ?? $cliente->domicilio,
            'municipio' => $request->municipio ?? $cliente->municipio,
            'estado' => $request->estado ?? $cliente->estado,
            'codigo_postal' => $request->codigo_postal ?? $cliente->codigo_postal,
            'ocupacion' => $request->ocupacion ?? $cliente->ocupacion,
            'estatus' => $request->estatus ?? $cliente->estatus,
        ]);

        return response()->json([
            'message' => 'Cliente actualizado exitosamente',
            'cliente' => $cliente
        ]);
    }

    /**
     * Eliminar un cliente
     */
    public function destroy($id)
    {
        $user = auth()->user();

        $cliente = Cliente::where('id', $id)
            ->where('id_aseguradora', $user->id_aseguradora)
            ->firstOrFail();

        // Verificar si tiene pólizas asociadas
        $tienePolizas = DB::table('polizas')->where('id_cliente', $id)->exists();

        if ($tienePolizas) {
            return response()->json([
                'message' => 'No se puede eliminar el cliente porque tiene pólizas asociadas'
            ], 400);
        }

        $cliente->delete();

        return response()->json([
            'message' => 'Cliente eliminado exitosamente'
        ]);
    }
}