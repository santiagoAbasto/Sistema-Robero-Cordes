<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un archivo que mandó el cliente: su pedido o su orden de compra (PDF, Word, Excel...). */
class ConsultaArchivo extends Model
{
    protected $table = 'consulta_archivos';

    protected $guarded = [];

    public function consulta(): BelongsTo
    {
        return $this->belongsTo(Consulta::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
