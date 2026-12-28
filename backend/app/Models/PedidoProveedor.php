<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un pedido de cotización a un proveedor (RFQ).
 *
 * El proveedor es una Empresa con relacion 'Proveedor'. Suele salir de una
 * cotización al cliente (consulta_id), copiándole los renglones para pedirle
 * precio al proveedor por esos materiales.
 */
class PedidoProveedor extends Model
{
    protected $table = 'pedidos_proveedor';

    protected $guarded = [];

    protected $casts = ['fecha' => 'date'];

    /** Los estados, en el orden en que suceden. La pantalla ofrece esta lista. */
    public const ESTADOS = ['Borrador', 'Enviado', 'Respondido', 'Cerrado'];

    /**
     * Le pone el número, si todavía no lo tiene. RFQ-2026-0001, por año.
     *
     * Dos personas creando a la vez pedirían el mismo número; la columna es
     * única, así que el segundo choca y se reintenta con el siguiente.
     */
    public function numerar(): string
    {
        if (filled($this->numero)) {
            return $this->numero;
        }

        $anio = ($this->fecha ?? now())->format('Y');
        $prefijo = "RFQ-{$anio}-";

        for ($intento = 0; $intento < 5; $intento++) {
            $ultimo = static::where('numero', 'like', $prefijo.'%')->orderByDesc('numero')->value('numero');
            $siguiente = $ultimo ? ((int) substr($ultimo, strlen($prefijo))) + 1 : 1;
            $numero = sprintf('%s%04d', $prefijo, $siguiente + $intento);

            try {
                static::whereKey($this->id)->update(['numero' => $numero]);
                $this->numero = $numero;

                return $numero;
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new \RuntimeException('No se pudo asignar el numero del pedido a proveedor.');
    }

    /**
     * En qué medidas se le escribe a este proveedor: las de este pedido si ya
     * se eligieron; si no, las del último pedido que se le mandó; si no, por
     * su país (a Estados Unidos, pulgadas); si no, milímetros.
     */
    public function medidasSugeridas(): string
    {
        if (filled($this->medidas)) {
            return $this->medidas;
        }

        $anterior = static::where('empresa_id', $this->empresa_id)->whereNotNull('medidas')
            ->when($this->id, fn ($q) => $q->whereKeyNot($this->id))
            ->orderByDesc('id')->value('medidas');
        if ($anterior) {
            return $anterior;
        }

        $pais = mb_strtolower((string) $this->proveedor?->pais?->nombre);

        return preg_match('/estados unidos|usa|eeuu|ee\.uu|united states/', $pais) ? 'pulgadas' : 'mm';
    }

    /**
     * El correo que se le propone mandar: asunto y cuerpo, con los renglones en
     * las medidas pedidas. Es una propuesta: en pantalla se edita antes de mandar.
     *
     * @return array{asunto: string, cuerpo: string}
     */
    public function correoPropuesto(string $sistema, ?string $quienManda, string $idioma = 'es'): array
    {
        $renglones = $this->lineas->values()
            ->map(fn ($l, $i) => ($i + 1).'. '.$l->textoParaProveedor($sistema, $idioma))
            ->implode("\n");

        $firma = ($quienManda ? "\n{$quienManda}" : '')."\nRoberto Cordes S.A.";
        $observaciones = $this->observaciones ? trim($this->observaciones)."\n\n" : '';

        // Al exterior se le escribe en inglés (Roberto, 28-12-2026). Las observaciones van como se escribieron.
        if ($idioma === 'en') {
            $nota = $sistema === 'pulgadas' ? "Sizes are in inches and feet; millimeters in brackets.\n\n" : '';

            return [
                'asunto' => "Request for quotation {$this->numero} - Roberto Cordes S.A.",
                'cuerpo' => "Hello, could you please quote the following materials?\n\n{$renglones}\n\n{$nota}{$observaciones}"
                    ."Please let us know the unit price, currency, delivery time for each item, and offer validity.\n"
                    ."Please also tell us if a mill test certificate is included and how the material is packed.\n"
                    ."Reference: {$this->numero}.\n\n"
                    .'Best regards,'.$firma,
            ];
        }

        $nota = $sistema === 'pulgadas' ? "Las medidas van en pulgadas y pies; entre paréntesis, en milímetros.\n\n" : '';

        return [
            'asunto' => "Pedido de cotización {$this->numero} - Roberto Cordes S.A.",
            'cuerpo' => "Hola, ¿nos podrían cotizar los siguientes materiales?\n\n{$renglones}\n\n{$nota}{$observaciones}"
                ."Por favor, indíquennos precio unitario, moneda, plazo de entrega de cada ítem y validez de la oferta.\n"
                ."Aclárennos también si incluye certificado de calidad y cómo viene embalado.\n"
                ."Referencia: {$this->numero}.\n\n"
                .'Saludos,'.$firma,
        ];
    }

    /** En qué idioma se le escribe: castellano a los de habla hispana (o sin país cargado); al resto, inglés. */
    public function idiomaSugerido(): string
    {
        $pais = mb_strtolower(\Illuminate\Support\Str::ascii((string) $this->proveedor?->pais?->nombre));

        return $pais === '' || preg_match('/argentina|bolivia|chile|uruguay|paraguay|peru|colombia|mexico|espana|venezuela|ecuador/', $pais)
            ? 'es' : 'en';
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function consulta(): BelongsTo
    {
        return $this->belongsTo(Consulta::class);
    }

    public function contacto(): BelongsTo
    {
        return $this->belongsTo(Contacto::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(PedidoProveedorLinea::class)->orderBy('orden');
    }
}
