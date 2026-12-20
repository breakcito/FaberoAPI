<?php

namespace App\Shared\Enums\_Generic;

enum MotivoTraslado: string
{
    case VentaSujetaConfirmacion = 'Venta sujeta a confirmación';
    case TrasladoMismaEmpresa = 'Traslado entre establecimientos de la misma empresa';
}
