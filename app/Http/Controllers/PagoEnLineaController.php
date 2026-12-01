<?php

namespace App\Http\Controllers;

use App\Models\Aseguradora;
use App\Models\AseguradoraConfiguracion;
use App\Models\Poliza;
use App\Services\CobranzaService;
use App\Services\PolizaBitacoraService;
use App\Services\PolizaRecibosService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pago en línea de recibos. Rutas PÚBLICAS (el asegurado no inicia sesión), así que:
 *  - se limita el ritmo de peticiones y se puede exigir reCAPTCHA (RECAPTCHA_SECRET)
 *  - el monto SIEMPRE se calcula en el servidor desde los recibos; el navegador solo dice cuáles quiere pagar
 *  - la póliza se da por pagada SOLO cuando llega el webhook firmado de Stripe, nunca por la pantalla
 *
 * Flujo: marca() -> poliza() -> recibos() -> checkout() (formulario de Stripe dentro de la página)
 *        -> webhook() marca los recibos -> resultado() lo consulta la página
 */
class PagoEnLineaController extends Controller
{
    private const NO_ENCONTRADA = 'No encontramos recibos para esos datos. Revisa el número de póliza o comunícate con tu aseguradora.';

    /** Versión de la API de Stripe fijada para Checkout incrustado (ui_mode "embedded"). */
    private const STRIPE_VERSION = '2024-06-20';

    public function __construct(private CobranzaService $cobranza)
    {
    }

    // ───────────────────────── Marca de la aseguradora ─────────────────────────

    /** GET /pago-en-linea/marca?a=ID — logo y datos de contacto para la pantalla de inicio. */
    public function marca(Request $request)
    {
        $id    = (int) $request->query('a');
        $aseg  = $id > 0 ? Aseguradora::find($id) : null;

        return response()->json($this->marcaDe($aseg));
    }

    // ───────────────────────── Paso 1: póliza y endosos ─────────────────────────

    /** POST /pago-en-linea/poliza { poliza } — qué se puede pagar y si hay endosos con recibos pendientes. */
    public function poliza(Request $request)
    {
        $data = $request->validate([
            'poliza'        => ['required', 'string', 'max:40'],
            'captcha_token' => ['nullable', 'string', 'max:2000'],
        ]);

        abort_if(!$this->captchaValido($request), 422, 'No pudimos verificar que eres una persona. Inténtalo de nuevo.');

        $p = $this->buscarPoliza($data['poliza']);
        abort_if(!$p, 404, self::NO_ENCONTRADA);

        $cfg = AseguradoraConfiguracion::de((int) $p->id_aseguradora);

        // Pólizas anteriores al módulo de cobranza: se generan sus recibos al consultarla
        $this->cobranza->asegurarRecibos($p);
        $this->asegurarRecibosEndosos($p);
        $sit = $this->cobranza->situacion($p, $cfg);
        $bloqueada = $this->bloqueada($cfg, $sit);

        $pendientesPoliza = DB::table('polizas_recibos')
            ->where('id_poliza', $p->id)->where('tipo', 'poliza')->where('estatus', 'pendiente')->count();

        $endosos = DB::table('polizas_recibos as r')
            ->join('polizas_endosos as e', 'e.id', '=', 'r.id_endoso')
            ->where('r.id_poliza', $p->id)->where('r.estatus', 'pendiente')
            ->groupBy('e.id', 'e.numero_endoso', 'e.descripcion')
            ->orderBy('e.id')
            ->select('e.numero_endoso', 'e.descripcion', DB::raw('COUNT(*) as pendientes'))
            ->get();

        // TODOS los endosos de la póliza y su situación de cobro (el selector solo muestra los que tienen recibos por pagar)
        $conteo = DB::table('polizas_recibos')
            ->where('id_poliza', $p->id)->whereNotNull('id_endoso')
            ->groupBy('id_endoso')
            ->selectRaw("id_endoso, SUM(CASE WHEN estatus = 'pendiente' THEN 1 ELSE 0 END) AS pendientes, SUM(CASE WHEN estatus = 'pagado' THEN 1 ELSE 0 END) AS pagados")
            ->get()->keyBy('id_endoso');

        $endososInfo = DB::table('polizas_endosos')
            ->where('id_poliza', $p->id)->orderBy('consecutivo')
            ->get(['id', 'numero_endoso', 'descripcion', 'ajuste_prima'])
            ->map(function ($e) use ($conteo) {
                $c = $conteo->get($e->id);

                return [
                    'numero_endoso' => $e->numero_endoso,
                    'descripcion'   => $e->descripcion,
                    'ajuste'        => (float) $e->ajuste_prima,
                    // por_pagar | pagado | sin_cobro (no aumentó la prima, no genera recibo)
                    'estado'        => ($c && (int) $c->pendientes > 0) ? 'por_pagar' : (($c && (int) $c->pagados > 0) ? 'pagado' : 'sin_cobro'),
                ];
            })->values();

        return response()->json([
            'poliza'            => $p->numero_poliza,
            'ramo'              => $p->tipo,
            'asegurado'         => $this->enmascarar(trim(($p->cliente->nombre ?? '') . ' ' . ($p->cliente->apellidos ?? ''))),
            'marca'             => $this->marcaDe(Aseguradora::find($p->id_aseguradora)),
            'pendientes_poliza' => $pendientesPoliza,
            'endosos'           => $endosos,
            'endosos_info'      => $endososInfo,
            'sin_pendientes'    => $pendientesPoliza === 0 && $endosos->isEmpty(),
            'estado'            => $this->presentarEstado($sit, $cfg),
            'bloqueada'         => $bloqueada,
            'mensaje'           => $bloqueada ? $this->mensajeCese($sit, $p) : null,
        ]);
    }

    // ───────────────────────── Paso 2: recibos pendientes ─────────────────────────

    /** POST /pago-en-linea/recibos { poliza, endoso? } */
    public function recibos(Request $request)
    {
        $data = $request->validate([
            'poliza' => ['required', 'string', 'max:40'],
            'endoso' => ['nullable', 'string', 'max:70'],
        ]);

        [$p, $endoso] = $this->contexto($data['poliza'], $data['endoso'] ?? null);

        $cfg = AseguradoraConfiguracion::de((int) $p->id_aseguradora);
        $sit = $this->cobranza->situacion($p, $cfg);
        abort_if($this->bloqueada($cfg, $sit), 422, $this->mensajeCese($sit, $p));

        $hoy = now()->startOfDay();

        $lista = $this->pendientes($p, $endoso)->map(function ($r) use ($hoy) {
            $vencido = $r->fecha_vencimiento < $hoy->toDateString();

            return [
                'id'                => (int) $r->id,
                'numero_recibo'     => $r->numero_recibo,
                'periodo_desde'     => $r->periodo_desde,
                'periodo_hasta'     => $r->periodo_hasta,
                'fecha_vencimiento' => $r->fecha_vencimiento,
                'prima'             => (float) $r->total,
                'vencido'           => $vencido,
                'dias_atraso'       => $vencido
                    ? max(0, (int) Carbon::parse($r->fecha_vencimiento)->startOfDay()->diffInDays($hoy, false))
                    : 0,
            ];
        })->values();

        abort_if($lista->isEmpty(), 404, self::NO_ENCONTRADA);

        return response()->json([
            'poliza'      => $p->numero_poliza,
            'ramo'        => $p->tipo,
            'endoso'      => $endoso?->numero_endoso,
            'recibos'     => $lista,
            'total'       => round($lista->sum('prima'), 2),
            'estado'      => $this->presentarEstado($sit, $cfg),
            'actualizado' => now()->format('d/m/Y H:i'),
        ]);
    }

    // ───────────────────────── Paso 3: formulario de Stripe dentro de la página ─────────────────────────

    /**
     * POST /pago-en-linea/checkout { poliza, endoso?, recibos: [ids], email }
     * → { client_secret, stripe_account, referencia }: la página monta el formulario de Stripe sin salir.
     */
    public function checkout(Request $request)
    {
        $data = $request->validate([
            'poliza'    => ['required', 'string', 'max:40'],
            'endoso'    => ['nullable', 'string', 'max:70'],
            'recibos'   => ['required', 'array', 'min:1', 'max:24'],
            'recibos.*' => ['integer'],
            'email'     => ['required', 'email', 'max:150'],
        ]);

        [$p, $endoso] = $this->contexto($data['poliza'], $data['endoso'] ?? null);

        $cfg = AseguradoraConfiguracion::de((int) $p->id_aseguradora);
        $sit = $this->cobranza->situacion($p, $cfg);
        abort_if($this->bloqueada($cfg, $sit), 422, $this->mensajeCese($sit, $p));

        // Cuenta de Stripe de la aseguradora (Connect). Sin cuenta solo se permite en pruebas (STRIPE_RECIBOS_DIRECTO=true).
        $cuenta = $cfg->stripe_account_id ?: null;
        abort_if(
            !$cfg->pago_online_activo || (!$cuenta && !config('services.stripe.recibos_permitir_directo')),
            422,
            'El pago en línea no está disponible para esta aseguradora. Comunícate con ella para pagar.'
        );

        // Solo recibos de ESTA póliza (y endoso), pendientes, y SIN saltarse los anteriores: se paga en orden
        $pendientes = $this->pendientes($p, $endoso);
        $ids        = array_values(array_unique(array_map('intval', $data['recibos'])));
        $elegidos   = $pendientes->whereIn('id', $ids)->values();

        abort_if($elegidos->count() !== count($ids), 422, 'Alguno de los recibos ya no está disponible. Vuelve a consultar tu póliza.');

        $maximo = $elegidos->max('consecutivo');
        $faltan = $pendientes->filter(fn ($r) => $r->consecutivo < $maximo && !in_array((int) $r->id, $ids, true));
        abort_if($faltan->isNotEmpty(), 422, 'Debes pagar primero los recibos anteriores: ' . $faltan->pluck('numero_recibo')->implode(', ') . '.');

        $total = round($elegidos->sum(fn ($r) => (float) $r->total), 2);
        abort_if($total <= 0, 422, 'El total a pagar no es válido.');

        $ref = (string) Str::uuid();

        DB::table('pagos_recibos')->insert([
            'referencia'     => $ref,
            'id_aseguradora' => $p->id_aseguradora,
            'id_poliza'      => $p->id,
            'recibos_ids'    => json_encode($ids),
            'monto'          => $total,
            'email'          => $data['email'],
            'estatus'        => 'pendiente',
            'stripe_account' => $cuenta,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $front = rtrim((string) config('app.frontend_url'), '/');

        $params = [
            'ui_mode'                => 'embedded',
            'mode'                   => 'payment',
            'payment_method_types'   => ['card'],
            'customer_email'         => $data['email'],
            'client_reference_id'    => $ref,
            'metadata'               => ['pago_ref' => $ref],
            'payment_intent_data'    => ['metadata' => ['pago_ref' => $ref]],
            // Con tarjeta no sale de la página (la página lo detecta con onComplete); solo redirige si el método lo exige
            'redirect_on_completion' => 'if_required',
            'return_url'             => "{$front}/pago-en-linea?ref={$ref}",
            'expires_at'             => now()->addMinutes(60)->timestamp,
            'line_items'             => $elegidos->map(fn ($r) => [
                'quantity'   => 1,
                'price_data' => [
                    'currency'     => 'mxn',
                    'unit_amount'  => (int) round(((float) $r->total) * 100),
                    'product_data' => [
                        'name'        => "Recibo {$r->numero_recibo}",
                        'description' => "Póliza {$p->numero_poliza} · del {$r->periodo_desde} al {$r->periodo_hasta}",
                    ],
                ],
            ])->all(),
        ];

        $opciones = ['idempotency_key' => "pago-{$ref}"];
        if ($cuenta) {
            $opciones['stripe_account'] = $cuenta;   // el dinero entra a la cuenta de la aseguradora
        }

        try {
            $stripe = new \Stripe\StripeClient([
                'api_key'        => config('services.stripe.secret'),
                'stripe_version' => self::STRIPE_VERSION,
            ]);
            $session = $stripe->checkout->sessions->create($params, $opciones);
        } catch (\Throwable $e) {
            Log::error("Stripe checkout (póliza {$p->numero_poliza}): " . $e->getMessage());
            DB::table('pagos_recibos')->where('referencia', $ref)->update(['estatus' => 'fallido', 'nota' => 'No se pudo crear la sesión de pago']);
            abort(502, 'No pudimos iniciar el pago. Inténtalo de nuevo en unos minutos.');
        }

        DB::table('pagos_recibos')->where('referencia', $ref)->update(['stripe_session_id' => $session->id, 'updated_at' => now()]);

        return response()->json([
            'client_secret'  => $session->client_secret,
            'stripe_account' => $cuenta,
            'referencia'     => $ref,
            'total'          => $total,
        ]);
    }

    /** GET /pago-en-linea/resultado/{ref} — la página lo consulta hasta que el webhook confirme. */
    public function resultado(string $ref)
    {
        $pago = DB::table('pagos_recibos')->where('referencia', $ref)->first();
        abort_if(!$pago, 404, 'No encontramos ese pago.');

        $recibos = DB::table('polizas_recibos')
            ->whereIn('id', json_decode($pago->recibos_ids, true) ?: [])
            ->orderBy('id')->get(['numero_recibo', 'total']);

        return response()->json([
            'referencia' => $pago->referencia,
            'estatus'    => $pago->estatus,
            'monto'      => (float) $pago->monto,
            'poliza'     => DB::table('polizas')->where('id', $pago->id_poliza)->value('numero_poliza'),
            'recibos'    => $recibos,
            'fecha_pago' => $pago->fecha_pago,
        ]);
    }

    // ───────────────────────── Webhook de Stripe ─────────────────────────

    /**
     * POST /stripe/webhook-recibos — evento firmado. Es lo ÚNICO que marca recibos como pagados.
     * Va APARTE de /stripe/webhook (suscripciones de BalamCore): otra URL y otro secreto.
     */
    public function webhook(Request $request)
    {
        try {
            $event = \Stripe\Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                (string) config('services.stripe.recibos_webhook_secret')
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Firma inválida'], 400);
        }

        $obj = $event->data->object;
        $ref = $obj->client_reference_id ?? null;

        if (!$ref) {
            return response()->json(['ok' => true]);
        }

        switch ($event->type) {
            case 'checkout.session.completed':
                $obj->payment_status === 'paid'
                    ? $this->liquidar($ref, $obj)
                    : $this->marcar($ref, 'esperando_pago', ['pendiente']);
                break;

            case 'checkout.session.async_payment_succeeded':
                $this->liquidar($ref, $obj);
                break;

            case 'checkout.session.async_payment_failed':
                $this->marcar($ref, 'fallido', ['pendiente', 'esperando_pago']);
                break;

            case 'checkout.session.expired':
                $this->marcar($ref, 'expirado', ['pendiente']);
                break;
        }

        return response()->json(['ok' => true]);
    }

    /** Marca los recibos como pagados. Idempotente: Stripe reenvía eventos. */
    private function liquidar(string $ref, $sesion): void
    {
        DB::transaction(function () use ($ref, $sesion) {
            $pago = DB::table('pagos_recibos')->where('referencia', $ref)->lockForUpdate()->first();
            if (!$pago || $pago->estatus === 'pagado') {
                return;
            }

            // El monto cobrado debe ser el que calculamos nosotros
            if ((int) $sesion->amount_total !== (int) round(((float) $pago->monto) * 100) || strtolower((string) $sesion->currency) !== 'mxn') {
                DB::table('pagos_recibos')->where('id', $pago->id)->update([
                    'estatus' => 'revision', 'nota' => 'El monto cobrado no coincide con el calculado.', 'updated_at' => now(),
                ]);
                Log::warning("Pago {$ref}: monto cobrado distinto al calculado.");
                return;
            }

            $ids       = json_decode($pago->recibos_ids, true) ?: [];
            $recibos   = DB::table('polizas_recibos')->whereIn('id', $ids)->lockForUpdate()->get();
            $yaEstaban = $recibos->where('estatus', '!=', 'pendiente')->count();
            $intent    = is_string($sesion->payment_intent ?? null) ? $sesion->payment_intent : null;

            DB::table('polizas_recibos')->whereIn('id', $ids)->where('estatus', 'pendiente')->update([
                'estatus' => 'pagado', 'fecha_pago' => now(), 'id_pago' => $pago->id,
                'metodo_pago' => 'stripe', 'referencia_pago' => $intent, 'updated_at' => now(),
            ]);

            DB::table('pagos_recibos')->where('id', $pago->id)->update([
                'estatus'               => $yaEstaban ? 'revision' : 'pagado',
                'nota'                  => $yaEstaban ? 'Algún recibo ya estaba pagado o cancelado: revisar posible cobro doble y reembolso.' : null,
                'fecha_pago'            => now(),
                'stripe_payment_intent' => $intent,
                'updated_at'            => now(),
            ]);

            $bitacora = app(PolizaBitacoraService::class);
            foreach ($recibos->where('estatus', 'pendiente') as $r) {
                $bitacora->registrar((int) $pago->id_poliza, (int) $pago->id_aseguradora, 'pago',
                    "Recibo {$r->numero_recibo} pagado en línea (\${$r->total})");
            }
        });
    }

    private function marcar(string $ref, string $estatus, array $desde): void
    {
        DB::table('pagos_recibos')->where('referencia', $ref)->whereIn('estatus', $desde)
            ->update(['estatus' => $estatus, 'updated_at' => now()]);
    }

    // ───────────────────────── Ayudas ─────────────────────────

    private function buscarPoliza(string $numero): ?Poliza
    {
        $p = Poliza::with('cliente')->where('numero_poliza', strtoupper(trim($numero)))->first();

        return ($p && $p->estatus !== 'cancelada') ? $p : null;
    }

    /** @return array{0:Poliza, 1:?object} póliza y endoso elegido (si lo hay) */
    private function contexto(string $numeroPoliza, ?string $numeroEndoso): array
    {
        $p = $this->buscarPoliza($numeroPoliza);
        abort_if(!$p, 404, self::NO_ENCONTRADA);

        $endoso = null;
        if ($numeroEndoso) {
            $endoso = DB::table('polizas_endosos')->where('id_poliza', $p->id)->where('numero_endoso', $numeroEndoso)->first();
            abort_if(!$endoso, 404, self::NO_ENCONTRADA);
        }

        return [$p, $endoso];
    }

    /** Recibos pendientes del grupo elegido (los de la póliza, o los de un endoso), en orden de pago. */
    private function pendientes(Poliza $p, ?object $endoso)
    {
        return DB::table('polizas_recibos')
            ->where('id_poliza', $p->id)->where('estatus', 'pendiente')
            ->when($endoso, fn ($q) => $q->where('id_endoso', $endoso->id), fn ($q) => $q->where('tipo', 'poliza'))
            ->orderBy('consecutivo')->get();
    }

    /** Con la política activa, una póliza cuyos efectos ya cesaron no cobra recibos: se rehabilita con la aseguradora. */
    private function bloqueada(AseguradoraConfiguracion $cfg, array $sit): bool
    {
        return (bool) $cfg->suspender_por_falta_pago && $sit['cesada'];
    }

    private function mensajeCese(array $sit, Poliza $p): string
    {
        $fecha  = $sit['fecha_cese'] ? Carbon::parse($sit['fecha_cese'])->format('d/m/Y') : '';
        $aseg   = Aseguradora::find($p->id_aseguradora);
        $nombre = $aseg->nombre ?? 'tu aseguradora';

        return "Los efectos de esta póliza cesaron el {$fecha} por falta de pago. "
            . "Para rehabilitarla comunícate con {$nombre}.";
    }

    private function presentarEstado(array $sit, AseguradoraConfiguracion $cfg): array
    {
        return [
            'vencidos'        => $sit['vencidos'],
            'total_vencido'   => $sit['total_vencido'],
            'dias_atraso'     => $sit['dias_atraso'],
            'limite_gracia'   => $sit['limite_gracia'],
            'politica_activa' => (bool) $cfg->suspender_por_falta_pago,
        ];
    }

    private function marcaDe(?Aseguradora $a): array
    {
        return [
            'nombre'   => $a->nombre ?? null,
            'telefono' => $a->telefono ?? null,
            'correo'   => $a->correo ?? null,
            // Ajusta el nombre de la columna si tu logo vive en otra (o pásame MarcaAseguradoraController)
            'logo'     => $this->resolverLogo($a->logo_url ?? $a->logo ?? null),
        ];
    }

    /**
     * El logo que se guarda en BD suele ser una ruta ("logos/x.png") o un archivo del disco privado:
     * el navegador del cliente no puede abrirlo. Aquí se convierte a data URI para que siempre cargue.
     */
    private function resolverLogo(?string $valor): ?string
    {
        $valor = trim((string) $valor);
        if ($valor === '') {
            return null;
        }
        if (str_starts_with($valor, 'data:image')) {
            return $valor;
        }

        // Base64 crudo guardado en la columna
        if (preg_match('/^[A-Za-z0-9+\/=\r\n]{200,}$/', $valor)) {
            $bin = base64_decode($valor, true);
            return $bin ? $this->aDataUri($bin) : null;
        }

        $esUrl = (bool) preg_match('#^(https?:)?//#i', $valor);
        $ruta  = $esUrl ? (string) parse_url($valor, PHP_URL_PATH) : $valor;
        $ruta  = ltrim(preg_replace('#^/?storage/#', '', ltrim($ruta, '/')), '/');

        // Una URL externa (CDN, etc.) se deja tal cual
        if ($esUrl && !str_contains($valor, '/storage/')) {
            return $valor;
        }

        foreach (['public', 'local'] as $disco) {
            try {
                $d = Storage::disk($disco);
                if ($ruta !== '' && $d->exists($ruta) && $d->size($ruta) <= 1_500_000) {
                    return $this->aDataUri($d->get($ruta), $ruta);
                }
            } catch (\Throwable $e) {
                // sigue con el siguiente disco
            }
        }

        $fisico = public_path($ruta);
        if ($ruta !== '' && is_file($fisico) && filesize($fisico) <= 1_500_000) {
            return $this->aDataUri(file_get_contents($fisico), $ruta);
        }

        return $esUrl ? $valor : null;
    }

    private function aDataUri(string $binario, string $ruta = ''): ?string
    {
        $head = ltrim(substr($binario, 0, 200));
        $mime = (str_starts_with($head, '<svg') || str_starts_with($head, '<?xml') || str_ends_with(strtolower($ruta), '.svg'))
            ? 'image/svg+xml'
            : (new \finfo(FILEINFO_MIME_TYPE))->buffer($binario);

        return str_starts_with((string) $mime, 'image/')
            ? 'data:' . $mime . ';base64,' . base64_encode($binario)
            : null;
    }

    /**
     * Endosos que AUMENTARON la prima pero no tienen recibo (p. ej. se hicieron antes del módulo de cobranza):
     * se les genera su recibo. Idempotente.
     */
    private function asegurarRecibosEndosos(Poliza $p): void
    {
        $faltan = DB::table('polizas_endosos as e')
            ->where('e.id_poliza', $p->id)
            ->where('e.tipo_endoso', 'A')
            ->where('e.ajuste_prima', '>', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('polizas_recibos as r')->whereColumn('r.id_endoso', 'e.id'))
            ->get(['e.id', 'e.numero_endoso', 'e.ajuste_prima', 'e.fecha_efecto', 'e.created_at']);

        foreach ($faltan as $e) {
            app(PolizaRecibosService::class)->generarParaEndoso(
                $p,
                (int) $e->id,
                (string) $e->numero_endoso,
                (float) $e->ajuste_prima,
                Carbon::parse($e->fecha_efecto ?: $e->created_at)->toDateString()
            );
        }
    }

    /** "Juan Pérez" -> "J*** P***": confirma la póliza sin exponer el nombre completo. */
    private function enmascarar(string $nombre): string
    {
        return collect(preg_split('/\s+/', $nombre, -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($w) => mb_substr($w, 0, 1) . '***')->implode(' ');
    }

    /** Sin RECAPTCHA_SECRET (desarrollo) no se exige. */
    private function captchaValido(Request $request): bool
    {
        $secreto = config('services.recaptcha.secret');
        if (!$secreto) {
            return true;
        }

        try {
            return (bool) Http::asForm()->timeout(5)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret'   => $secreto,
                'response' => (string) $request->input('captcha_token'),
                'remoteip' => $request->ip(),
            ])->json('success');
        } catch (\Throwable $e) {
            return false;
        }
    }
}