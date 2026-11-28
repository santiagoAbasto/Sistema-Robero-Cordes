<?php

namespace App\Services;

/**
 * Algo que, dado el material tal cual lo escribio el cliente, devuelve el id
 * del catalogo (o null). Lo cumplen las reglas solas (ResolverDeMaterial) y
 * las reglas + IA (ResolverDeMaterialIA).
 */
interface ResuelveMaterial
{
    public function id(?string $texto): ?int;
}
