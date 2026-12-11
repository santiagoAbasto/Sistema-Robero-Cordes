<?php

namespace App\Services;

/**
 * Decodifica el JSON que devuelve la IA, aguantando lo que suele agregar.
 *
 * Se usa en vez de json_decode directo porque el sistema ya no manda el
 * response_format: json_object de OpenAI: el endpoint compatible de Anthropic
 * (Claude) lo rechaza con 400. Sin ese parametro la IA igual devuelve el JSON
 * que pide el prompt, pero a veces lo envuelve en un bloque ```json ... ``` o
 * le pone una frase alrededor. Esto lo saca y decodifica igual.
 */
class JsonDeLaIA
{
    /** @return array<mixed>|null el JSON como array, o null si no se pudo leer */
    public static function decodificar(?string $contenido): ?array
    {
        $t = trim((string) $contenido);

        if ($t === '') {
            return null;
        }

        // Saca un cerco ```json ... ``` o ``` ... ``` si lo trae.
        if (preg_match('/```(?:json)?\s*(.+?)\s*```/is', $t, $m)) {
            $t = trim($m[1]);
        }

        $datos = json_decode($t, true);
        if (is_array($datos)) {
            return $datos;
        }

        // Ultimo intento: desde el primer { o [ hasta el ultimo } o ].
        if (preg_match('/[\{\[].*[\}\]]/s', $t, $m)) {
            $datos = json_decode($m[0], true);
            if (is_array($datos)) {
                return $datos;
            }
        }

        return null;
    }
}
