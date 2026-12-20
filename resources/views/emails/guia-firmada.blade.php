<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Guía Firmada - Fabero</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.5; margin: 0; padding: 20px; background-color: #f9fafb;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px;">
        <h2 style="margin-top: 0; color: #312e81;">Guía de Remisión — Fabero</h2>
        <p>Estimado(a),</p>
        <p>Se adjunta la documentación correspondiente a la guía registrada en el sistema:</p>
        <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px;">
            @if(!empty($datosGuia['guia_remitente']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Guía Remitente:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['guia_remitente'] }}</td>
                </tr>
            @endif
            @if(!empty($datosGuia['guia_transportista']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Guía Transportista:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['guia_transportista'] }}</td>
                </tr>
            @endif
            @if(!empty($datosGuia['momento']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Momento:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['momento'] }}</td>
                </tr>
            @endif
            @if(!empty($datosGuia['motivo_traslado']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Motivo de Traslado:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['motivo_traslado'] }}</td>
                </tr>
            @endif
            @if(!empty($datosGuia['fecha_emision']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Fecha de Emisión:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['fecha_emision'] }}</td>
                </tr>
            @endif
            @if(!empty($datosGuia['emisor_nombre']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Emisor:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosGuia['emisor_nombre'] }}</td>
                </tr>
            @endif
        </table>
        @if(!empty($datosGuia['tickets']))
            <p style="font-weight: bold; font-size: 13px; margin: 16px 0 6px; color: #312e81;">Tickets de balanza adjuntos:</p>
            <table style="width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 13px;">
                <thead>
                    <tr style="background: #f3f4f6;">
                        <th style="padding: 6px 8px; text-align: left; border-bottom: 1px solid #e5e7eb;">Item</th>
                        <th style="padding: 6px 8px; text-align: left; border-bottom: 1px solid #e5e7eb;">Ticket</th>
                        <th style="padding: 6px 8px; text-align: right; border-bottom: 1px solid #e5e7eb;">P. Neto (kg)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($datosGuia['tickets'] as $t)
                        <tr>
                            <td style="padding: 5px 8px; border-bottom: 1px solid #f3f4f6;">{{ $t['correlativo'] ?? '—' }}</td>
                            <td style="padding: 5px 8px; border-bottom: 1px solid #f3f4f6;">{{ $t['ticket_correlativo'] ?? '—' }}</td>
                            <td style="padding: 5px 8px; border-bottom: 1px solid #f3f4f6; text-align: right;">
                                {{ isset($t['peso_neto']) && $t['peso_neto'] !== null ? number_format((float) $t['peso_neto'], 2) : '—' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($datosGuia['mensaje']))
            <p style="background: #f3f4f6; padding: 10px 12px; border-radius: 6px; font-size: 13px;">{{ $datosGuia['mensaje'] }}</p>
        @endif
        <p style="font-size: 12px; color: #6b7280; margin-top: 24px;">Este correo fue generado automáticamente por Fabero.</p>
    </div>
</body>
</html>
