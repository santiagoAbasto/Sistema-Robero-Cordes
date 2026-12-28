<?php

use Illuminate\Foundation\Inspiring;
use App\Services\AprendizajeDePedidos;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// La lectura de pedidos aprende de lo que se corrige a mano: compara lo que propuso con lo guardado.
Artisan::command('ia:aprender {--minutos=30 : cuánto esperar a que la persona guarde} {--repasar : vuelve a comparar las lecturas de 90 días y dice por qué no se emparejó cada una}', function (AprendizajeDePedidos $aprendizaje) {
    if ($this->option('repasar')) {
        $this->line('Lecturas que se vuelven a comparar: '.$aprendizaje->repasar().'.');
    }
    $r = $aprendizaje->revisar((int) $this->option('minutos'));
    $this->info("Lecturas revisadas: {$r['revisadas']} · líneas comparadas: {$r['lineas']} · corregidas a mano: {$r['corregidas']}");
    foreach ($r['alias'] as $alias) {
        $this->line("Aprendí: {$alias}");
    }

    if ($this->option('repasar')) {
        foreach ($aprendizaje->sinEmparejar() as $d) {
            $this->line("Sin emparejar: {$d['fecha']} · ".($d['quien'] ?? '?').' · '.($d['lineas'] === 1 ? '1 línea' : "{$d['lineas']} líneas")." · «{$d['pedido']}» · "
                .($d['cotizaciones'] ? 'guardado en '.implode('; ', $d['cotizaciones']) : 'ninguna cotización guardó este pedido'));
        }
    }

    // Cada lectura nueva ya revisa lo pendiente: un 0 arriba es lo normal. Esto es lo acumulado.
    $i = $aprendizaje->informe();
    $this->line("Últimos {$i['dias']} días: {$i['lecturas']} lecturas revisadas, {$i['guardadas']} guardadas como cotización, "
        ."{$i['lineas']} líneas comparadas ({$i['lineas_bien']} bien de entrada), {$i['pendientes']} esperando a que se guarden.");
    $this->line('Corregido a mano, por campo: '.collect($i['por_campo'])->map(fn ($c) => "{$c['campo']} {$c['corregidas']}")->implode(' · ').'.');
    $lista = $i['aprendidos']->map(fn ($a) => "{$a['alias']} = {$a['es']}".($a['activo'] ? '' : ' (no se usa)'))->implode(', ');
    $this->line('Aprendido: '.($lista ?: 'nada todavía').'. El detalle está en Configuración › Lectura con IA.');
})->purpose('Compara las lecturas de pedidos con lo que se guardó y aprende cómo escriben los clientes materiales, formas y unidades');

Schedule::command('ia:aprender')->hourly()->withoutOverlapping();

