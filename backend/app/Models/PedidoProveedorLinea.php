<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un renglón del pedido a proveedor: qué material y medida se le pide cotizar.
 * Los precios de la respuesta viven en la oferta, que es la rebanada siguiente.
 */
class PedidoProveedorLinea extends Model
{
    protected $table = 'pedido_proveedor_lineas';

    protected $guarded = [];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'diametro_mm' => 'decimal:2',
        'espesor_mm' => 'decimal:2',
        'ancho_mm' => 'decimal:2',
        'largo_mm' => 'decimal:2',
    ];

    /**
     * Las medidas como se le escriben al proveedor: en milímetros
     * ("Ø50 × 1.000 mm", o espesor × ancho × largo "3 × 1.000 × 2.000 mm"), o en
     * pulgadas y pies para Estados Unidos ("Ø2" × 3,3 ft (Ø50 × 1.000 mm)").
     */
    public function medidas(string $sistema = 'mm'): string
    {
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
        $mm = [];
        $pulg = [];
        if ($this->diametro_mm > 0) {
            $mm[] = 'Ø'.$num($this->diametro_mm);
            $pulg[] = 'Ø'.self::pulgadas((float) $this->diametro_mm);
        }
        // Como se escribe en el rubro y lo lee el proveedor: espesor × ancho × largo.
        foreach (['espesor_mm', 'ancho_mm', 'largo_mm'] as $campo) {
            if ($this->{$campo} > 0) {
                $mm[] = $num($this->{$campo});
                // Un largo de un metro o más se pide en pies ("tramos de 20 ft").
                $pulg[] = $campo === 'largo_mm' && $this->{$campo} >= 1000
                    ? $num(round($this->{$campo} / 304.8, 1)).' ft'
                    : self::pulgadas((float) $this->{$campo});
            }
        }

        if (! $mm) {
            return '';
        }

        $enMm = implode(' × ', $mm).' mm';

        // Entre paréntesis, los milímetros: el proveedor ve de dónde sale y nadie redondea a ciegas.
        return $sistema === 'pulgadas' ? implode(' × ', $pulg)." ({$enMm})" : $enMm;
    }

    /**
     * Milímetros a la medida comercial en pulgadas, en fracciones: al 1/16 por
     * debajo de una pulgada y al 1/8 de ahí para arriba. 50 mm → 2", 35 mm → 1 3/8".
     */
    public static function pulgadas(float $mm): string
    {
        $pulgadas = $mm / 25.4;
        $paso = $pulgadas < 1 ? 16 : 8;
        $partes = (int) round($pulgadas * $paso);
        if ($partes === 0) {
            $partes = 1; // una medida chica no se pide como 0"
        }
        $entera = intdiv($partes, $paso);
        $resto = $partes % $paso;
        $divisor = $paso;
        while ($resto > 0 && $resto % 2 === 0) {
            $resto /= 2;
            $divisor /= 2;
        }
        $fraccion = $resto > 0 ? "{$resto}/{$divisor}" : '';

        return trim(($entera > 0 ? $entera : '').($entera > 0 && $fraccion ? ' ' : '').$fraccion).'"';
    }

    /**
     * El renglón como se le escribe al proveedor: "2 UN - HASTELLOY C-276 BARRA Ø25 × 3000".
     *
     * Los renglones viejos traen todo en la descripción ("2 UN HASTELLOY ... 63.5 X 22 MM")
     * y no tienen medidas cargadas: ahí va la descripción sola, para no repetirlo.
     */
    public function textoParaProveedor(string $sistema = 'mm'): string
    {
        $cantidad = $this->cantidad !== null
            ? trim(rtrim(rtrim(number_format((float) $this->cantidad, 2, ',', '.'), '0'), ',').' '.($this->unidad?->codigo ?? ''))
            : '';

        // Sin material del catálogo, o sin medidas cargadas, lo que dice es la descripción.
        if ((! $this->material || ! $this->medidas()) && filled($this->descripcion)) {
            $texto = trim($this->descripcion);

            return preg_match('/^\d/', $texto) || $cantidad === '' ? $texto : "{$cantidad} - {$texto}";
        }

        $que = trim(implode(' ', array_filter([$this->material?->nombre, $this->forma?->nombre, $this->medidas($sistema)])))
            ?: (string) $this->descripcion;

        return $cantidad === '' ? $que : "{$cantidad} - {$que}";
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(PedidoProveedor::class, 'pedido_proveedor_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function forma(): BelongsTo
    {
        return $this->belongsTo(Forma::class);
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(Unidad::class, 'unidad_id');
    }
}
