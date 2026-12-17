<?php

use Illuminate\Foundation\Inspiring;
use App\Services\AprendizajeDePedidos;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// La lectura de pedidos aprende de lo que se corrige a mano: compara lo que propuso con lo guardado.
Artisan::command('ia:aprender {--minutos=30 : cuánto esperar a que la persona guarde}', function (AprendizajeDePedidos $aprendizaje) {
    $r = $aprendizaje->revisar((int) $this->option('minutos'));
    $this->info("Lecturas revisadas: {$r['revisadas']} · líneas comparadas: {$r['lineas']} · corregidas a mano: {$r['corregidas']}");
    foreach ($r['alias'] as $alias) {
        $this->line("Aprendí: {$alias}");
    }
})->purpose('Compara las lecturas de pedidos con lo que se guardó y aprende cómo escriben los clientes materiales, formas y unidades');

Schedule::command('ia:aprender')->hourly()->withoutOverlapping();

