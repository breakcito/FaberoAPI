<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Ticket de Balanza - Fabero</title>
</head>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.5; margin: 0; padding: 20px; background-color: #f9fafb;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px;">
        <h2 style="margin-top: 0; color: #312e81;">Ticket de Balanza — Fabero</h2>
        <p>Estimado(a) {{ $datosTicket['proveedor'] ?? 'Proveedor' }},</p>
        <p>Se remite el detalle del pesaje registrado en planta:</p>
        <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px;">
            @if(!empty($datosTicket['ticket']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Ticket:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['ticket'] }}</td>
                </tr>
            @endif
            @if(!empty($datosTicket['lote']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Lote:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['lote'] }}</td>
                </tr>
            @endif
            @if(!empty($datosTicket['placa']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Placa:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['placa'] }}</td>
                </tr>
            @endif
            @if(isset($datosTicket['peso_inicial']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Peso Bruto / Inicial (kg):</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['peso_inicial'] }}</td>
                </tr>
            @endif
            @if(isset($datosTicket['peso_final']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Peso Tara / Final (kg):</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['peso_final'] }}</td>
                </tr>
            @endif
            @if(isset($datosTicket['peso_neto']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Peso Neto (kg):</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">{{ $datosTicket['peso_neto'] }}</td>
                </tr>
            @endif
            @if(!empty($datosTicket['fecha']))
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6; font-weight: bold;">Fecha:</td>
                    <td style="padding: 6px 8px; border-bottom: 1px solid #f3f4f6;">{{ $datosTicket['fecha'] }}</td>
                </tr>
            @endif
        </table>
        @if(!empty($datosTicket['mensaje']))
            <p style="background: #f3f4f6; padding: 10px 12px; border-radius: 6px; font-size: 13px;">{{ $datosTicket['mensaje'] }}</p>
        @endif
        <p style="font-size: 12px; color: #6b7280; margin-top: 24px;">Este correo fue generado automáticamente por Fabero.</p>
    </div>
</body>
</html>
