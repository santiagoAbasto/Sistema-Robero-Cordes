<?php

namespace Tests\Unit;

use App\Services\JsonDeLaIA;
use PHPUnit\Framework\TestCase;

/**
 * El JSON de la IA, sin el response_format de OpenAI, a veces viene adornado.
 * Esto aguanta esos adornos; es lo que reemplaza al json_decode directo.
 */
class JsonDeLaIATest extends TestCase
{
    public function test_json_limpio(): void
    {
        $this->assertSame(
            ['nombre' => 'Juan Perez', 'mail' => 'contacto@ejemplo.test', 'telefono' => '1100000000'],
            JsonDeLaIA::decodificar('{"nombre": "Juan Perez", "mail": "contacto@ejemplo.test", "telefono": "1100000000"}'),
        );
    }

    public function test_un_arreglo_tambien(): void
    {
        $this->assertSame(['AISI 420', '420'], JsonDeLaIA::decodificar('["AISI 420", "420"]'));
    }

    public function test_cerco_de_markdown(): void
    {
        $this->assertSame(['a' => 1], JsonDeLaIA::decodificar("```json\n{\"a\": 1}\n```"));
        $this->assertSame(['a' => 1], JsonDeLaIA::decodificar("```\n{\"a\": 1}\n```"));
    }

    public function test_texto_alrededor(): void
    {
        $this->assertSame(['lineas' => []], JsonDeLaIA::decodificar('Aca tenes el resultado: {"lineas": []}. Saludos.'));
    }

    public function test_lo_que_no_es_json(): void
    {
        $this->assertNull(JsonDeLaIA::decodificar('No encontre ningun dato'));
        $this->assertNull(JsonDeLaIA::decodificar(''));
        $this->assertNull(JsonDeLaIA::decodificar(null));
    }
}
