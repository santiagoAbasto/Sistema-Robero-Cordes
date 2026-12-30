<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }} — {{ $nombreEnPdf }}</title>
    <style>
        @page { margin: 18mm 16mm 20mm 16mm; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9pt;
            color: #0f172a;
            margin: 0;
        }

        .membrete { width: 100%; border-bottom: 1.4pt solid #0f172a; padding-bottom: 6pt; }
        .membrete td { vertical-align: top; }
        /* La marca es el mismo SVG que se ve al entrar al sistema. */
        /* Cuadrado, con "cordes" abajo: mas chico no se lee la palabra. */
        .marca { width: 46pt; height: 46pt; }
        .razon { font-size: 12pt; font-weight: bold; letter-spacing: .2pt; }
        .datos-casa { font-size: 6.8pt; color: #5b6b7b; }
        .doc { text-align: right; }
        .doc .tipo { font-size: 10.5pt; font-weight: bold; color: #0a6ca6; }
        .doc .num { font-size: 7.5pt; color: #5b6b7b; }

        .cliente { width: 100%; margin-top: 10pt; }
        .cliente td { padding: 2pt 10pt 2pt 0; vertical-align: top; }
        .et { font-size: 6.4pt; color: #90a0ae; text-transform: uppercase; letter-spacing: .3pt; }
        .va { font-size: 8.6pt; font-weight: bold; }

        .lineas { width: 100%; border-collapse: collapse; margin-top: 12pt; }
        .lineas th {
            font-size: 6.6pt; color: #90a0ae; text-transform: uppercase; text-align: left;
            border-bottom: .6pt solid #e6ecf2; padding: 0 4pt 3pt 0; letter-spacing: .3pt;
        }
        .lineas td { font-size: 8.4pt; padding: 4pt 4pt 4pt 0; vertical-align: top; }
        .lineas tr.linea + tr.linea td { border-top: .5pt solid #f1f5f9; }

        /* Las alternativas cuelgan de su linea (1.1, 1.2): en gris y pegadas
           a ella, para que se lean como opciones de ese item. */
        .lineas td.item { font-weight: bold; color: #0a2e45; }
        .lineas tr.alternativa td { color: #475569; border-top: none !important; padding-top: 2pt; }
        .lineas tr.alternativa td.item { color: #64748b; padding-left: 6pt; }
        /* "Alternativa" como titulo del renglon; la via de una linea comun. */
        .lineas .alt-titulo { font-weight: bold; color: #0a2e45; font-size: 7.8pt; padding-bottom: 1.5pt; }
        .lineas .via { font-weight: bold; color: #0a6ca6; font-size: 7.4pt; padding-top: 1.5pt; }
        .total-nota { font-weight: normal; font-size: 7.5pt; color: #64748b; }
        .lineas .etiqueta {
            display: inline-block; background: #f1f5f9; color: #0a2e45;
            font-weight: bold; font-size: 7.4pt; padding: 1pt 4pt; border-radius: 3pt;
            margin-right: 4pt;
        }
        .der { text-align: right; }
        .item-cliente {
            display: inline-block; background: #eef4f9; color: #0a2e45;
            font-size: 7.2pt; font-weight: bold; padding: 1pt 3pt; border-radius: 2pt;
            margin-right: 3pt;
        }
        .dato-cliente { font-size: 7.2pt; color: #5b6b7b; padding-top: 1pt; }
        .nota-linea { font-size: 7.6pt; color: #334155; padding-top: 1pt; }
        .pedido { font-size: 7pt; color: #9a6207; padding-top: 1pt; }
        /* "Aprox. 6": delante de la cantidad (pedido del cliente, 29-10-2026). */
        .aprox { font-size: 7.4pt; color: #5b6b7b; margin-right: 2pt; }
        /* Un item que no se cotiza: se ve, con su motivo, pero sin precio. */
        .no-cotiza { font-size: 7pt; font-weight: bold; color: #b4472a; padding-top: 1pt; }
        .no-cotiza-importe { text-align: center; font-size: 7pt; font-style: italic; color: #b4472a; }

        .total { width: 100%; margin-top: 6pt; border-top: 1pt solid #0f172a; }
        .total td { padding-top: 5pt; font-size: 10pt; font-weight: bold; }

        /* Plata: simbolo a la izquierda de la celda, numero a la derecha. */
        .plata { width: 100%; border-collapse: collapse; }
        .plata td { padding: 0; font-size: 8.4pt; }
        .plata .s { text-align: left; color: #8496a7; }
        .plata .n { text-align: right; }
        .total .plata td { font-size: 10pt; font-weight: bold; }
        .total .plata .s { color: #5b6b7b; }

        .condiciones { margin-top: 14pt; }
        .condiciones .tit { font-size: 6.6pt; color: #90a0ae; text-transform: uppercase; letter-spacing: .3pt; }
        .condiciones li { font-size: 8.2pt; margin: 2pt 0; }
        .condiciones .condicion { font-size: 8.2pt; margin: 3pt 0; text-align: justify; }
        .condiciones .condicion-tit { font-weight: bold; }

        /* El cierre: un renglon libre despues de las condiciones y otro antes del nombre. */
        .saludo { margin-top: 11pt; font-size: 9pt; }
        .saludo p { margin: 0; }
        .saludo .firma { margin-top: 11pt; }

        .pie {
            position: fixed; bottom: -8mm; left: 0; right: 0;
            font-size: 6.8pt; color: #90a0ae;
            border-top: .5pt solid #e6ecf2; padding-top: 4pt;
        }
    </style>
</head>
<body>

<table class="membrete">
    <tr>
        <td style="width:54pt">@if ($marca)<img class="marca" src="{{ $marca }}" alt="CORDES">@endif</td>
        <td>
            <div class="razon">ROBERTO CORDES S.A.</div>
            <div class="datos-casa">
                Palpa 3551, Buenos Aires (C1427EBA) &nbsp;·&nbsp; Tel (+54) 11 4555-3700 &nbsp;·&nbsp; www.cordes.ar
                &nbsp;·&nbsp; ventas@cordes.ar
            </div>
        </td>
        <td class="doc">
            <div class="tipo">{{ mb_strtoupper($titulo) }}</div>
            {{--
                El numero con su revision: 2026-0001 R0, R1. Es por el que
                pregunta el cliente, y la revision le dice cual de las hojas
                que tiene es la ultima.
            --}}
            @if ($consulta->numeroConRevision())
                <div class="num"><strong>N° {{ $consulta->numeroConRevision() }}</strong></div>
            @endif
            {{-- Sin emitir no es una cotizacion todavia: que no se confunda con una. --}}
            @if (! $consulta->estaEmitida())
                <div class="num" style="color:#b45309"><strong>BORRADOR</strong></div>
            @endif
            <div class="num">{{ $fecha }}</div>
            @if ($consulta->id_sistema)
                <div class="num">{{ $consulta->id_sistema }}</div>
            @endif
        </td>
    </tr>
</table>

{{-- Los datos de contacto son los que se eligieron al imprimir: la ficha no se toca. --}}
<table class="cliente">
    <tr>
        <td colspan="2">
            <div class="et">Empresa</div>
            <div class="va">{{ $nombreEnPdf }}</div>
        </td>
        <td style="width:150pt">
            <div class="et">Contactar a:</div>
            <div class="va">{{ $contacto ?: '—' }}</div>
        </td>
    </tr>
    <tr>
        <td style="width:170pt">
            <div class="et">Telefono</div>
            <div class="va">{{ $telefono ?: '—' }}</div>
        </td>
        <td>
            <div class="et">Mail</div>
            <div class="va">{{ $mail ?: '—' }}</div>
        </td>
        <td>
            <div class="et">Moneda</div>
            <div class="va">{{ $consulta->moneda?->nombre ?? '—' }}</div>
        </td>
    </tr>
    {{-- El N° de pedido del portal o la licitación: con eso el cliente la ubica (Roberto, 30-12-2026). --}}
    @if (filled($consulta->solicitud_nro))
        <tr>
            <td colspan="3">
                <div class="et">Su referencia</div>
                <div class="va">{{ $consulta->solicitud_nro }}</div>
            </td>
        </tr>
    @endif
</table>

{{--
    Cuando alguna linea se entrega en una unidad y se factura en otra —por
    metro y por kilo—, la tabla suma la cantidad y la unidad de facturacion
    antes del precio: la fila se lee como una factura, cantidad facturada por
    precio unitario igual al importe (lista del cliente, 14-10-2026). Si
    ninguna cambia de unidad, la tabla queda como siempre.
--}}
@php
    $conFacturacion = \App\Models\ConsultaLinea::hojaConFacturacion($lineas);
    // Medida y peso aproximados: "Aprox." va delante de la cantidad, que necesita mas lugar.
    $hayAprox = $lineas->contains(fn ($l) => (bool) $l->aprox);
    $totalAprox = $lineas->contains(fn ($l) => $l->aprox && $l->cuentaParaElTotal());
    // Al consumidor final los precios salen con el IVA incluido (Consulta::ivaDeLaHoja).
    $factorIva ??= 1.0;
    $leyendaIva ??= null;
    $conIva = fn ($monto) => $monto === null ? null : round((float) $monto * $factorIva, 2);
    $leyendasDelTotal = array_filter([$totalAprox ? 'aproximado' : null, $leyendaIva]);
@endphp
<table class="lineas">
    <thead>
        <tr>
            <th style="width:26pt">Item</th>
            <th style="width:{{ $hayAprox ? 58 : 38 }}pt">Cant.</th>
            <th style="width:40pt">Unidad</th>
            <th>Descripcion</th>
            @if ($conFacturacion)
                <th style="width:{{ $hayAprox ? 62 : 44 }}pt">Cant. fact.</th>
                <th style="width:40pt">Unid. fact.</th>
            @endif
            @if ($incluyeImportes)
                <th class="der" style="width:76pt">P. unitario</th>
                <th class="der" style="width:76pt">Importe</th>
            @endif
        </tr>
    </thead>
    <tbody>
        {{--
            Items 1, 2, 3 y, debajo de cada uno, sus alternativas 1.1, 1.2.
            La alternativa de una linea que se quito tampoco sale.
        --}}
        @php
            $madres = $lineas->filter(fn ($l) => ! $l->esAlternativa())->values();
            $hayAlternativas = false;
        @endphp
        @foreach ($madres as $i => $linea)
            @include('pdf.linea', ['linea' => $linea, 'numero' => $i + 1, 'esAlternativa' => false])
            @foreach ($lineas->where('alternativa_de_id', $linea->id)->values() as $k => $alternativa)
                @php $hayAlternativas = true; @endphp
                @include('pdf.linea', ['linea' => $alternativa, 'numero' => ($i + 1).'.'.($k + 1), 'esAlternativa' => true])
            @endforeach
        @endforeach
    </tbody>
</table>

@if ($incluyeImportes)
    <table class="total">
        <tr>
            <td>Total{{ $leyendasDelTotal ? ' ('.implode(', ', $leyendasDelTotal).')' : '' }} @if ($hayAlternativas)<span class="total-nota">(sin considerar las alternativas)</span>@endif</td>
            <td style="width:80pt">@include('pdf.plata', ['monto' => $total])</td>
        </tr>
    </table>
@endif

@if ($condiciones->isNotEmpty())
    {{--
        Con titulo van como parrafo —"Entrega: 90 dias corridos..."—, que es
        como se escriben en la hoja. Las sueltas, sin titulo, siguen como lista.
    --}}
    <div class="condiciones">
        <div class="tit">Condiciones</div>

        @foreach ($condiciones->whereNotNull('titulo') as $condicion)
            <div class="condicion">
                <span class="condicion-tit">{{ $condicion->titulo }}:</span>
                {{-- Con negritas y colores si los tiene (App\Services\FormatoDeTexto): sale escapado. --}}
                {!! \App\Services\FormatoDeTexto::html($condicion->texto) !!}
            </div>
        @endforeach

        @php($sueltas = $condiciones->whereNull('titulo'))
        @if ($sueltas->isNotEmpty())
            <ul style="margin:4pt 0 0 12pt; padding:0">
                @foreach ($sueltas as $condicion)
                    <li>{!! \App\Services\FormatoDeTexto::html($condicion->texto) !!}</li>
                @endforeach
            </ul>
        @endif
    </div>
@endif

{{-- La NOTA y las observaciones son de uso interno: sólo salen si se marcan. --}}
@if ($incluyeNota && $consulta->nota)
    <div class="condiciones">
        <div class="tit">Nota</div>
        <div style="font-size:8.2pt; margin-top:3pt">{{ $consulta->nota }}</div>
    </div>
@endif

{{--
    Pedido del cliente (29-10-2026): la hoja cierra con el saludo y el nombre
    de quien cotizo, como una carta.
--}}
<div class="saludo">
    <p>Saludos cordiales,</p>
    @if ($consulta->usuario?->name)
        <p class="firma">{{ $consulta->usuario->name }}</p>
    @endif
</div>

<div class="pie">
    Cotizo: {{ $consulta->usuario?->initials }}
    &nbsp;·&nbsp; Roberto Cordes S.A. &nbsp;·&nbsp; ISO 9001:2015
    @if ($consulta->vence_el)
        &nbsp;·&nbsp; Validez de la oferta: {{ $consulta->validez_dias }} dias (vence el {{ $consulta->vence_el->format('d/m/Y') }})
    @endif
</div>

</body>
</html>
