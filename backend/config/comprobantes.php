<?php

return [
    /*
     * La carpeta de red donde el sistema de facturacion deja los PDF de
     * facturas, remitos y notas (Q:\Comprobantes en la oficina). En el
     * servidor va la ruta de red (\\servidor\Comprobantes): el servicio web
     * no ve las letras de unidad mapeadas. Vacia: no se buscan.
     */
    'carpeta' => env('COMPROBANTES_DIR'),
];
