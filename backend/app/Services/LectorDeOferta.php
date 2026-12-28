<?php

namespace App\Services;

use App\Models\Moneda;
use App\Models\PedidoProveedor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Lee la respuesta de un proveedor (el texto de su mail) y propone los precios
 * de la oferta, renglón por renglón del pedido.
 *
 * Como con el pedido del cliente: la IA prepara, la persona confirma. Devuelve
 * una propuesta que se revisa en pantalla antes de guardar; no guarda nada.
 *
 * Un precio que no está escrito en el texto se descarta: la IA no puede
 * inventar un número. Se compara por las cifras de la parte entera, así
 * aguanta "1.105,00", "1105" o "US$ 1,105.00".
 */
class LectorDeOferta
{
    /** Lo que se puede mandar como respuesta del proveedor, además del texto pegado. */
    public const IMAGENES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public const ARCHIVOS = [...self::IMAGENES, 'pdf', 'xlsx', 'csv', 'txt'];

    /**
     * Lee el texto pegado y/o el archivo con que contestó el proveedor: una
     * foto o captura, un PDF o un Excel.
     *
     * @return array{moneda_id: ?int, validez_dias: ?int, plazo_entrega: ?string,
     *               lineas: list<array{pedido_proveedor_linea_id: int, precio_unitario: float}>,
     *               descartados: int, aviso: ?string}
     */
    public function leer(PedidoProveedor $pedido, ?string $texto, ?UploadedFile $archivo = null): array
    {
        $vacio = ['moneda_id' => null, 'validez_dias' => null, 'plazo_entrega' => null, 'lineas' => [], 'descartados' => 0, 'aviso' => null];

        if (blank(config('services.openai.key'))) {
            return [...$vacio, 'aviso' => 'La lectura con IA no está configurada: cargá los precios a mano.'];
        }

        $lineas = $pedido->lineas()->with(['material', 'forma', 'unidad'])->get()->values();
        $texto = trim((string) $texto);
        $ext = $archivo ? mb_strtolower($archivo->getClientOriginalExtension()) : null;

        // Un Excel o un CSV se pasan a texto: así se puede comprobar cada precio contra lo escrito.
        if ($ext === 'xlsx') {
            $filas = app(PlanillaXlsx::class)->leer($archivo->getRealPath());
            $texto = trim($texto."\n\n".collect($filas)->map(fn ($f) => implode(' | ', $f))->implode("\n"));
        } elseif (in_array($ext, ['csv', 'txt'], true)) {
            $texto = trim($texto."\n\n".mb_substr((string) file_get_contents($archivo->getRealPath()), 0, 20000));
        }

        // Foto o PDF: la IA lee el archivo. Ahí no hay texto contra qué comprobar los precios.
        $esImagen = in_array($ext, self::IMAGENES, true);
        $esPdf = $ext === 'pdf';
        $pedidoTexto = $texto !== '' ? $texto : 'La respuesta del proveedor está en el archivo adjunto.';

        try {
            $respuesta = match (true) {
                $esPdf => $this->conPdf($this->instrucciones($pedido, $lineas), $pedidoTexto, $archivo),
                $esImagen => $this->pedir($this->instrucciones($pedido, $lineas), [
                    ['type' => 'text', 'text' => $pedidoTexto],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$archivo->getMimeType().';base64,'.base64_encode((string) file_get_contents($archivo->getRealPath()))]],
                ]),
                default => $this->pedir($this->instrucciones($pedido, $lineas), $texto),
            };

            if ($respuesta['fallo'] !== null) {
                Log::warning('La IA respondio '.$respuesta['fallo'].' al leer una oferta de proveedor');

                // Quien carga la oferta no puede hacer nada con un número de error, pero sí con "hay que cargar crédito".
                $motivo = match (true) {
                    in_array($respuesta['fallo'], [401, 403]) => 'La credencial de la IA no sirve o venció',
                    $respuesta['fallo'] === 429 => 'La cuenta de la IA no tiene crédito o llegó al límite de consultas',
                    $respuesta['fallo'] === 415 => 'Para leer un PDF hace falta la IA de Anthropic: copiá el texto del PDF y pegalo',
                    default => 'La IA no pudo leer la respuesta ahora',
                };

                return [...$vacio, 'aviso' => "{$motivo}: cargá los precios a mano."];
            }

            $datos = JsonDeLaIA::decodificar($respuesta['contenido']);
        } catch (\Throwable $e) {
            Log::warning('No se pudo leer la oferta con IA: '.$e->getMessage());

            return [...$vacio, 'aviso' => 'La IA no pudo leer la respuesta ahora: cargá los precios a mano.'];
        }

        if (! is_array($datos)) {
            return [...$vacio, 'aviso' => 'La IA no encontró precios en esa respuesta.'];
        }

        $verificable = ! $esImagen && ! $esPdf;
        $cifras = preg_replace('/\D/', '', $texto) ?? '';
        $estaEscrito = fn (float $n) => ! $verificable || str_contains($cifras, (string) (int) floor($n));

        $propuestas = [];
        $descartados = 0;

        foreach ((array) ($datos['lineas'] ?? []) as $cruda) {
            $i = (int) ($cruda['renglon'] ?? 0) - 1;
            $linea = $lineas[$i] ?? null;
            if (! $linea) {
                continue;
            }

            $precio = $this->numero($cruda['precio_unitario'] ?? null);
            $importe = $this->numero($cruda['importe'] ?? null);

            // Si sólo dio el total del renglón, el unitario sale de la cantidad pedida.
            if ($precio === null && $importe !== null && $estaEscrito($importe) && (float) $linea->cantidad > 0) {
                $precio = round($importe / (float) $linea->cantidad, 4);
            } elseif ($precio !== null && ! $estaEscrito($precio)) {
                $descartados++;
                $precio = null;
            }

            $plazoItem = is_string($cruda['plazo'] ?? null) && filled(trim($cruda['plazo'])) ? mb_substr(trim($cruda['plazo']), 0, 60) : null;

            if ($precio !== null && $precio >= 0) {
                $propuestas[] = ['pedido_proveedor_linea_id' => $linea->id, 'precio_unitario' => $precio, 'plazo' => $plazoItem];
            }
        }

        $validez = $this->numero($datos['validez_dias'] ?? null);
        $plazo = is_string($datos['plazo_entrega'] ?? null) ? trim($datos['plazo_entrega']) : null;

        return [
            'moneda_id' => $this->moneda($datos['moneda'] ?? null),
            'validez_dias' => $validez !== null ? (int) $validez : null,
            'plazo_entrega' => filled($plazo) ? mb_substr($plazo, 0, 120) : null,
            'lineas' => $propuestas,
            'descartados' => $descartados,
            'aviso' => match (true) {
                $propuestas === [] => 'La IA no encontró precios en esa respuesta.',
                ! $verificable => 'Leí los precios de '.($esPdf ? 'un PDF' : 'una imagen').': revisalos uno por uno contra el archivo antes de guardar.',
                default => null,
            },
        ];
    }

    /**
     * Pregunta por la API compatible con OpenAI (la de siempre: texto o imagen).
     *
     * @return array{contenido: ?string, fallo: ?int}
     */
    private function pedir(string $sistema, string|array $usuario): array
    {
        $respuesta = Http::withToken(config('services.openai.key'))
            ->timeout(config('services.openai.timeout', 30))
            ->post(rtrim(config('services.openai.url'), '/').'/chat/completions', [
                'model' => config('services.openai.model'),
                'messages' => [
                    ['role' => 'system', 'content' => $sistema],
                    ['role' => 'user', 'content' => $usuario],
                ],
            ]);

        return $respuesta->failed()
            ? ['contenido' => null, 'fallo' => $respuesta->status()]
            : ['contenido' => data_get($respuesta->json(), 'choices.0.message.content'), 'fallo' => null];
    }

    /**
     * Un PDF: la API compatible con OpenAI no acepta documentos, así que va por la
     * API propia de Anthropic (la misma credencial). Con otra IA no se puede.
     *
     * @return array{contenido: ?string, fallo: ?int}
     */
    private function conPdf(string $sistema, string $texto, UploadedFile $archivo): array
    {
        $url = rtrim(config('services.openai.url'), '/');
        if (! str_contains($url, 'anthropic.com')) {
            return ['contenido' => null, 'fallo' => 415];
        }

        $respuesta = Http::withHeaders(['x-api-key' => config('services.openai.key'), 'anthropic-version' => '2023-06-01'])
            ->timeout(max(60, (int) config('services.openai.timeout', 30)))
            ->post($url.'/messages', [
                'model' => config('services.openai.model'),
                'max_tokens' => 4000,
                'system' => $sistema,
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($archivo->getRealPath()))]],
                    ['type' => 'text', 'text' => $texto],
                ]]],
            ]);

        return $respuesta->failed()
            ? ['contenido' => null, 'fallo' => $respuesta->status()]
            : ['contenido' => collect($respuesta->json('content'))->firstWhere('type', 'text')['text'] ?? null, 'fallo' => null];
    }

    private function instrucciones(PedidoProveedor $pedido, $lineas): string
    {
        // Los renglones numerados, en milímetros y en las medidas en que se le escribió.
        $sistema = $pedido->medidas ?: 'mm';
        $renglones = $lineas->map(fn ($l, $i) => ($i + 1).'. '.$l->textoParaProveedor($sistema))->implode("\n");
        // El correo tal cual salió (pudo editarse): el proveedor contesta sobre eso.
        $correo = filled($pedido->correo_cuerpo) ? "El correo que le mandamos fue este:\n---\n{$pedido->correo_cuerpo}\n---\n\n" : '';

        return "Le pedimos precio a un proveedor por estos renglones:\n{$renglones}\n\n{$correo}"
            .'Te paso su respuesta. Devolve SOLO un JSON con estas claves: '
            .'moneda ("dolares", "pesos", "euros" o null), validez_dias (numero de dias o null), '
            .'plazo_entrega (texto corto tal como lo escribe, o null), '
            .'lineas: lista de {renglon, precio_unitario, importe, plazo}. plazo es el plazo de entrega de ese renglon si el proveedor lo da aparte (texto corto tal como lo escribe, o null). renglon es el numero de la lista de arriba (emparejalo por material y medida aunque el proveedor escriba en pulgadas, en otro orden o con otras palabras). '
            .'precio_unitario es el precio por unidad tal como esta escrito; si para ese renglon solo figura el total, '
            .'pone precio_unitario null y el total en importe. '
            .'Si un renglon no tiene precio, no lo pongas. Los precios van como numero JSON, sin separador de miles '
            .'y con punto decimal (U$S 1.180,50 es 1180.5; 2.090 es 2090), sin calcular nada. '
            .'No inventes ni completes nada.';
    }

    /** La moneda del catálogo que corresponde: la de por defecto de esa base, si hay varias. */
    private function moneda(mixed $nombre): ?int
    {
        $base = match (mb_strtolower(trim((string) $nombre))) {
            'dolares', 'dólares', 'usd', 'u$s', 'us$' => 'Dolar',
            'euros', 'eur', '€' => 'Euro',
            'pesos', 'ars', '$' => 'Peso argentino',
            default => null,
        };

        return $base
            ? Moneda::where('moneda_base', $base)->where('activo', true)->orderByDesc('por_defecto')->orderBy('id')->value('id')
            : null;
    }

    /** "1.105,50", "1.180", "1105.5" o 1105.5 → número ("1.180" es 1180). Lo que no es número, null. */
    private function numero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        if (! is_string($valor)) {
            return null;
        }

        $t = preg_replace('/[^\d,.\-]/', '', $valor) ?? '';
        if (str_contains($t, ',') && str_contains($t, '.')) {
            // El separador que va último es el decimal.
            $t = strrpos($t, ',') > strrpos($t, '.')
                ? str_replace(['.', ','], ['', '.'], $t)
                : str_replace(',', '', $t);
        } elseif (preg_match('/^-?[1-9]\d{0,2}([.,]\d{3})+$/', $t)) {
            // Un solo tipo de separador cada 3 cifras es de miles, como se escribe acá: "1.180" son mil ciento ochenta.
            $t = str_replace(['.', ','], '', $t);
        } else {
            $t = str_replace(',', '.', $t);
        }

        return is_numeric($t) ? (float) $t : null;
    }
}
