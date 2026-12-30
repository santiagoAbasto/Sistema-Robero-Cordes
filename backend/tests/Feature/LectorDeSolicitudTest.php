<?php

namespace Tests\Feature;

use App\Models\CanoEstandar;
use App\Models\Forma;
use App\Models\Material;
use App\Models\MaterialAlias;
use App\Services\LectorDeSolicitud;
use Database\Seeders\CalculadoraSeeder;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Leer el pedido del cliente sin IA.
 *
 * Es el camino que corre siempre: con credencial de IA se usa igual como
 * respaldo, y sin credencial es el unico. Lo que se arma es una propuesta que
 * la persona revisa, pero una propuesta vacia no ahorra nada y una propuesta
 * con el material equivocado hace perder mas tiempo que no proponer nada.
 */
class LectorDeSolicitudTest extends TestCase
{
    use RefreshDatabase;

    private LectorDeSolicitud $lector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        // Es el que carga los campos de cada forma: sin eso no hay orden de
        // medidas que leer.
        $this->seed(CalculadoraSeeder::class);
        $this->lector = new LectorDeSolicitud();
    }

    /** @return array<string, mixed>|null */
    private function leer(string $renglon): ?array
    {
        return $this->lector->interpretar("Hola, necesito cotizar:\n".$renglon)['lineas'][0] ?? null;
    }

    /**
     * Las formas salen del catalogo, no de una lista de ocho escrita a mano.
     *
     * Antes se reconocian barra, caño, chapa, planchuela, tubo y las tres
     * barras con perfil. Un disco, un anillo, un alambre o un perfil entraban
     * sin forma — y sin forma no hay donde poner las medidas, con lo cual no
     * hay peso y no hay precio.
     */
    /** Las caracteristicas que ya trae el renglon se leen solas. */
    public function test_lee_costura_proceso_y_norma(): void
    {
        $this->assertSame('SIN COSTURA', $this->leer('10 caños s/c 1" sch 40 x 6000mm')['caracteristicas']);
        $this->assertSame('CON COSTURA', $this->leer('5 caños c/c 2" x 3000mm')['caracteristicas']);
        $this->assertSame('ESTIRADA EN FRIO', $this->leer('3 barras estiradas en frio 20mm x 1000')['caracteristicas']);
        $this->assertSame('SIN COSTURA · ASTM B348', $this->leer('4 caños titanio s/c bajo ASTM B348 dia 25mm x 2000')['caracteristicas']);
        $this->assertNull($this->leer('2 barras redondas 30mm x 1000')['caracteristicas']);
    }

    /**
     * El material que el cliente dice una sola vez baja a cada item.
     *
     * "La ia no trae el material": el cliente escribe "En ALLOY 20:" arriba de
     * una lista, o "aisi 420" en su propio renglon, y cada item se queda sin
     * material. Ahora baja: del catalogo cuando esta, o como "lo que pidio"
     * cuando no —AISI 420 no es ninguno de los 420 cargados, lo elige una
     * persona—. La cantidad dicha en su renglon tambien se engancha.
     */
    public function test_el_material_dicho_una_vez_baja_a_los_items(): void
    {
        Material::create(['nombre' => 'ALLOY 20', 'activo' => true]);

        $alloy = $this->lector->interpretar(
            "En ALLOY 20 - UNS N08020:\nCaño 2\" x 1500 mm - Cant.: 1\nBrida 2\" - Cant.: 2"
        )['lineas'];

        $this->assertCount(2, $alloy);
        $this->assertSame('ALLOY 20', $alloy[0]['material']);
        $this->assertSame('ALLOY 20', $alloy[1]['material']);
        $this->assertEqualsWithDelta(1.0, $alloy[0]['cantidad'], 0.001);
        $this->assertEqualsWithDelta(2.0, $alloy[1]['cantidad'], 0.001);

        // Dicho despues del item y fuera del catalogo: queda como lo que pidio.
        $barra = $this->lector->interpretar(
            "Cantidad: 6\nbarra cuadrada 12 x 1000mm\naisi 420"
        )['lineas'][0];

        $this->assertSame('BARRA CUADRADA', $barra['forma']);
        $this->assertEqualsWithDelta(6.0, $barra['cantidad'], 0.001);
        $this->assertFalse($barra['igual_a_lo_pedido']);
        $this->assertSame('AISI 420', $barra['pedido_material']);
    }

    /**
     * Largos aleatorios (lista del cliente, 14-10-2026): "interpretacion mal".
     *
     * "Largos aleatorios", "random" y "L/A" se perdian, y "de 3 a 6 metros"
     * no era nada. Aleatorio queda como caracteristica, que sale impresa; el
     * rango va a largo minimo y maximo, y la linea calcula con el promedio.
     */
    public function test_largos_aleatorios_y_rangos_de_largo(): void
    {
        foreach (['10 barras Ø 25 mm largos aleatorios', '2 barras Ø 40 x L/A', 'barra Ø 30 x largos random'] as $renglon) {
            $this->assertSame('LARGOS ALEATORIOS', $this->leer($renglon)['caracteristicas'], $renglon);
        }

        $rango = $this->leer('6 barras hexagonales 19 mm en largos de 3 a 6 metros');
        $this->assertEquals([3000, 6000], [$rango['largo_min_mm'], $rango['largo_max_mm']]);
        $this->assertNull($rango['largo_mm']);

        // El primer numero del rango no es el largo: antes entraba 2,80 mm.
        $barra = $this->leer('barra redonda Ø 50 largo 2,80 - 3,20 m');
        $this->assertEquals([2800, 3200], [$barra['largo_min_mm'], $barra['largo_max_mm']]);
        $this->assertEquals(50, $barra['diametro_mm']);

        // Un largo fijo sigue siendo uno, y un rango en mm sin LARGO puede ser un espesor.
        $this->assertEquals(3000, $this->leer('3 barras Ø 20 x 3000 mm')['largo_mm']);
        $this->assertNull($this->leer('chapa de 2 a 3 mm de espesor 1000 x 2000')['largo_min_mm']);
    }

    /**
     * Con las formas del sistema anterior prendidas hay unas 250, y varias son
     * palabras de todos los dias. La forma se busca en palabras enteras, gana
     * la que tiene medidas cargadas y el plural vale en cada palabra.
     */
    public function test_con_todas_las_formas_prendidas_no_ve_formas_en_cualquier_palabra(): void
    {
        foreach (['JUNTA', 'JUNTA ESPIRALADA', 'PLANO', 'MONEDAS', 'REDONDA', 'RECTA', 'CUPLA', '1/2 CUPLA'] as $nombre) {
            Forma::create(['nombre' => $nombre, 'clave' => Forma::claveDesde($nombre), 'activo' => true]);
        }

        $forma = fn (string $renglon) => $this->leer($renglon)['forma'] ?? null;

        // Adentro de otra palabra no es nada.
        $this->assertSame('CAÑO', $forma('Te mando la planilla adjunta: 10 caños 2" sch 40 x 6000 mm'));
        $this->assertSame('CHAPA', $forma('3 chapas 2 x 1000 x 2000, entrega directa, precio en otras monedas'));
        // La que tiene medidas le gana a la que no: es un caño, no un plano.
        $this->assertSame('CAÑO', $forma('4 caños 1" sch 40 x 6000 segun plano'));
        // El plural en cada palabra, y "media" es 1/2.
        $this->assertSame('BARRA REDONDA', $forma('4 barras redondas Ø 25 x 3000'));
        $this->assertSame('JUNTA ESPIRALADA', $forma('5 juntas espiraladas 4" clase 150'));
        $this->assertSame('1/2 CUPLA', $forma('1 unidad media cupla 1/2"'));
    }

    /**
     * Una ficha con material y cantidad se lee como ficha de la web, y esa
     * lectura solo conocia DIMENSIONES: el diametro y el largo rotulados
     * aparte se perdian sin aviso.
     */
    public function test_una_ficha_con_diametro_y_largo_rotulados_no_pierde_las_medidas(): void
    {
        $lineas = $this->lector->interpretar(
            "MATERIAL: INCONEL\nDIAMETRO: 114 mm\nLARGO: 105 mm\nCANTIDAD: 1\n"
            ."MATERIAL: INCONEL\nDIAMETRO: 140 mm\nLARGO: 150 mm\nCANTIDAD: 3"
        )['lineas'];

        $this->assertCount(2, $lineas);
        $this->assertEqualsWithDelta(114.0, $lineas[0]['diametro_mm'], 0.001);
        $this->assertEqualsWithDelta(105.0, $lineas[0]['largo_mm'], 0.001);
        $this->assertEqualsWithDelta(150.0, $lineas[1]['largo_mm'], 0.001);
        $this->assertEqualsWithDelta(3.0, $lineas[1]['cantidad'], 0.001);
        $this->assertSame('INCONEL', $lineas[1]['pedido_material']);
    }

    /**
     * El pedido de Farca (RIC, 14-10): nueve items y salian ocho. La media
     * cupla —un articulo que el catalogo no tiene, sin medida— se tomaba por
     * un renglon de "Cantidad: 1" y se perdia sin aviso. Y la brida ciega se
     * cortaba en "(4"), Clase 300", que quedaba suelta.
     */
    public function test_un_item_que_el_catalogo_no_conoce_no_se_pierde(): void
    {
        $r = $this->lector->interpretar(
            "1 unidad – Brida WN RF DN 40, Clase 300.\n"
            ."1 metro – Caño DN 40, Schedule 80.\n"
            ."1 unidad – Media cupla DN 40, en material equivalente.\n"
            ."1 unidad – Barra maciza de diámetro 70 mm y largo 75 mm.\n"
            ."1 unidad – Brida ciega DN 100 (4\"), Clase 300.\n\n"
            ."1 unidad – Brida WN RF DN 100, Clase 600, Schedule 80.\n"
            ."1 metro – Caño DN 100, Schedule 80.\n"
            ."1 unidad – Media cupla de 1/2\" BSPT, con tapón compatible.\n"
            ."1 unidad – Brida BL RF DN 100, Clase 600, Schedule 80."
        );

        $this->assertCount(9, $r['lineas']);
        $this->assertSame([], $r['sin_reconocer']);
        $this->assertStringContainsString('Media cupla DN 40', $r['lineas'][2]['descripcion']);
        $this->assertStringContainsString('Clase 300', $r['lineas'][4]['descripcion']);

        // "diámetro 70 mm y largo 75 mm": el largo tambien.
        $this->assertEqualsWithDelta(70.0, $r['lineas'][3]['diametro_mm'], 0.001);
        $this->assertEqualsWithDelta(75.0, $r['lineas'][3]['largo_mm'], 0.001);

        // Lo que si es una cantidad sola sigue enganchandose.
        $this->assertEqualsWithDelta(
            10.0,
            $this->lector->interpretar("Ti. Gr. 4 Ø4,76\n10 Barras")['lineas'][0]['cantidad'],
            0.001,
        );
    }

    /**
     * Una captura de pantalla llega en vertical: la forma en un renglon y abajo
     * cada medida y el material con su rotulo. Es UN item, no tres renglones.
     */
    public function test_lee_una_captura_vertical(): void
    {
        $r = $this->lector->interpretar(
            "BARRA CUADRADA\nSeccion: 12 mm\nLongitud: 1000 mm\nMaterial: Acero ASTM A276 420"
        );

        $this->assertCount(1, $r['lineas']);
        $linea = $r['lineas'][0];
        $this->assertSame('BARRA CUADRADA', $linea['forma']);
        $this->assertEqualsWithDelta(1000.0, $linea['largo_mm'], 0.001);
        $this->assertFalse($linea['igual_a_lo_pedido']);
        $this->assertSame('Acero ASTM A276 420', $linea['pedido_material']);
        $this->assertSame([], $r['sin_reconocer']);
    }

    /**
     * Las pulgadas con fraccion: "1 1/2"" no es "2"". Se guardan como las
     * escribe el cliente, con los dos diametros de una reduccion, y el largo
     * escrito aparte en mm se toma.
     */
    public function test_lee_pulgadas_y_fracciones(): void
    {
        $cano = $this->lector->interpretar('1 caño s/c 1 1/2" Sch. 40 - Largo: 1500 mm')['lineas'][0];
        // La medida entera, no "2"" (antes se comia el "1 " de la fraccion).
        $this->assertStringStartsWith('1 1/2"', $cano['dimensiones']);
        $this->assertEqualsWithDelta(1500.0, $cano['largo_mm'], 0.001);

        // La reduccion lleva sus dos medidas, cada una con su fraccion.
        $red = $this->lector->interpretar('1 caño 1 1/2" x 1 1/4"')['lineas'][0];
        $this->assertStringContainsString('1 1/2"', $red['dimensiones']);
        $this->assertStringContainsString('1 1/4"', $red['dimensiones']);
    }

    #[DataProvider('pedidosConForma')]
    public function test_reconoce_las_formas_del_catalogo(string $renglon, string $forma): void
    {
        $linea = $this->leer($renglon);

        $this->assertNotNull($linea, "se descarto el renglon: {$renglon}");
        $this->assertSame($forma, $linea['forma'], "fallo con: {$renglon}");
    }

    public static function pedidosConForma(): array
    {
        return [
            'disco' => ['2 DISCOS de Inconel 600 de 200 x 12 mm', 'DISCO'],
            'alambre' => ['25 kg ALAMBRE de bronce fosforoso 0.70 mm', 'ALAMBRE'],
            'anillo' => ['12 un ANILLO de titanio gr2 de 50 x 30 mm', 'ANILLO'],
            'perfil' => ['8 un PERFIL de aluminio de 40 x 3000 mm', 'PERFIL'],
            'brida' => ['3 BRIDA de acero inoxidable 304 de 100 mm', 'BRIDA'],
            // Abreviada, como la escriben de verdad.
            'bar red' => ['6 UN HASTELLOY C-276 BAR RED 38.1 X 145MM', 'BARRA REDONDA'],
            'ala' => ['30 M TITANIO GR2 ALA 1.14 MM', 'ALAMBRE'],
        ];
    }

    /**
     * Un alias de dos letras no engancha cualquier cosa.
     *
     * El catalogo real tiene "SC" (Scandio) y "50". Buscando por pedazo de
     * texto, el SC se llevaba el "SCH 40" de todos los caños y devolvia
     * Scandio: un material carisimo en una linea de caño de inoxidable, con
     * el precio que eso arrastra.
     */
    public function test_un_alias_de_dos_letras_no_engancha_el_sch_de_los_canos(): void
    {
        $scandio = Material::where('activo', true)->firstOrFail();
        MaterialAlias::create(['material_id' => $scandio->id, 'alias' => 'SC']);

        $linea = $this->leer('1 caño de 4" SCH 40 x 6 m');

        $this->assertNotNull($linea, 'el renglon tiene forma y medidas: tiene que entrar');
        $this->assertNull($linea['material_id'], 'no hay material reconocible, no se inventa uno');
        $this->assertSame('CAÑO', $linea['forma']);
    }

    /**
     * Sin material reconocido, el renglon entra igual con lo demas cargado.
     *
     * Antes el material decidia solo: si no lo reconocia tiraba el renglon
     * entero y se iban con el la forma, la cantidad y las medidas ya leidas.
     * El material es un desplegable al lado; el resto hay que volver a
     * tipearlo mirando el mail.
     */
    public function test_sin_material_el_renglon_no_se_tira(): void
    {
        $linea = $this->leer('4 un CHAPA de vayaunoasaber de 2 x 1000 x 2000 mm');

        $this->assertNotNull($linea);
        $this->assertNull($linea['material_id']);
        $this->assertSame('CHAPA', $linea['forma']);
        $this->assertSame(4.0, $linea['cantidad']);
        $this->assertNotNull($linea['dimensiones']);
    }

    /** Gana el nombre mas largo: BARRA REDONDA y no BARRA. */
    public function test_el_nombre_mas_especifico_gana(): void
    {
        $this->assertSame('BARRA REDONDA', $this->leer('2 un BARRA REDONDA de titanio gr2 de 10 x 2000 mm')['forma']);
        $this->assertSame('BARRA HEXAGONAL', $this->leer('2 un BARRA HEXAGONAL de titanio gr2 de 10 x 2000 mm')['forma']);
    }

    /**
     * Cada medida escrita va al campo que le toca, segun la forma.
     *
     * Antes se tomaban siempre los dos primeros numeros como diametro y
     * largo. Una chapa "2 X 1000 X 2000" entraba con 2 mm de diametro y 1000
     * de largo, y el 2000 se perdia: el peso que salia de ahi no era el de
     * ninguna chapa.
     *
     * @param  array<string, float|null>  $espera
     */
    #[DataProvider('medidasPorForma')]
    public function test_cada_medida_va_al_campo_que_le_toca(string $renglon, array $espera): void
    {
        $linea = $this->leer($renglon);

        $this->assertNotNull($linea, "se descarto el renglon: {$renglon}");

        foreach ($espera as $campo => $valor) {
            $this->assertSame($valor, $linea[$campo], "{$campo} en: {$renglon}");
        }
    }

    public static function medidasPorForma(): array
    {
        return [
            // Diametro y largo: los dos numeros en el orden en que se escriben.
            'barra redonda' => [
                '6 UN HASTELLOY C-276 BAR RED 38.1 X 145 MM',
                ['diametro_mm' => 38.1, 'largo_mm' => 145.0, 'espesor_mm' => null, 'ancho_mm' => null],
            ],
            // El catalogo dice "Espesor x ancho x largo", no el orden del formulario.
            'chapa' => [
                '3 un CHAPA de acero inoxidable 304 de 2 x 1000 x 2000 mm',
                ['espesor_mm' => 2.0, 'ancho_mm' => 1000.0, 'largo_mm' => 2000.0, 'diametro_mm' => null],
            ],
            'planchuela' => [
                '4 un PLANCHUELA de acero inoxidable 304 de 3 x 25 x 2000 mm',
                ['espesor_mm' => 3.0, 'ancho_mm' => 25.0, 'largo_mm' => 2000.0],
            ],
            // Exterior, pared y largo: el largo es el tercero, no el segundo.
            'tubo' => [
                '1 TUBO de inconel 600 de 50 x 3 x 6000 mm',
                ['diametro_mm' => 50.0, 'espesor_mm' => 3.0, 'largo_mm' => 6000.0],
            ],
            'disco' => [
                '2 DISCO de inconel 600 de 200 x 12 mm',
                ['diametro_mm' => 200.0, 'espesor_mm' => 12.0, 'largo_mm' => null],
            ],
            // Una sola medida, con su unidad puesta.
            'alambre' => [
                '25 kg ALAMBRE de bronce fosforoso 0,70 mm',
                ['diametro_mm' => 0.7, 'largo_mm' => null],
            ],
        ];
    }

    /**
     * Sin forma reconocida, dos numeros son diametro y largo.
     *
     * Es lo que son en las formas del catalogo que piden dos medidas:
     * primero la seccion, despues el largo. Dejarlos vacios seria hacer
     * tipear de nuevo algo que estaba escrito.
     */
    public function test_sin_forma_dos_numeros_son_diametro_y_largo(): void
    {
        $linea = $this->leer('4 un AISI 316TI vayaunoasaber DIA 65 X 145MM');

        $this->assertNotNull($linea);
        $this->assertNull($linea['forma_id']);
        $this->assertSame(65.0, $linea['diametro_mm']);
        $this->assertSame(145.0, $linea['largo_mm']);
    }

    /**
     * Con tres numeros y sin forma, no se adivina.
     *
     * Cual de los tres es el espesor depende de la forma, y del espesor sale
     * el peso. Queda el texto entero a la vista para completarlo a mano. Con
     * una fina y dos grandes sí se sabe: es una chapa (ver
     * test_tres_medidas_una_fina_y_dos_grandes_es_una_chapa).
     */
    public function test_con_tres_numeros_y_sin_forma_no_adivina(): void
    {
        $linea = $this->leer('2 un titanio gr2 vayaunoasaber de 20 x 40 x 100 mm');

        $this->assertNotNull($linea);
        $this->assertNull($linea['diametro_mm']);
        $this->assertNull($linea['espesor_mm']);
        $this->assertNull($linea['ancho_mm']);
        $this->assertNull($linea['largo_mm']);
        $this->assertNotNull($linea['dimensiones'], 'el texto de la medida queda igual');
    }

    /**
     * Los caños se guardan como los escriben: en pulgadas y con schedule.
     *
     * Asi los pide el cliente y asi los busca el proveedor. El diámetro sale
     * de la tabla de caños: 4" es 114,3 mm de exterior, no 4 x 25,4.
     */
    public function test_el_cano_conserva_la_medida_comercial(): void
    {
        $linea = $this->leer('1 CAÑO de niquel 201 de 4" SCH 40 x 6 m');

        $this->assertNotNull($linea);
        $this->assertSame('CAÑO', $linea['forma']);
        $this->assertStringContainsString('SCH 40', $linea['dimensiones']);
        $this->assertEquals(114.3, $linea['diametro_mm'], 'el exterior de la tabla, no 4 x 25,4');
    }

    /**
     * El ruido del mail no entra, aunque nombre un material sin querer.
     *
     * El catalogo tiene alias de dos y tres letras —RE es Renio, TAN es
     * Tantalio, GRA es Grafito, CUAL es Cobre Aluminio— y buscandolos por
     * pedazo de texto caen adentro de palabras comunes: "entREGA",
     * "TiTANiu", "GRAcias", "CUALquier". Un mail de seis renglones devolvia
     * seis lineas de materiales carisimos y ninguna era lo que se pidio.
     *
     * Un renglon es una linea de pedido si pide una cantidad o dice una
     * medida. Un saludo no pide nada.
     */
    #[DataProvider('ruidoDeMail')]
    public function test_el_ruido_del_mail_no_entra(string $renglon): void
    {
        $this->assertNull($this->leer($renglon), "entro como linea: {$renglon}");
    }

    public static function ruidoDeMail(): array
    {
        return [
            ['Buenos dias Roberto, espero que andes bien.'],
            ['entrega:'],
            ['Ante cualquier consulta estamos a disposicion.'],
            ['Desde ya, muchas gracias.'],
            ['Quedo a la espera de su respuesta.'],
            ['Att. Juan Perez - Compras'],
            ['Por favor cotizar con entrega en planta.'],
        ];
    }

    /**
     * Un alias corto no engancha adentro de una palabra.
     *
     * Aca el renglon SI es un pedido —tiene cantidad y medida—, asi que la
     * linea entra. Lo que no puede pasar es que "para cualquier uso" la
     * cargue con Cobre Aluminio.
     */
    public function test_un_alias_corto_no_cae_adentro_de_una_palabra(): void
    {
        $cobre = Material::where('activo', true)->firstOrFail();
        MaterialAlias::create(['material_id' => $cobre->id, 'alias' => 'CUAL']);
        MaterialAlias::create(['material_id' => $cobre->id, 'alias' => 'GRA']);

        $linea = $this->leer('3 DISCOS de 200 x 12 mm para cualquier uso, gracias');

        $this->assertNotNull($linea);
        $this->assertNull($linea['material_id'], 'no lo nombro: no se elige uno');
        $this->assertSame('DISCO', $linea['forma']);
    }

    /**
     * Una letra cambiada no deja la linea sin material.
     *
     * Los mails vienen con tipeos. "Titaniu Grado 2" es Titanio Grado 2 y no
     * hay otra cosa que pueda ser.
     */
    public function test_corrige_un_tipeo_de_una_letra(): void
    {
        $linea = $this->leer('3 Barras de Ø127mm x 25.4mm de largo. Material: Titaniu Grado 2');

        $this->assertNotNull($linea);
        $this->assertSame('TITANIO GR2', $linea['material']);
    }

    /**
     * Una designacion no se corrige nunca.
     *
     * En "AISI 317" esa ultima letra no es un error de tipeo: es otro acero,
     * con otro precio. Los codigos con numeros quedan como vinieron.
     */
    public function test_no_corrige_una_designacion(): void
    {
        $linea = $this->leer('2 CHAPA AISI 317 de 2 x 1000 x 2000 mm');

        $this->assertNotNull($linea);
        $this->assertNotSame('Acero AISI 316', $linea['material']);
    }

    /** La viñeta de la lista no se come la cantidad. */
    #[DataProvider('vinetas')]
    public function test_la_vineta_no_se_come_la_cantidad(string $renglon): void
    {
        $linea = $this->leer($renglon);

        $this->assertNotNull($linea, "se descarto: {$renglon}");
        $this->assertSame(3.0, $linea['cantidad'], "fallo con: {$renglon}");
    }

    public static function vinetas(): array
    {
        return [
            ['- 3 DISCOS de inconel 600 de 200 x 12 mm'],
            ['* 3 DISCOS de inconel 600 de 200 x 12 mm'],
            ['• 3 DISCOS de inconel 600 de 200 x 12 mm'],
            ['1) 3 DISCOS de inconel 600 de 200 x 12 mm'],
        ];
    }

    /**
     * "Barra" a secas con el diametro marcado es una barra redonda.
     *
     * El catalogo tiene BARRA desactivada y activas BARRA REDONDA y BARRA
     * RED. / VARILLA. Sin mas datos no se elige ninguna. Pero el Ø lo
     * escribio el cliente: una barra con diametro es redonda, una hexagonal
     * se escribe entre caras.
     */
    public function test_barra_con_diametro_marcado_es_redonda(): void
    {
        $this->assertSame('BARRA REDONDA', $this->leer('3 Barras de Ø127mm x 25.4mm de largo')['forma']);
        $this->assertSame('BARRA REDONDA', $this->leer('4 un barra DIA 65 X 145MM')['forma']);
    }

    /**
     * "Barra" sola tambien es redonda.
     *
     * Antes quedaba vacia: no se sabia si era BARRA REDONDA o BARRA RED. /
     * VARILLA, y lo tenia que decir CORDES. Lo dijo el 30-09-2026: "todo lo
     * que dice barra, convertilo en barra redonda".
     */
    public function test_barra_sin_diametro_marcado_tambien_es_redonda(): void
    {
        $linea = $this->leer('3 barras de titanio gr2 de 127 x 25.4 mm');

        $this->assertSame('BARRA REDONDA', $linea['forma']);
        $this->assertSame(3.0, $linea['cantidad']);
    }

    /** Pero una hexagonal o una cuadrada no se vuelven redondas. */
    public function test_la_barra_hexagonal_sigue_siendo_hexagonal(): void
    {
        $this->assertSame('BARRA HEXAGONAL', $this->leer('2 barras hexagonales de 20 x 3000')['forma']);
        $this->assertSame('BARRA CUADRADA', $this->leer('2 barra cuadrada 30 x 1000')['forma']);
    }

    /**
     * Si dice de que otro tipo es, no se la vuelve redonda.
     *
     * Una barra vacia se completa a mano; una redonda equivocada se factura
     * con el peso de otra pieza.
     */
    public function test_una_barra_de_otro_tipo_no_se_vuelve_redonda(): void
    {
        $this->assertNotSame('BARRA REDONDA', $this->leer('2 barras octogonales de 20 x 1000')['forma'] ?? null);
    }

    /** "Varilla" es barra redonda: Barra Red / Varilla es lo mismo. */
    public function test_la_varilla_es_barra_redonda(): void
    {
        $this->assertSame('BARRA REDONDA', $this->leer('5 varillas de 6 x 1000 mm')['forma']);
    }

    /**
     * El mail de verdad, entero.
     *
     * Es el que destapó todo esto: devolvia seis lineas —Renio, Tantalio,
     * Cobre Aluminio, Grafito— y ninguna era lo que el cliente pidio.
     */
    public function test_el_mail_de_un_cliente_entero(): void
    {
        $r = $this->lector->interpretar(<<<'MAIL'
            Buenos días Roberto, espero que andes bien. Quería solicitar si me podrían cotizar lo siguiente y confirmar si tienen stock o el plazo de
            entrega:

            - 3 Barras de Ø127mm x 25.4mm de largo. Material: Titaniu Grado 2

            - 1 Barras de Ø127mm x 26mm de largo. Material: Titaniu Grado 2

            - 3 Caño de 1.5" SCH40S x 3340mm. Material: Titaniu Grado 2

            Ante cualquier consulta estamos a disposición.

            Desde ya, muchas gracias.

            Saludos.!
            MAIL);

        $this->assertCount(3, $r['lineas'], 'tres renglones pidieron algo, tres lineas');

        [$una, $dos, $tres] = $r['lineas'];

        $this->assertSame(3.0, $una['cantidad']);
        $this->assertSame('TITANIO GR2', $una['material']);
        $this->assertSame('BARRA REDONDA', $una['forma']);
        $this->assertSame(127.0, $una['diametro_mm']);
        $this->assertSame(25.4, $una['largo_mm']);

        $this->assertSame(1.0, $dos['cantidad']);
        $this->assertSame(26.0, $dos['largo_mm']);

        $this->assertSame(3.0, $tres['cantidad']);
        $this->assertSame('CAÑO', $tres['forma']);
        // La medida comercial se guarda como la escriben, no en milimetros.
        $this->assertStringContainsString('SCH40S', $tres['dimensiones']);
    }

    /**
     * El "DETALLE SOLICITADO" de la web, como lo mando Roberto.
     *
     * Las dos columnas quedan aplanadas con TABs. Leido renglon por renglon
     * salian tres lineas: "Ø10mm" tomado por la cantidad, "CANTIDAD" pegado a
     * la medida, y la aclaracion del cliente como una linea mas. Es una.
     */
    public function test_el_detalle_solicitado_de_la_web_es_una_linea(): void
    {
        $r = $this->lector->interpretar("DETALLE SOLICITADO\nMATERIAL\nAISI 420\tFORMA\nbarra redonda\n"
            ."DIMENSIONES\nØ10mm x 3 metros de largo\tCANTIDAD\n3 metros\n"
            ."ACLARACIONES / OBSERVACIONES\nAcero inoxidable AISI 420 Ø10mm x 3 metros de largo");

        $this->assertCount(1, $r['lineas']);

        $l = $r['lineas'][0];
        $this->assertSame(3.0, $l['cantidad']);
        $this->assertSame('MT', $l['unidad']);
        $this->assertSame('BARRA REDONDA', $l['forma']);
        $this->assertEquals(10, $l['diametro_mm']);
        $this->assertEquals(3000, $l['largo_mm'], '3 metros son 3000 mm, no 3');
    }

    /**
     * "AISI 420" no es ninguno de los 420 cargados, y no se pierde.
     *
     * El cliente lo escribio en su campo: se sabe exactamente que pidio. Queda
     * en lo que pidio y la linea marcada como distinta, para que alguien elija
     * cual es. Elegir uno seria adivinar el acero.
     */
    public function test_el_material_que_no_esta_tal_cual_queda_en_lo_pedido(): void
    {
        $l = $this->lector->interpretar("MATERIAL\nAISI 420 PIEZA ESPECIAL\tFORMA\nbarra redonda\nCANTIDAD\n3")['lineas'][0];

        $this->assertNull($l['material_id']);
        $this->assertSame('AISI 420 PIEZA ESPECIAL', $l['pedido_material']);
        $this->assertFalse($l['igual_a_lo_pedido']);
    }

    /** Una consulta de la web con dos items trae dos fichas. */
    public function test_dos_items_de_la_web_son_dos_lineas(): void
    {
        $r = $this->lector->interpretar("MATERIAL\nTitanio Gr2\tFORMA\nchapa\nCANTIDAD\n2\n"
            ."MATERIAL\nTitanio Gr5\tFORMA\nbarra redonda\nCANTIDAD\n4");

        $this->assertCount(2, $r['lineas']);
        $this->assertSame([2.0, 4.0], array_column($r['lineas'], 'cantidad'));
    }

    /**
     * Un mail con un par de rotulos no es una ficha.
     *
     * "Material" y "Observaciones" sueltos no hacen un item: las aclaraciones
     * no cuentan, y el mail se sigue leyendo renglon por renglon.
     */
    public function test_un_mail_con_rotulos_sueltos_sigue_siendo_un_mail(): void
    {
        $r = $this->lector->interpretar("Material: titanio\nObservaciones: urgente\n4 un barra DIA 65 X 145MM\n2 un chapa 2 x 1000 x 2000");

        $this->assertCount(2, $r['lineas']);
    }

    /** Cada medida con su unidad: centimetros y metros pasan a milimetros. */
    public function test_las_medidas_en_metros_y_centimetros_pasan_a_milimetros(): void
    {
        $this->assertEquals(2500, $this->leer('3 un barra Ø20 mm x 2,5 m')['largo_mm']);
        $this->assertEquals(450, $this->leer('3 un barra Ø20 x 45 cm')['largo_mm']);
        // Sin unidad sigue siendo milimetros, como escribe casi todo el mundo.
        $this->assertEquals(145, $this->leer('4 un barra DIA 65 X 145MM')['largo_mm']);
    }

    /**
     * El caño en pulgadas con su equivalencia en mm, la pared y el largo.
     *
     * "1 corte de Tubo de 2\" (50.8) x 1.5 mm de pared por un largo de 3.9 m".
     * De las tres medidas se leia UNA y mal: el 1,5 de la pared entraba como
     * largo —un tubo de milimetro y medio— y el diametro que el cliente habia
     * puesto entre parentesis se tiraba. Caso real de Roberto, 20-10-2026.
     */
    public function test_el_tubo_en_pulgadas_con_pared_y_largo_en_metros(): void
    {
        $l = $this->leer('1 corte de Tubo de 2" (50.8) x 1.5 mm de pared por un largo de 3.9 m');

        $this->assertNotNull($l);
        $this->assertEqualsWithDelta(50.8, $l['diametro_mm'], 0.01, 'el diametro que dio el cliente');
        $this->assertEqualsWithDelta(1.5, $l['espesor_mm'], 0.01, 'la pared no es el largo');
        $this->assertEqualsWithDelta(3900, $l['largo_mm'], 0.01, '3,9 m son 3900 mm');
    }

    /** Lo mismo escrito al reves: "de largo 3.5 m" al final. */
    public function test_el_largo_en_metros_nombrado_al_final(): void
    {
        $l = $this->leer('1 corte de tubo de 2" (50.8) x 1.5 mm de pared de largo 3.5 m');

        $this->assertEqualsWithDelta(50.8, $l['diametro_mm'], 0.01);
        $this->assertEqualsWithDelta(1.5, $l['espesor_mm'], 0.01);
        $this->assertEqualsWithDelta(3500, $l['largo_mm'], 0.01);
    }

    /**
     * Sin la palabra pared, el numero detras de la x sigue siendo el largo.
     *
     * Es el caso que ya andaba y no se puede romper: «1.5" SCH40S x 3340mm».
     */
    public function test_el_cano_con_el_largo_suelto_detras_de_la_x(): void
    {
        $l = $this->leer('2 caños 1.5" SCH40S x 3340mm');

        $this->assertEqualsWithDelta(3340, $l['largo_mm'], 0.01);
        $this->assertEquals(3.68, $l['espesor_mm'], 'la pared del SCH40S de 1 1/2", de la tabla');
    }

    /** Un material marcado «NO USAR» en el nombre sigue activo en el catálogo, pero ningún lector lo propone. */
    public function test_no_propone_un_material_marcado_no_usar(): void
    {
        $noUsar = Material::create(['nombre' => 'Acero Duplex S32205 NO USAR', 'activo' => true])->id;
        $bueno = Material::create(['nombre' => 'Acero Duplex 2205', 'activo' => true])->id;
        $this->assertNotSame($noUsar, $this->leer('3 UN BARRA DUPLEX S32205 Ø 25')['material_id']);
        // Ni por un alias que apunte a él.
        MaterialAlias::create(['material_id' => $noUsar, 'alias' => 'S32205 VIEJO']);
        $this->assertNotSame($noUsar, $this->leer('3 UN BARRA S32205 VIEJO Ø 25')['material_id']);
    }

    /** En una lista numerada 1, 2, 3… el número del comienzo es el ítem del cliente; la cantidad sale del resto. */
    public function test_en_una_lista_numerada_el_numero_es_el_item_no_la_cantidad(): void
    {
        $lineas = $this->lector->interpretar("Cotizar:\n1 Caño sin costura INCONEL 625 Ø 60,3 x 3,91 mm, 2 unidades\n"
            ."2 Chapa INCONEL 600 espesor 4 mm, 5 unidades\n3 Barra redonda Titanio Ø 12 mm\n4 7 unid AISI 304 13mm x 1m x 2m")['lineas'];

        $this->assertSame(['1', '2', '3', '4'], array_column($lineas, 'item_cliente'));
        // El 4 es el ítem y el 7 la cantidad.
        $this->assertSame([2.0, 5.0, null, 7.0], array_map(fn ($l) => $l['cantidad'] === null ? null : (float) $l['cantidad'], $lineas));
    }

    /** Solo algunos ítems (3, 4, 9): el número es el ítem cuando el renglón dice cuántas (28-12). */
    public function test_algunos_items_de_la_lista_con_la_cantidad_escrita(): void
    {
        $lineas = $this->lector->interpretar("Cotizar:\n3 Reducción concéntrica INCONEL 625 6\" x 5\", Sch 10S. 2 unidades\n"
            ."4 Brida WN RF INCONEL 600 6\", Class 300. 3 unidades\n9 4 unid AISI 304 13mm x 1m x 2m\n5 Barra redonda Titanio Ø 12 mm")['lineas'];

        $this->assertSame(['3', '4', '9', null], array_map(fn ($l) => $l['item_cliente'] ?? null, $lineas));
        // Sin la cantidad escrita, el número del comienzo sigue siendo la cantidad.
        $this->assertSame([2.0, 3.0, 4.0, 5.0], array_map(fn ($l) => (float) $l['cantidad'], $lineas));
    }

    /** «una chapa … de 2,5 mm de 320 mm x 1000 mm»: una es la cantidad, y el espesor va suelto antes de ancho y largo (29-12). */
    public function test_chapa_con_la_cantidad_en_letras_y_el_espesor_aparte(): void
    {
        $l = $this->leer('una chapa en Inconel 625 de 2,5 mm de 320 mm x 1000 mm');

        $this->assertEquals(1.0, (float) $l['cantidad']);
        $this->assertEquals([2.5, 320.0, 1000.0], [(float) $l['espesor_mm'], (float) $l['ancho_mm'], (float) $l['largo_mm']]);
        // Dicha en serie sigue igual.
        $s = $this->leer('3 chapas Inconel 625 2,5 x 320 x 1000 mm');
        $this->assertEquals([3.0, 2.5, 320.0, 1000.0], [(float) $s['cantidad'], (float) $s['espesor_mm'], (float) $s['ancho_mm'], (float) $s['largo_mm']]);
    }

    /** «20 chapas de inoxidable AISI 410S de 2,5 mm, 1000 x 2000 (unos 770 kg)» (Roberto, 30-12-2026). */
    public function test_chapa_inoxidable_con_el_grado_aisi_y_el_espesor_antes_de_la_coma(): void
    {
        $acero410s = Material::create(['nombre' => 'Acero AISI 410S', 'activo' => true])->id;
        Material::create(['nombre' => 'Acero AISI 410', 'activo' => true]);
        Material::create(['nombre' => 'Acero Inoxidable', 'activo' => true]);
        $lector = new LectorDeSolicitud();

        $l = $lector->interpretar("Hola, necesito cotizar:\n20 chapas de inoxidable AISI 410S de 2,5 mm, 1000 x 2000 (unos 770 kg)")['lineas'][0];

        $this->assertSame($acero410s, $l['material_id']);
        $this->assertEquals([20.0, 2.5, 1000.0, 2000.0], [(float) $l['cantidad'], (float) $l['espesor_mm'], (float) $l['ancho_mm'], (float) $l['largo_mm']]);
        // Dos grados dichos: no se elige ninguno.
        $this->assertNull($lector->interpretar("Hola, necesito cotizar:\n20 chapas inoxidable AISI 410S o 410 de 2 mm")['lineas'][0]['material_id']);
    }

    /** «1 barra», «2 barras», «3 barras»: ahí el número sí es la cantidad. */
    public function test_una_lista_de_cantidades_no_se_toma_por_items(): void
    {
        $lineas = $this->lector->interpretar("Cotizar:\n1 barra INCONEL 625 Ø 20\n2 barras INCONEL 600 Ø 30\n3 barras Titanio Ø 40")['lineas'];

        $this->assertSame([1.0, 2.0, 3.0], array_map(fn ($l) => (float) $l['cantidad'], $lineas));
        $this->assertSame([], array_filter(array_column($lineas, 'item_cliente')));
    }

    /** «INCONEL 625 ø40 x 100mm» no nombra la forma: un diámetro solo es una barra redonda. */
    public function test_un_diametro_sin_forma_es_una_barra_redonda(): void
    {
        $barra = Forma::where('nombre', 'BARRA REDONDA')->value('id');

        $this->assertSame($barra, $this->leer('INCONEL 625 ø40 x 100mm')['forma_id']);
        $this->assertSame($barra, $this->leer('Titanio Ø 40 mm, 2 mtrs')['forma_id']);
        // Tres medidas no son una barra.
        $this->assertNotSame($barra, $this->leer('INCONEL 600 Ø 3 x 1000 x 2000')['forma_id']);
    }

    /**
     * Un caño se pide por pulgada y schedule. El diámetro y la pared salen de
     * la tabla de caños, y el caño queda elegido como en el editor. Antes
     * «5" Sch 10S» entraba sin medidas y «Ø 60,30 mm SCH STD» sin la pared.
     */
    public function test_un_cano_en_pulgadas_toma_diametro_y_pared_de_la_tabla(): void
    {
        $cinco = $this->leer('Cañería sin costura Inconel 625, 5" Sch 10S, extremos biselados. 1 tramo de 3 m');
        $this->assertSame('CAÑO', $cinco['forma']);
        $this->assertEquals([141.3, 3.4, 3000], [$cinco['diametro_mm'], $cinco['espesor_mm'], $cinco['largo_mm']]);
        $this->assertSame(CanoEstandar::where(['nombre' => '5"', 'schedule' => '10S'])->value('id'), $cinco['cano_id']);

        $dos = $this->leer('Caño sin costura Inconel 625, diámetro exterior Ø 60,30 mm. SCH STD 1 tramo de 3 m');
        $this->assertEquals([60.3, 3.91], [$dos['diametro_mm'], $dos['espesor_mm']]);
        $this->assertSame(CanoEstandar::where(['nombre' => '2"', 'schedule' => 'STD'])->value('id'), $dos['cano_id']);

        // Sin schedule se sabe el diámetro, no la pared.
        $sinSch = $this->leer('2 caños de 1 1/2" x 6 m');
        $this->assertEquals(48.3, $sinSch['diametro_mm']);
        $this->assertNull($sinSch['espesor_mm']);
        $this->assertArrayNotHasKey('cano_id', $sinSch);

        // Una barra en pulgadas no es un caño: no se toma la tabla.
        $this->assertArrayNotHasKey('cano_id', $this->leer('3 barras redondas Titanio 1" x 1000 mm'));
    }

    /** La reducción «6" × 5" Sch 10S»: entra un caño y sale otro, los dos de la tabla. */
    public function test_una_reduccion_lee_la_entrada_y_la_salida(): void
    {
        Forma::where('nombre', 'REDUCCIÓN CONCENTRICA')->delete();
        Forma::create(['nombre' => 'REDUCCIÓN CONCENTRICA', 'clave' => 'REDCON', 'activo' => true, 'usa_cano' => true, 'campos' => [
            ['clave' => 'outer', 'label' => 'Diametro exterior de entrada'], ['clave' => 'wall', 'label' => 'Espesor de pared de entrada'],
            ['clave' => 'outer2', 'label' => 'Diametro exterior de salida'], ['clave' => 'wall2', 'label' => 'Espesor de pared de salida'],
        ]]);

        $l = $this->leer('Reducción concéntrica Inconel 625, 6" × 5", Sch 10S, ASME B16.9. 2 unidades');

        $this->assertSame('REDUCCIÓN CONCENTRICA', $l['forma']);
        $this->assertEquals([168.3, 3.4, 141.3, 3.4], [$l['diametro_mm'], $l['espesor_mm'], $l['diametro2_mm'], $l['espesor2_mm']]);
        $this->assertEquals(2, $l['cantidad']);
    }

    /** «Brida WN RF»: así se abrevia la brida welding neck. */
    public function test_brida_wn_es_la_brida_welding_neck(): void
    {
        foreach (['BRIDA', 'BRIDA WELDING NECK', 'BRIDA SLIP ON'] as $nombre) {
            Forma::firstOrCreate(['nombre' => $nombre], ['clave' => Forma::claveDesde($nombre), 'activo' => true]);
        }

        $this->assertSame('BRIDA WELDING NECK', $this->leer('Brida WN RF, Inconel 625, 6", Class 300. 2 unidades')['forma']);
        $this->assertSame('BRIDA SLIP ON', $this->leer('4 bridas SO Inconel 625 2"')['forma']);
        $this->assertSame('BRIDA', $this->leer('2 bridas Inconel 625 6"')['forma']);
    }

    /** «1 recorte de 1.000 × 1.000 mm»: uno, con ancho y largo; la chapa alternativa entre paréntesis no cuenta. */
    public function test_un_recorte_de_chapa_es_una_pieza_con_sus_medidas(): void
    {
        $l = $this->leer('Chapa Inconel 600, espesor 4 mm, terminación 2B. 1 recorte de 1.000 × 1.000 mm (o chapa de 1.000 × 2.000 mm).');

        $this->assertEquals([1, 'UN'], [$l['cantidad'], $l['unidad']]);
        $this->assertEquals([4, 1000, 1000], [$l['espesor_mm'], $l['ancho_mm'], $l['largo_mm']]);
    }

    /** «Ø 12 mm 0,50 m»: lo que sigue en metros es el largo de la barra. */
    public function test_una_barra_con_el_largo_en_metros_detras_del_diametro(): void
    {
        $l = $this->leer('Barra redonda maciza Titanio, Ø 12 mm 0,50 m');

        $this->assertEquals([12, 500], [$l['diametro_mm'], $l['largo_mm']]);
    }

    /** «13mm x 1m x 2m» sin decir chapa: una medida fina y dos grandes es una chapa. */
    public function test_tres_medidas_una_fina_y_dos_grandes_es_una_chapa(): void
    {
        $l = $this->leer('4 unid AISI 304 13mm x 1m x 2m');

        $this->assertSame('CHAPA', $l['forma']);
        $this->assertEquals([13, 1000, 2000], [$l['espesor_mm'], $l['ancho_mm'], $l['largo_mm']]);
        // Tres medidas parecidas no se adivinan, y una fina y angosta es planchuela, no chapa.
        $this->assertNull($this->leer('INCONEL 600 30 x 40 x 50 mm')['forma']);
        $this->assertNull($this->leer('2 vayaunoasaber Inconel 625 3 x 50 x 1000')['forma']);
    }
}
