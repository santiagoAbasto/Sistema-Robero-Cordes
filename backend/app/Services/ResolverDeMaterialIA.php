<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Resuelve el material cuando el cliente lo nombro con una norma o un codigo
 * que hay que SABER: "Acero ASTM A276 420" es AISI 420; "UNS N08020" es Alloy
 * 20; "F6a" es AISI 410. Las reglas solas (ResolverDeMaterial) no pueden: no
 * hay parecido de letras entre "N08020" y "Alloy 20".
 *
 * Primero prueba las reglas (gratis e instantaneo). Si no, le pide a la IA que
 * traduzca la designacion a sus nombres COMUNES, y vuelve a mapear cada nombre
 * con las reglas. La IA solo traduce; quien elige el id del catalogo siguen
 * siendo las reglas, asi la IA no puede inventar un material que no existe.
 *
 * El resultado se cachea por texto: cada designacion rara le cuesta a la IA una
 * sola consulta, despues es gratis (y tambien se cachea "no se pudo", mas
 * corto, para no repreguntar en cada busqueda).
 */
class ResolverDeMaterialIA implements ResuelveMaterial
{
    public function __construct(private ResolverDeMaterial $reglas) {}

    public function id(?string $texto): ?int
    {
        $directo = $this->reglas->id($texto);

        if ($directo !== null || blank($texto) || ! $this->configurada()) {
            return $directo;
        }

        $clave = 'antec_mat_ia:'.md5(mb_strtolower(trim((string) $texto)));
        $guardado = Cache::get($clave);
        if ($guardado !== null) {
            return $guardado === 0 ? null : (int) $guardado;
        }

        $id = $this->porIA((string) $texto);
        // 0 = "no se pudo", cacheado mas corto por si se agrega el material despues.
        Cache::put($clave, $id ?? 0, now()->addDays($id !== null ? 90 : 7));

        return $id;
    }

    private function porIA(string $texto): ?int
    {
        foreach ($this->nombresEquivalentes($texto) as $nombre) {
            $id = $this->reglas->id($nombre);
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Las designaciones conocidas del mismo material, de la mas comun a la
     * menos, segun la IA. Solo nombres; el id lo eligen las reglas.
     *
     * @return list<string>
     */
    private function nombresEquivalentes(string $texto): array
    {
        try {
            $r = Http::withToken(config('services.openai.key'))
                ->timeout(config('services.openai.timeout', 30))
                ->post(rtrim((string) config('services.openai.url'), '/').'/chat/completions', [
                    'model' => config('services.openai.model'),
                    'temperature' => 0,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' =>
                            'Sos experto en materiales metalicos. Te paso como un cliente nombro un material en un pedido de '
                            .'metales. Devolve un JSON {"nombres": [...]} con hasta 4 designaciones EQUIVALENTES y conocidas de '
                            .'ESE mismo material, de la mas comun a la menos: la norma AISI/SAE, el nombre comercial de la '
                            .'aleacion y el grado suelto. Resolve los codigos de norma a su nombre comun. '
                            .'Ejemplos: "Acero ASTM A276 420" -> {"nombres":["AISI 420","420"]}; '
                            .'"UNS N08020" -> {"nombres":["Alloy 20","Carpenter 20"]}; '
                            .'"inox 304" -> {"nombres":["AISI 304","304"]}; "F6a" -> {"nombres":["AISI 410","410"]}. '
                            .'Si no sabes de que material se trata, devolve {"nombres":[]}. No inventes.'],
                        ['role' => 'user', 'content' => $texto],
                    ],
                ]);

            if ($r->failed()) {
                Log::warning('IA material respondio '.$r->status());

                return [];
            }

            $datos = json_decode((string) data_get($r->json(), 'choices.0.message.content'), true);
            $nombres = is_array($datos['nombres'] ?? null) ? $datos['nombres'] : [];

            return array_values(array_filter(array_map(
                fn ($n) => is_string($n) ? trim($n) : '',
                $nombres,
            )));
        } catch (\Throwable $e) {
            Log::warning('No se pudo resolver el material con IA: '.$e->getMessage());

            return [];
        }
    }

    private function configurada(): bool
    {
        return filled(config('services.openai.key'));
    }
}
