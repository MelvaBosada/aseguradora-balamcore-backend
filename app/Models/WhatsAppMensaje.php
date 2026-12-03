<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppMensaje extends Model
{
    protected $table = 'whatsapp_mensajes';

    protected $fillable = [
        'tenant_id',
        'cliente_id',
        'poliza_id',
        'evaluacion_id',
        'indemnizacion_id',
        'tipo',
        'telefono',
        'mensaje',
        'archivo',
        'estado',
        'respuesta_api',
        'error',
        'clave_unica',
    ];

    protected $casts = [
        'respuesta_api' => 'array',
    ];

    public function cliente()
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }
}
