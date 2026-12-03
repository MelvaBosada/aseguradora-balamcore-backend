<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $tituloDocumento }} {{ $numeroSiniestro }}</title>
    <style>
        @page { margin: 92px 38px 58px 38px; }
        * { font-family: 'DejaVu Sans', sans-serif; }
        body { font-size: 9px; color: #1f2937; margin: 0; }
        .header { position: fixed; top: -70px; left: 0; right: 0; height: 62px; border-bottom: 3px solid #0f4a35; }
        .header td { vertical-align: middle; padding-bottom: 5px; }
        .brand-table { width: auto; }
        .brand-table td { vertical-align: middle; padding: 0; }
        .logo-cell { width: 82px; padding-right: 10px !important; }
        .logo { max-width: 72px; max-height: 48px; }
        .marca { font-size: 16px; font-weight: bold; color: #0f4a35; }
        .marca-sub { font-size: 8px; color: #6b7280; }
        .titulo-doc { text-align: right; font-size: 12px; font-weight: bold; color: #0f4a35; }
        .titulo-doc small { display: block; font-size: 8px; font-weight: normal; color: #6b7280; }
        .footer { position: fixed; bottom: -38px; left: 0; right: 0; height: 28px; border-top: 1px solid #d1d5db; font-size: 7px; color: #6b7280; padding-top: 5px; }
        .pagenum:before { content: counter(page); }
        table { width: 100%; border-collapse: collapse; }
        h2 { font-size: 9px; color: #fff; background: #0f4a35; padding: 5px 7px; margin: 12px 0 5px; }
        .datos td { padding: 4px 5px; border-bottom: 1px dashed #d1d5db; vertical-align: top; }
        .datos td.k { width: 19%; color: #6b7280; }
        .datos td.v { width: 31%; font-weight: bold; }
        .texto { padding: 4px 5px; border-bottom: 1px dashed #d1d5db; line-height: 1.4; }
        .grid th { background: #e8f1ec; color: #0f4a35; text-align: left; padding: 5px 6px; font-size: 8px; border: 1px solid #c7d9cf; }
        .grid td { padding: 5px 6px; border: 1px solid #e5e7eb; vertical-align: top; }
        .grid tr.alt td { background: #f9fafb; }
        .der { text-align: right; }
        .total { border-top: 2px solid #0f4a35; font-size: 11px; font-weight: bold; color: #0f4a35; }
        .badge { display: inline-block; padding: 3px 8px; background: #e8f1ec; color: #0f4a35; font-weight: bold; }
        .firma { margin-top: 24px; page-break-inside: avoid; }
        .firma td { width: 50%; text-align: center; padding-top: 28px; }
        .firma div { border-top: 1px solid #9ca3af; padding-top: 4px; margin: 0 28px; }
        .vacio { color: #6b7280; font-style: italic; }
    </style>
</head>
<body>
    <div class="header">
        <table>
            <tr>
                <td>
                    <table class="brand-table">
                        <tr>
                            @if($logo)
                                <td class="logo-cell"><img class="logo" src="{{ $logo }}" alt="Logo de {{ $aseguradora }}"></td>
                            @endif
                            <td>
                                <div class="marca">{{ $aseguradora }}</div>
                                <div class="marca-sub">Departamento de Siniestros</div>
                            </td>
                        </tr>
                    </table>
                </td>
                <td class="titulo-doc">
                    {{ $tituloDocumento }}
                    <small>{{ $numeroDocumento }} · Emisión: {{ $fechaEmision }}</small>
                </td>
            </tr>
        </table>
    </div>
    <div class="footer">
        <table>
            <tr>
                <td>{{ $numeroDocumento }} · Póliza {{ $numeroPoliza }}</td>
                <td style="text-align:right;">Siniestro {{ $numeroSiniestro }} · Página <span class="pagenum"></span></td>
            </tr>
        </table>
    </div>
    @yield('contenido')
</body>
</html>
