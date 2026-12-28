<?php

namespace App\Http\Controllers;

use App\Services\BuscadorDeAntecedentes;
use App\Services\ResolverDeMaterialIA;
use Illuminate\Http\Request;

/**
 * Antecedentes: "¿esto ya lo cotizamos?".
 *
 * Recibe el pedido YA LEIDO (las lineas que devolvio /consultas/interpretar) y
 * contesta con las cotizaciones mas parecidas del historial, de cualquier
 * cliente, para usar una como base. La lectura del texto y la clonacion viven
 * en sus rutas de siempre (interpretar y /consultas/{id}/copiar); aca va solo
 * el motor de parecido.
 */
class AntecedenteController extends Controller
{
    public function buscar(Request $request, ResolverDeMaterialIA $resolver)
    {
        $datos = $request->validate([
            'lineas' => ['required', 'array', 'min:1'],
            'lineas.*.material_id' => ['nullable', 'integer'],
            // El material tal cual lo escribio el cliente, cuando el lector no lo
            // reconocio: el motor lo resuelve contra el catalogo para buscar igual.
            'lineas.*.pedido_material' => ['nullable', 'string', 'max:120'],
            'lineas.*.forma_id' => ['nullable', 'integer'],
            // El renglón del cliente: puede nombrar una forma más precisa que la leída.
            'lineas.*.descripcion' => ['nullable', 'string', 'max:2000'],
            'lineas.*.diametro_mm' => ['nullable', 'numeric'],
            'lineas.*.espesor_mm' => ['nullable', 'numeric'],
            'lineas.*.ancho_mm' => ['nullable', 'numeric'],
            'lineas.*.largo_mm' => ['nullable', 'numeric'],
            // La tolerancia es un boton de la pantalla: mas chica, mas exacta.
            'tolerancia' => ['nullable', 'numeric', 'min:0.01', 'max:0.5'],
            'excluir_consulta' => ['nullable', 'integer'],
        ], [
            'lineas.required' => 'No hay ningun renglon para buscar antecedentes.',
        ]);

        $motor = new BuscadorDeAntecedentes((float) ($datos['tolerancia'] ?? 0.05), 5, $resolver);

        $resultado = $motor->buscar($datos['lineas'], $datos['excluir_consulta'] ?? null);

        return response()->json($resultado + [
            'mensaje' => $this->mensaje($resultado),
        ]);
    }

    private function mensaje(array $r): string
    {
        if ($r['total'] === 0) {
            return 'No encontramos ninguna cotizacion parecida en el historial.';
        }

        $n = count($r['antecedentes']);

        return $r['total'] > $n
            ? "Encontramos {$r['total']} cotizaciones parecidas; mostramos las {$n} mejores."
            : ($n === 1 ? 'Encontramos 1 cotizacion parecida.' : "Encontramos {$n} cotizaciones parecidas.");
    }
}
