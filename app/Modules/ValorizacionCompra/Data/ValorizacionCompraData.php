<?php

namespace App\Modules\ValorizacionCompra\Data;

use App\Models\AnticipoProveedor;
use App\Models\ComprobanteCompra;
use App\Models\ComprobanteNota;
use App\Models\LoteMineral;
use App\Models\TransaccionAnticipoProveedor;
use App\Models\ValorizacionCompra;
use App\Models\ValorizacionCompraDetalle;
use App\Modules\ContabilidadCompra\Data\ComprobanteNotaData;
use App\Shared\Enums\_Generic\EstadoBase;
use App\Shared\Enums\ContabilidadCompra\EstadoComprobanteCompra;
use App\Shared\Enums\ContabilidadCompra\TipoNotaComprobante;
use App\Shared\Enums\ValorizacionCompra\EstadoTransaccionAnticipo;
use App\Shared\Enums\ValorizacionCompra\EstadoValorizacionCompra;
use App\Shared\Responses\_Generic\RES_CambiosLog;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ValorizacionCompraData
{
    /**
     * Base query para relaciones de ValorizacionCompra
     *
     * @return Builder<ValorizacionCompra>
     */
    private static function queryBase(): Builder
    {
        return ValorizacionCompra::query()->with([
            'proveedor:id,razon_social,ruc,direccion',
            'contactoProveedor:id,id_proveedor,nombre_completo,dni,telefono,correo',
            'concesion:id,nombre,codigo_reinfo,id_departamento,id_provincia,id_distrito',
            'cuentaBancaria:id,numero_cuenta,moneda,id_banco,cci',
            'cuentaBancaria.banco:id,nombre',
            'cuentaDetraccion:id,numero_cuenta,moneda,id_banco,cci',
            'cuentaDetraccion.banco:id,nombre',
            'empleadoRegistro:id,nombre,apellido',
            'empleadoAprobacion:id,nombre,apellido',
            'empleadoAnulacion:id,nombre,apellido',
            'empleadoSolicitaOc:id,nombre,apellido',
            'detalles',
            'detalles.grupoAnalisis:id,nombre,numero_correlativo,ley_oro_cierre,ley_plata_cierre,ley_humedad_cierre,ley_recuperacion_cierre',
            'detalles.loteMineral:id,numero_correlativo,correlativo,ley_humedad,ley_oro,ley_plata,ley_recuperacion,peso_neto,con_valor_comercial,tiene_particion,created_at,fecha_muestreo',
            'transaccionesAnticipo',
            'transaccionesAnticipo.anticipo:id,serie_factura,numero_factura,saldo_inicial,saldo_actual',
            'comprobanteCompra:id,id_valorizacion_compra,serie,numero,fecha_emision,estado,monto_neto,monto_neto_final,monto_detraccion_soles,monto_detraccion_soles_final,avance_pago_neto,avance_pago_detraccion',
            'comprobanteCompra.notas',
        ]);
    }

    /**
     * Formatear un valor de fecha (DateTimeInterface o string) a Y-m-d.
     */
    private static function formatDateYmd(mixed $valor): ?string
    {
        if (! $valor) {
            return null;
        }
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        $str = trim((string) $valor);

        return $str !== '' ? substr($str, 0, 10) : null;
    }

    /**
     * Formatear un modelo ValorizacionCompra a arreglo de respuesta
     */
    public static function format_valorizacion(ValorizacionCompra $item): array
    {
        $totalSubtotal = (float) $item->detalles->sum('subtotal');
        $totalAnticipos = (float) $item->transaccionesAnticipo->sum('monto_retirado');
        $montoTransferencia = max(0, $totalSubtotal - $totalAnticipos);

        $anio = $item->created_at ? $item->created_at->format('y') : date('y');
        $correlativoCalculado = $item->correlativo ?? "{$anio}-VAL-".str_pad((string) $item->numero_correlativo, 5, '0', STR_PAD_LEFT);

        // Ubicación de concesión (una sola consulta en lugar de 3 round-trips)
        $ubicacionConcesion = '—';
        if ($item->concesion && ($item->concesion->id_distrito || $item->concesion->id_provincia || $item->concesion->id_departamento)) {
            $ubi = DB::selectOne('
                SELECT
                    d.nombre AS distrito,
                    p.nombre AS provincia,
                    dep.nombre AS departamento
                FROM concesion c
                LEFT JOIN distrito d ON d.id = c.id_distrito
                LEFT JOIN provincia p ON p.id = c.id_provincia
                LEFT JOIN departamento dep ON dep.id = c.id_departamento
                WHERE c.id = :id
                LIMIT 1
            ', ['id' => $item->concesion->id]);

            if ($ubi) {
                $partesUbi = array_filter([$ubi->distrito ?? null, $ubi->provincia ?? null, $ubi->departamento ?? null]);
                if (! empty($partesUbi)) {
                    $ubicacionConcesion = implode(' - ', $partesUbi);
                }
            }
        }

        // Batch-load de guías activas asociadas a los lotes minerales de la valorización
        $loteIds = [];
        foreach ($item->detalles as $d) {
            if ($d->id_lote_mineral) {
                $loteIds[(int) $d->id_lote_mineral] = true;
            }
        }
        $guiasPorLote = self::get_guias_info_por_lotes(array_keys($loteIds));

        $guiasRemitente = [];
        $guiasTransportista = [];
        $lotesVistos = [];
        $tmhTotalBalanza = 0.0;
        $tmhTotalGr = 0.0;

        foreach ($item->detalles as $d) {
            $lm = $d->loteMineral;
            $idLote = $lm ? (int) $lm->id : (int) $d->id_lote_mineral;
            if ($idLote <= 0 || isset($lotesVistos[$idLote])) {
                continue;
            }
            $lotesVistos[$idLote] = true;

            $tmhLote = $lm ? (float) ($lm->peso_neto ?? 0) : 0.0;
            $tmhTotalBalanza += $tmhLote;

            $guiaInfo = $guiasPorLote[$idLote] ?? null;
            if ($guiaInfo) {
                $pesoGr = (float) ($guiaInfo['peso_neto_guia'] ?? 0);
                $tmhTotalGr += $pesoGr > 0 ? $pesoGr : $tmhLote;
                foreach ($guiaInfo['grr_list'] as $grr) {
                    $guiasRemitente[] = $grr;
                }
                foreach ($guiaInfo['grt_list'] as $grt) {
                    $guiasTransportista[] = $grt;
                }
            } else {
                $tmhTotalGr += $tmhLote;
            }
        }

        if ($tmhTotalGr <= 0 && $tmhTotalBalanza > 0) {
            $tmhTotalGr = $tmhTotalBalanza;
        }

        $guiaRemitenteStr = ! empty($guiasRemitente) ? implode(', ', array_unique($guiasRemitente)) : '—';
        $guiaTransportistaStr = ! empty($guiasTransportista) ? implode(', ', array_unique($guiasTransportista)) : '—';

        // Cálculos económicos para el reporte de liquidación
        $pctIgv = $item->porcentaje_igv !== null ? (float) $item->porcentaje_igv : 18.00;
        $pctDetraccion = $item->porcentaje_detraccion !== null ? (float) $item->porcentaje_detraccion : 10.00;

        $subtotalNeto = max(0.0, round($totalSubtotal - $totalAnticipos, 2));
        $igv = round($subtotalNeto * ($pctIgv / 100), 2);
        $totalConIgv = round($subtotalNeto + $igv, 2);
        $detraccion = round($totalConIgv * ($pctDetraccion / 100), 2);
        $netoAPagar = max(0.0, round($totalConIgv - $detraccion, 2));

        // Comprobante / Factura asociada
        $comprobante = $item->relationLoaded('comprobanteCompra')
            ? $item->comprobanteCompra
            : ComprobanteCompra::where('id_valorizacion_compra', $item->id)
                ->where('estado', '!=', EstadoComprobanteCompra::Anulado->value)
                ->first();

        $facturaCodigo = null;
        $facturaFecha = null;
        if ($comprobante && ($comprobante->estado instanceof EstadoComprobanteCompra ? $comprobante->estado !== EstadoComprobanteCompra::Anulado : $comprobante->estado !== EstadoComprobanteCompra::Anulado->value)) {
            $serie = trim((string) $comprobante->serie);
            $numero = trim((string) $comprobante->numero);
            $facturaCodigo = ($serie !== '' && $numero !== '') ? "{$serie}-{$numero}" : ($serie ?: $numero);
            $facturaFecha = $comprobante->fecha_emision instanceof DateTimeInterface
                ? $comprobante->fecha_emision->format('Y-m-d')
                : (string) $comprobante->fecha_emision;
        }

        // Notas de crédito / débito emitidas contra el comprobante
        $notasComprobante = [];
        if ($comprobante) {
            $notas = $comprobante->relationLoaded('notas')
                ? $comprobante->notas
                : ComprobanteNota::where('id_comprobante_compra', $comprobante->id)->get();

            foreach ($notas as $nota) {
                $tipoNota = $nota->tipo instanceof TipoNotaComprobante
                    ? $nota->tipo->value
                    : (string) $nota->tipo;

                $notasComprobante[] = [
                    'id' => (int) $nota->id,
                    'tipo' => $tipoNota,
                    'tipo_descripcion' => $nota->tipo instanceof TipoNotaComprobante
                        ? $nota->tipo->descripcion()
                        : (string) $tipoNota,
                    'codigo_nota' => $nota->codigo_nota,
                    'motivo' => $nota->motivo,
                    'motivo_descripcion' => ComprobanteNotaData::resolver_descripcion_motivo(
                        (string) $tipoNota,
                        (string) ($nota->motivo ?? '')
                    ),
                    'monto' => (float) $nota->monto,
                    'fecha_emision' => $nota->fecha_emision instanceof DateTimeInterface
                        ? $nota->fecha_emision->format('Y-m-d')
                        : (string) $nota->fecha_emision,
                    'es_anulado' => (bool) $nota->es_anulado,
                ];
            }
        }

        $notasVigentes = array_values(array_filter(
            $notasComprobante,
            static fn (array $n): bool => ! $n['es_anulado']
        ));

        $montoNetoComprobante = $comprobante ? (float) $comprobante->monto_neto : 0.0;
        $montoNetoFinalComprobante = $comprobante ? (float) $comprobante->monto_neto_final : 0.0;
        $montoNetoEfectivo = $montoNetoFinalComprobante;

        $montoDetraccionSolesComprobante = $comprobante ? (float) $comprobante->monto_detraccion_soles : 0.0;
        $montoDetraccionSolesFinalComprobante = $comprobante ? (float) $comprobante->monto_detraccion_soles_final : 0.0;
        $montoDetraccionSolesEfectivo = $montoDetraccionSolesFinalComprobante;

        $saldoAFavorNeto = $comprobante
            ? max(0.0, round((float) $comprobante->avance_pago_neto - $montoNetoEfectivo, 2))
            : 0.0;
        $saldoAFavorDetraccion = $comprobante
            ? max(0.0, round((float) $comprobante->avance_pago_detraccion - $montoDetraccionSolesEfectivo, 2))
            : 0.0;

        $detallesFormateados = $item->detalles->map(static function ($d) use ($guiasPorLote) {
            $lm = $d->loteMineral;
            $idLote = $lm ? (int) $lm->id : (int) $d->id_lote_mineral;
            $guiaInfo = $guiasPorLote[$idLote] ?? null;

            $tmh = $lm ? (float) ($lm->peso_neto ?? 0) : 0.0;
            $leyHumedad = $lm ? (float) ($lm->ley_humedad ?? 0) : 0.0;
            $pesoContab = $guiaInfo && (float) $guiaInfo['peso_neto_guia'] > 0
                ? (float) $guiaInfo['peso_neto_guia']
                : $tmh;

            $idGrupo = $d->id_grupo_analisis ? (int) $d->id_grupo_analisis : null;
            $ga = $d->grupoAnalisis;
            $elemVal = $d->elemento_quimico ? $d->elemento_quimico->value : null;

            $leyDetalle = $ga
                ? (float) ($elemVal === 'Oro' ? $ga->ley_oro_cierre : $ga->ley_plata_cierre)
                : ($lm ? (float) ($elemVal === 'Oro' ? $lm->ley_oro : $lm->ley_plata) : 0.0);

            $leyHumedadDetalle = $ga && (float) $ga->ley_humedad_cierre > 0
                ? (float) $ga->ley_humedad_cierre
                : $leyHumedad;

            if ($leyHumedadDetalle <= 0 && $idGrupo) {
                $leyHumedadDetalle = self::promedio_ley_analisis_grupo($idGrupo, 'ley_humedad');
            }

            $tms = round($tmh * (1 - ($leyHumedadDetalle / 100)), 4);
            $loteCreatedAt = self::formatDateYmd($lm?->created_at);
            $loteFechaMuestreo = self::formatDateYmd($lm?->fecha_muestreo);
            $fechaDocumento = self::formatDateYmd($d->fecha_documento);
            $fechaEnPlanta = $guiaInfo['fecha_en_planta'] ?? null;

            return [
                'id' => $d->id,
                'id_valorizacion_compra' => $d->id_valorizacion_compra,
                'id_lote_mineral' => $idLote,
                'id_grupo_analisis' => $idGrupo,
                'grupo_analisis_nombre' => $ga ? $ga->nombre : null,
                'id_condicion_comercial' => $d->id_condicion_comercial,
                'id_valor_elemento_quimico' => $d->id_valor_elemento_quimico,
                'elemento_quimico' => $elemVal,
                'numero_correlativo' => $lm ? $lm->numero_correlativo : null,
                'lote_correlativo' => $lm ? $lm->correlativo : null,
                'con_valor_comercial' => $lm && $lm->con_valor_comercial !== null ? (bool) $lm->con_valor_comercial : null,
                'grr' => $guiaInfo['grr'] ?? null,
                'grt' => $guiaInfo['grt'] ?? null,
                'fecha_ingreso' => $fechaEnPlanta ?? $loteCreatedAt,
                'lote_created_at' => $loteCreatedAt,
                'lote_fecha_muestreo' => $loteFechaMuestreo,
                'fecha_documento' => $fechaDocumento,
                'tmh' => $tmh,
                'peso_neto_lote' => $tmh,
                'peso_neto_guia' => $guiaInfo ? (float) $guiaInfo['peso_neto_guia'] : 0.0,
                'peso_contabilizado' => $pesoContab,
                'ley_humedad' => $leyHumedadDetalle,
                'tms' => $tms,
                'ley' => $leyDetalle,
                'inter' => (float) $d->inter,
                'des_inter' => (float) $d->des_inter,
                'recuperacion' => (float) $d->recuperacion,
                'maquila' => (float) $d->maquila,
                'consumo' => (float) $d->consumo,
                'factor' => (float) $d->factor,
                'precio_por_tonelada' => (float) $d->precio_por_tonelada,
                'monto_penalidad' => (float) ($d->monto_penalidad ?? 0),
                'monto_flete' => (float) ($d->monto_flete ?? 0),
                'descuento' => (float) ($d->descuento ?? 0),
                'subtotal_sin_descuento' => (float) ($d->subtotal_sin_descuento ?? $d->subtotal),
                'subtotal' => (float) $d->subtotal,
                'log_cambios' => $d->log_cambios ?? [],
            ];
        })->toArray();

        return [
            'id' => $item->id,
            'numero_correlativo' => $item->numero_correlativo,
            'correlativo' => $correlativoCalculado,
            'numero_version' => $item->numero_version !== null ? (int) $item->numero_version : 1,
            'uuid_grupo' => ! empty($item->uuid_grupo) ? (string) $item->uuid_grupo : "legacy-{$item->id}",
            'id_proveedor_minero' => $item->id_proveedor_minero,
            'proveedor_nombre' => $item->proveedor ? $item->proveedor->razon_social : null,
            'proveedor_ruc' => $item->proveedor ? $item->proveedor->ruc : null,
            'proveedor_direccion' => $item->proveedor ? $item->proveedor->direccion : null,
            'id_contacto_proveedor' => $item->id_contacto_proveedor,
            'contacto_proveedor_nombre' => $item->contactoProveedor?->nombre_completo,
            'contacto_proveedor_telefono' => $item->contactoProveedor?->telefono,
            'contacto_proveedor_correo' => $item->contactoProveedor?->correo,
            'contacto_proveedor_dni' => $item->contactoProveedor?->dni,
            'id_concesion' => $item->id_concesion,
            'concesion_nombre' => $item->concesion ? $item->concesion->nombre : null,
            'concesion_codigo_reinfo' => $item->concesion ? $item->concesion->codigo_reinfo : null,
            'concesion_ubicacion' => $ubicacionConcesion,
            'id_cuenta_bancaria' => $item->id_cuenta_bancaria,
            'cuenta_bancaria_info' => $item->cuentaBancaria ? ($item->cuentaBancaria->banco ? $item->cuentaBancaria->banco->nombre : '').' - '.$item->cuentaBancaria->numero_cuenta : null,
            'cuenta_bancaria_banco' => $item->cuentaBancaria?->banco?->nombre,
            'cuenta_bancaria_numero' => $item->cuentaBancaria?->numero_cuenta,
            'cuenta_bancaria_cci' => $item->cuentaBancaria?->cci,
            'id_cuenta_detraccion' => $item->id_cuenta_detraccion,
            'cuenta_detraccion_info' => $item->cuentaDetraccion ? ($item->cuentaDetraccion->banco ? $item->cuentaDetraccion->banco->nombre : '').' - '.$item->cuentaDetraccion->numero_cuenta : null,
            'cuenta_detraccion_banco' => $item->cuentaDetraccion?->banco?->nombre,
            'cuenta_detraccion_numero' => $item->cuentaDetraccion?->numero_cuenta,
            'cuenta_detraccion_cci' => $item->cuentaDetraccion?->cci,
            'tipo_pago' => $item->tipo_pago ? $item->tipo_pago->value : null,
            'estado' => $item->estado ? $item->estado->value : null,
            'porcentaje_igv' => $pctIgv,
            'porcentaje_detraccion' => $pctDetraccion,
            'guia_remitente' => $guiaRemitenteStr,
            'guia_transportista' => $guiaTransportistaStr,
            'lugar_compra' => 'KM. 573 OTR. PANAMERICANA NORTE (B083464-13-01) LA LIBERTAD - TRUJILLO - HUANCHACO',
            'tmh_total_gr' => round($tmhTotalGr, 3),
            'tmh_total_balanza' => round($tmhTotalBalanza, 3),
            'factura_asociada' => $facturaCodigo,
            'fecha_factura' => $facturaFecha,
            'tiene_factura' => ! empty($facturaCodigo),
            'con_dirimencia' => (bool) $item->con_dirimencia,
            'correlativo_dirimencia' => $item->correlativo_dirimencia,
            'numero_correlativo_dirimencia' => $item->numero_correlativo_dirimencia !== null
                ? (int) $item->numero_correlativo_dirimencia
                : null,
            'comprobante_id' => $comprobante ? (int) $comprobante->id : null,
            'notas_comprobante' => $notasComprobante,
            'tiene_notas' => count($notasVigentes) > 0,
            'monto_neto_comprobante' => $montoNetoComprobante,
            'monto_neto_comprobante_efectivo' => $montoNetoEfectivo,
            'monto_detraccion_soles_comprobante' => $montoDetraccionSolesComprobante,
            'monto_detraccion_soles_comprobante_efectivo' => $montoDetraccionSolesEfectivo,
            'saldo_a_favor_neto' => $saldoAFavorNeto,
            'saldo_a_favor_detraccion' => $saldoAFavorDetraccion,
            'igv' => $igv,
            'total_con_igv' => $totalConIgv,
            'monto_detraccion' => $detraccion,
            'neto_a_pagar' => $netoAPagar,
            'created_at' => $item->created_at ? $item->created_at->format('Y-m-d H:i:s') : null,
            'fecha_hora_valorizacion' => $item->fecha_hora_valorizacion ? ($item->fecha_hora_valorizacion instanceof DateTimeInterface ? $item->fecha_hora_valorizacion->format('Y-m-d H:i:s') : (string) $item->fecha_hora_valorizacion) : null,
            'fecha_hora_aprobacion' => $item->fecha_hora_aprobacion ? $item->fecha_hora_aprobacion->format('Y-m-d H:i:s') : null,
            'fecha_hora_anulacion' => $item->fecha_hora_anulacion ? ($item->fecha_hora_anulacion instanceof DateTimeInterface ? $item->fecha_hora_anulacion->format('Y-m-d H:i:s') : date('Y-m-d H:i:s', (int) $item->fecha_hora_anulacion)) : null,
            'id_empleado_solicita_oc' => $item->id_empleado_solicita_oc,
            'fecha_hora_solicitud_oc' => $item->fecha_hora_solicitud_oc ? ($item->fecha_hora_solicitud_oc instanceof DateTimeInterface ? $item->fecha_hora_solicitud_oc->format('Y-m-d H:i:s') : (string) $item->fecha_hora_solicitud_oc) : null,
            'empleado_solicita_oc' => $item->empleadoSolicitaOc ? trim($item->empleadoSolicitaOc->nombre.' '.$item->empleadoSolicitaOc->apellido) : null,
            'id_empleado_anulacion' => $item->id_empleado_anulacion,
            'empleado_registro' => $item->empleadoRegistro ? trim($item->empleadoRegistro->nombre.' '.$item->empleadoRegistro->apellido) : null,
            'empleado_aprobacion' => $item->empleadoAprobacion ? trim($item->empleadoAprobacion->nombre.' '.$item->empleadoAprobacion->apellido) : null,
            'empleado_anulacion' => $item->empleadoAnulacion ? trim($item->empleadoAnulacion->nombre.' '.$item->empleadoAnulacion->apellido) : null,
            'motivo_anulacion' => $item->motivo_anulacion,
            'evidencias_anulacion' => isset($item->evidencias_anulacion) ? (is_array($item->evidencias_anulacion) ? $item->evidencias_anulacion : (json_decode((string) $item->evidencias_anulacion, true) ?? [])) : [],
            'total_subtotal' => round($totalSubtotal, 2),
            'total_anticipos' => round($totalAnticipos, 2),
            'monto_transferencia' => round($montoTransferencia, 2),
            'evidencias' => isset($item->evidencias) ? (is_array($item->evidencias) ? $item->evidencias : (json_decode((string) $item->evidencias, true) ?? [])) : [],
            'log_cambios' => $item->log_cambios ?? [],
            'detalles' => $detallesFormateados,
            'transacciones_anticipo' => $item->transaccionesAnticipo->map(static function ($t) {
                $ant = $t->anticipo;

                return [
                    'id' => $t->id,
                    'id_anticipo_proveedor' => $t->id_anticipo_proveedor,
                    'id_valorizacion_compra' => $t->id_valorizacion_compra,
                    'factura' => $ant ? ($ant->serie_factura.'-'.$ant->numero_factura) : null,
                    'monto_retirado' => (float) $t->monto_retirado,
                    'saldo_actual' => (float) $t->saldo_actual,
                    'estado' => $t->estado ? $t->estado->value : null,
                    'created_at' => $t->created_at ? $t->created_at->format('Y-m-d H:i:s') : null,
                    'log_cambios' => $t->log_cambios ?? [],
                ];
            })->toArray(),
        ];
    }

    /**
     * Batch-load de información de guías activas asociadas a lotes minerales (directas o vía partición).
     *
     * @param  int[]  $loteIds
     * @return array<int, array{grr: string|null, grt: string|null, grr_list: string[], grt_list: string[], fecha_en_planta: string|null, peso_neto_guia: float}>
     */
    public static function get_guias_info_por_lotes(array $loteIds): array
    {
        $loteIds = array_values(array_unique(array_filter(array_map('intval', $loteIds))));
        if (empty($loteIds)) {
            return [];
        }

        $estadoActivo = EstadoBase::Activo->value;
        $rows = DB::table('lote_guia as lg')
            ->join('guia as g', 'g.id', '=', 'lg.id_guia')
            ->leftJoin('particion_lote_mineral as plm', 'plm.id', '=', 'lg.id_particion_lote_mineral')
            ->where('g.estado', $estadoActivo)
            ->where(function ($q) use ($loteIds) {
                $q->whereIn('lg.id_lote_mineral', $loteIds)
                    ->orWhereIn('plm.id_lote_mineral', $loteIds);
            })
            ->selectRaw('COALESCE(lg.id_lote_mineral, plm.id_lote_mineral) as id_lote_resuelto')
            ->addSelect([
                'lg.peso_neto',
                'g.guia_remitente',
                'g.guia_transportista',
                'g.sin_guia_transportista',
                'g.fecha_en_planta',
            ])
            ->orderBy('lg.id', 'asc')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $idLote = (int) $row->id_lote_resuelto;
            if (! isset($grouped[$idLote])) {
                $grouped[$idLote] = [
                    'grr_list' => [],
                    'grt_list' => [],
                    'fecha_en_planta' => null,
                    'peso_neto_guia' => 0.0,
                ];
            }
            $grouped[$idLote]['peso_neto_guia'] += (float) ($row->peso_neto ?? 0);
            if (! empty($row->guia_remitente)) {
                $grouped[$idLote]['grr_list'][] = trim((string) $row->guia_remitente);
            }
            if (! $row->sin_guia_transportista && ! empty($row->guia_transportista)) {
                $grouped[$idLote]['grt_list'][] = trim((string) $row->guia_transportista);
            }
            if ($grouped[$idLote]['fecha_en_planta'] === null && ! empty($row->fecha_en_planta)) {
                $grouped[$idLote]['fecha_en_planta'] = self::formatDateYmd($row->fecha_en_planta);
            }
        }

        $result = [];
        foreach ($grouped as $idLote => $info) {
            $grrUnique = array_values(array_unique($info['grr_list']));
            $grtUnique = array_values(array_unique($info['grt_list']));
            $result[$idLote] = [
                'grr' => ! empty($grrUnique) ? implode(', ', $grrUnique) : null,
                'grt' => ! empty($grtUnique) ? implode(', ', $grtUnique) : null,
                'grr_list' => $grrUnique,
                'grt_list' => $grtUnique,
                'fecha_en_planta' => $info['fecha_en_planta'],
                'peso_neto_guia' => (float) $info['peso_neto_guia'],
            ];
        }

        return $result;
    }

    /**
     * Obtener listado de valorizaciones
     */
    public static function get_valorizaciones(?int $idProveedor = null): array
    {
        $query = self::queryBase()->orderBy('id', 'desc');

        if ($idProveedor !== null && $idProveedor > 0) {
            $query->where('id_proveedor_minero', $idProveedor);
        }

        /** @var Collection<int, ValorizacionCompra> $items */
        $items = $query->get();

        return $items->map(static function ($item) {
            /** @var ValorizacionCompra $item */
            return self::format_valorizacion($item);
        })->toArray();
    }

    /**
     * Obtener valorización individual atómicamente por ID
     */
    public static function get_valorizacion_by_id(int $id): ?array
    {
        $item = self::queryBase()->where('id', $id)->first();
        if (! $item) {
            return null;
        }

        return self::format_valorizacion($item);
    }

    /**
     * Buscar modelo ValorizacionCompra por ID
     */
    public static function find_model(int $id): ?ValorizacionCompra
    {
        return ValorizacionCompra::find($id);
    }

    /**
     * Buscar modelo ValorizacionCompra con relaciones necesarias para clonación y aprobación
     */
    public static function find_model_con_relaciones(int $id): ?ValorizacionCompra
    {
        return ValorizacionCompra::with(['detalles', 'transaccionesAnticipo', 'empleadoSolicitaOc'])->find($id);
    }

    /**
     * Crear registro de cabecera en valorizacion_compra
     *
     * @param  array<string,mixed>  $atributos
     */
    public static function crear_cabecera(array $atributos): ValorizacionCompra
    {
        return ValorizacionCompra::create($atributos);
    }

    /**
     * Actualizar campos de una cabecera ValorizacionCompra
     *
     * @param  array<string,mixed>  $atributos
     */
    public static function actualizar_cabecera(ValorizacionCompra $valorizacion, array $atributos): bool
    {
        return $valorizacion->update($atributos);
    }

    /**
     * Crear registro de detalle en valorizacion_compramineral_detalle
     *
     * @param  array<string,mixed>  $atributos
     */
    public static function crear_detalle(array $atributos): ValorizacionCompraDetalle
    {
        return ValorizacionCompraDetalle::create($atributos);
    }

    /**
     * Obtener el siguiente número de versión dentro de un uuid_grupo
     */
    public static function get_siguiente_version_por_grupo(string $uuidGrupo): int
    {
        $max = DB::table('valorizacion_compra')
            ->where('uuid_grupo', $uuidGrupo)
            ->max('numero_version');

        return ((int) ($max ?? 0)) + 1;
    }

    /**
     * Verificar si el grupo ya cuenta con una versión en estado Aprobado
     */
    public static function existe_version_aprobada_en_grupo(string $uuidGrupo, ?int $excluirId = null): bool
    {
        $query = DB::table('valorizacion_compra')
            ->where('uuid_grupo', $uuidGrupo)
            ->where('estado', EstadoValorizacionCompra::Aprobado->value);

        if ($excluirId !== null) {
            $query->where('id', '!=', $excluirId);
        }

        return $query->exists();
    }

    /**
     * Obtener las versiones hermanas en estado Propuesta de un mismo grupo para desestimarlas
     *
     * @return Collection<int, ValorizacionCompra>
     */
    public static function get_versiones_hermanas_propuesta(string $uuidGrupo, int $idExcluir): Collection
    {
        return ValorizacionCompra::with(['detalles', 'transaccionesAnticipo'])
            ->where('uuid_grupo', $uuidGrupo)
            ->where('id', '!=', $idExcluir)
            ->where('estado', EstadoValorizacionCompra::Propuesta->value)
            ->get();
    }

    /**
     * Obtener nombre o etiqueta de concesión
     */
    public static function get_nombre_concesion(int $idConcesion): string
    {
        $c = DB::table('concesion')->where('id', $idConcesion)->first();

        return $c ? (string) $c->nombre : "ID #{$idConcesion}";
    }

    /**
     * Obtener nombre del contacto de proveedor para auditoría
     */
    public static function get_nombre_contacto_proveedor(?int $idContacto): string
    {
        if (! $idContacto) {
            return '—';
        }
        $c = DB::table('contacto_proveedor')->where('id', $idContacto)->first();

        return $c ? (string) $c->nombre_completo : "ID #{$idContacto}";
    }

    /**
     * Obtener etiqueta descriptiva de cuenta bancaria o de detracción
     */
    public static function get_etiqueta_cuenta(?int $idCuenta): string
    {
        if (! $idCuenta) {
            return '—';
        }
        $c = self::get_cuenta_bancaria_proveedor($idCuenta);
        if (! $c) {
            return "ID #{$idCuenta}";
        }
        $bancoStr = $c->banco_abrev ?: ($c->banco_nombre ?: '');

        return ! empty($bancoStr) ? "{$bancoStr} - {$c->numero_cuenta}" : $c->numero_cuenta;
    }

    /**
     * Obtener un grupo de análisis por ID
     */
    public static function get_grupo_analisis(int $id): ?object
    {
        return DB::table('grupo_analisis')->where('id', $id)->first();
    }

    /**
     * Promedio de una ley entre los análisis de un grupo (solo valores > 0).
     */
    public static function promedio_ley_analisis_grupo(int $idGrupo, string $columna): float
    {
        $valores = DB::table('analisis_mineral')
            ->where('id_grupo_analisis', $idGrupo)
            ->where($columna, '>', 0)
            ->pluck($columna)
            ->map(static fn ($v) => (float) $v)
            ->all();

        return empty($valores) ? 0.0 : round(array_sum($valores) / count($valores), 3);
    }

    /**
     * Actualizar campos de un grupo de análisis
     *
     * @param  array<string,mixed>  $campos
     */
    public static function actualizar_grupo_analisis(int $id, array $campos): void
    {
        DB::table('grupo_analisis')->where('id', $id)->update($campos);
    }

    /**
     * Activar un flag de propuesta sobre un grupo de análisis
     */
    public static function marcar_grupo_analisis(int $id, string $flag): void
    {
        DB::table('grupo_analisis')->where('id', $id)->update([$flag => 1]);
    }

    /**
     * Desactivar un flag de propuesta sobre un grupo de análisis
     */
    public static function desmarcar_grupo_analisis(int $id, string $flag): void
    {
        DB::table('grupo_analisis')->where('id', $id)->update([$flag => 0]);
    }

    /**
     * Obtener cuenta bancaria de proveedor junto con los datos de su banco
     */
    public static function get_cuenta_bancaria_proveedor(int $id): ?object
    {
        return DB::table('cuenta_bancaria_proveedor as cb')
            ->leftJoin('banco as b', 'b.id', '=', 'cb.id_banco')
            ->where('cb.id', $id)
            ->select('cb.numero_cuenta', 'b.nombre as banco_nombre', 'b.abreviatura as banco_abrev')
            ->first();
    }

    /**
     * Verificar si un lote ya está siendo valorizado en otro grupo distinto (Propuesta o Aprobado).
     */
    public static function lote_bloqueado_en_otro_grupo(
        int $idLoteMineral,
        ?string $uuidGrupoActual,
        int $idValorizacionActual = 0
    ): bool {
        return self::elementos_valorizados_en_otra_valorizacion(
            $idLoteMineral,
            $idValorizacionActual,
            $uuidGrupoActual
        ) !== [];
    }

    /**
     * Elementos (Oro / Plata) de un lote que ya están valorizados en otra valorización viva.
     *
     * Un lote debe valorizarse completo en la misma valorización (mismo uuid_grupo).
     *
     * @return array<int, string>
     */
    public static function elementos_valorizados_en_otra_valorizacion(
        int $idLoteMineral,
        int $idValorizacionActual,
        ?string $uuidGrupoActual = null
    ): array {
        $query = DB::table('valorizacion_compramineral_detalle as vcd')
            ->join('valorizacion_compra as vc', 'vc.id', '=', 'vcd.id_valorizacion_compra')
            ->where('vcd.id_lote_mineral', $idLoteMineral)
            ->whereIn('vc.estado', [
                EstadoValorizacionCompra::Propuesta->value,
                EstadoValorizacionCompra::Aprobado->value,
            ]);

        if ($idValorizacionActual > 0) {
            $query->where('vc.id', '!=', $idValorizacionActual);
        }

        if (! empty($uuidGrupoActual)) {
            $query->where(function ($q) use ($uuidGrupoActual) {
                $q->whereNull('vc.uuid_grupo')
                    ->orWhere('vc.uuid_grupo', '!=', $uuidGrupoActual);
            });
        }

        return $query
            ->distinct()
            ->pluck('vcd.elemento_quimico')
            ->map(static fn ($elemento): string => (string) $elemento)
            ->all();
    }

    /**
     * Verificar si existe otra valorización viva (Propuesta o Aprobado) que utilice el mismo lote.
     */
    public static function existe_otra_valorizacion_viva_con_lote(
        int $idLoteMineral,
        int $idValorizacionActual
    ): bool {
        return DB::table('valorizacion_compramineral_detalle as vcd')
            ->join('valorizacion_compra as vc', 'vc.id', '=', 'vcd.id_valorizacion_compra')
            ->where('vcd.id_lote_mineral', $idLoteMineral)
            ->where('vc.id', '!=', $idValorizacionActual)
            ->whereIn('vc.estado', [
                EstadoValorizacionCompra::Propuesta->value,
                EstadoValorizacionCompra::Aprobado->value,
            ])
            ->exists();
    }

    /**
     * Verificar si existe otra valorización viva (Propuesta o Aprobado) que utilice el mismo grupo de análisis y elemento
     */
    public static function existe_otra_valorizacion_viva_con_grupo_analisis(
        int $idGrupoAnalisis,
        string $elemento,
        int $idValorizacionActual
    ): bool {
        return DB::table('valorizacion_compramineral_detalle as vcd')
            ->join('valorizacion_compra as vc', 'vc.id', '=', 'vcd.id_valorizacion_compra')
            ->where('vcd.id_grupo_analisis', $idGrupoAnalisis)
            ->where('vcd.elemento_quimico', $elemento)
            ->where('vc.id', '!=', $idValorizacionActual)
            ->whereIn('vc.estado', [
                EstadoValorizacionCompra::Propuesta->value,
                EstadoValorizacionCompra::Aprobado->value,
            ])
            ->exists();
    }

    /**
     * Marcar lotes minerales como valorizados (esta_valorizado = 1).
     *
     * @param  int[]  $idsLotes
     */
    public static function marcar_lotes_mineral_valorizados(array $idsLotes): void
    {
        $idsLotes = array_values(array_unique(array_filter(array_map('intval', $idsLotes))));
        if (empty($idsLotes)) {
            return;
        }
        LoteMineral::whereIn('id', $idsLotes)->update(['esta_valorizado' => 1]);
    }

    /**
     * Desmarcar flag esta_valorizado en un lote mineral (esta_valorizado = 0).
     */
    public static function desmarcar_lote_mineral_valorizado(int $idLote): void
    {
        LoteMineral::where('id', $idLote)->update(['esta_valorizado' => 0]);
    }

    /**
     * Obtener un empleado por ID
     */
    public static function get_empleado(int $id): ?object
    {
        return DB::table('empleado')->where('id', $id)->first();
    }

    /**
     * Buscar un lote mineral por ID
     */
    public static function find_lote_mineral(int $idLoteMineral): ?LoteMineral
    {
        return LoteMineral::find($idLoteMineral);
    }

    /**
     * Verificar si un lote mineral cumple elegibilidad de guías activas según tenga o no particiones.
     */
    public static function lote_tiene_guias_completas(LoteMineral $lote): bool
    {
        $estadoActivo = EstadoBase::Activo->value;
        $tieneParticion = (bool) $lote->tiene_particion;

        if (! $tieneParticion) {
            return DB::table('lote_guia as lg')
                ->join('guia as g', 'g.id', '=', 'lg.id_guia')
                ->where('lg.id_lote_mineral', $lote->id)
                ->where('g.estado', $estadoActivo)
                ->exists();
        }

        if (! (bool) $lote->particion_finalizada) {
            return false;
        }

        $particionesActivas = DB::table('particion_lote_mineral')
            ->where('id_lote_mineral', $lote->id)
            ->where('estado', $estadoActivo)
            ->pluck('id');

        if ($particionesActivas->isEmpty()) {
            return false;
        }

        $particionesConGuia = DB::table('lote_guia as lg')
            ->join('guia as g', 'g.id', '=', 'lg.id_guia')
            ->whereIn('lg.id_particion_lote_mineral', $particionesActivas->all())
            ->where('g.estado', $estadoActivo)
            ->distinct()
            ->pluck('lg.id_particion_lote_mineral');

        return $particionesConGuia->count() === $particionesActivas->count();
    }

    /**
     * Buscar anticipo de proveedor por ID
     */
    public static function find_anticipo_proveedor(int $idAnticipo): ?AnticipoProveedor
    {
        return AnticipoProveedor::find($idAnticipo);
    }

    /**
     * Obtener detalles de una valorización por ID
     *
     * @return Collection<int, ValorizacionCompraDetalle>
     */
    public static function get_detalles_by_valorizacion(int $idValorizacion)
    {
        return ValorizacionCompraDetalle::where('id_valorizacion_compra', $idValorizacion)->get();
    }

    /**
     * Obtener transacciones de anticipo de una valorización por ID
     *
     * @return Collection<int, TransaccionAnticipoProveedor>
     */
    public static function get_transacciones_by_valorizacion(int $idValorizacion)
    {
        return TransaccionAnticipoProveedor::where('id_valorizacion_compra', $idValorizacion)->get();
    }

    /**
     * Eliminar detalles de una valorización por ID
     */
    public static function delete_detalles_by_valorizacion(int $idValorizacion): int
    {
        return ValorizacionCompraDetalle::where('id_valorizacion_compra', $idValorizacion)->delete();
    }

    /**
     * Eliminar transacciones de anticipo de una valorización por ID
     */
    public static function delete_transacciones_by_valorizacion(int $idValorizacion): int
    {
        return TransaccionAnticipoProveedor::where('id_valorizacion_compra', $idValorizacion)->delete();
    }

    /**
     * Anular una transacción de anticipo atómicamente con registro de auditoría
     */
    public static function anular_transaccion_anticipo(
        TransaccionAnticipoProveedor $transaccion,
        int $idEmpleadoAnulacion,
        string $codigoValorizacion
    ): void {
        $estadoAnteriorTrans = $transaccion->estado->value ?? '—';
        $logTrans = $transaccion->log_cambios ?? [];
        if (! is_array($logTrans)) {
            $logTrans = json_decode((string) $logTrans, true) ?? [];
        }
        $logTrans[] = RES_CambiosLog::crear(
            $idEmpleadoAnulacion,
            "Anulación de Transacción de Anticipo: Transacción anulada por anulación de Valorización {$codigoValorizacion}",
            [
                [
                    'campo_bd' => 'estado',
                    'campo' => 'Estado Transacción',
                    'valor_anterior' => $estadoAnteriorTrans,
                    'valor_nuevo' => EstadoTransaccionAnticipo::Anulado->value,
                ],
            ]
        );

        $transaccion->update([
            'estado' => EstadoTransaccionAnticipo::Anulado->value,
            'log_cambios' => $logTrans,
        ]);
    }

    /**
     * Eliminar un modelo ValorizacionCompra
     */
    public static function delete_model(ValorizacionCompra $valorizacion): ?bool
    {
        return $valorizacion->delete();
    }
}
