<?php

namespace App\Services;

use App\Mail\GuiaFirmadaMail;
use App\Mail\TicketBalanzaMail;
use App\Shared\Responses\ApiResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Servicio centralizado de envío de correos (SMTP Gmail / App Password).
 * Estático y sin estado en instancia (compatible con Laravel Octane).
 */
class CorreoService
{
    /**
     * Impide simular envíos exitosos cuando MAIL_MAILER está en `log` o `array`.
     *
     * @return array<string, mixed>|null
     */
    private static function validar_mailer_activo(): ?array
    {
        $mailer = strtolower((string) config('mail.default', 'log'));
        if (in_array($mailer, ['log', 'array'], true)) {
            return ApiResponse::error(
                "El envío de correos por SMTP no está configurado (MAIL_MAILER={$mailer}). Configure las variables MAIL_* en FaberoAPI/.env y ejecute php artisan config:clear."
            );
        }

        return null;
    }

    /**
     * Envía una guía firmada y sus documentos adjuntos.
     *
     * @param  array<string, mixed>  $datosGuia
     * @param  array<int, array{path_relativo?: string|null, path?: string|null, nombre_original?: string|null}>  $adjuntos
     * @return array<string, mixed>
     */
    public static function enviar_guia_firmada(
        string $destinatario,
        array $datosGuia,
        array $adjuntos = []
    ): array {
        if (! filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('El correo destinatario no es válido.');
        }

        $errorMailer = self::validar_mailer_activo();
        if ($errorMailer !== null) {
            return $errorMailer;
        }

        $archivosResueltos = [];
        foreach ($adjuntos as $adj) {
            $path = $adj['path'] ?? null;
            if (! $path && ! empty($adj['path_relativo'])) {
                $path = Storage::disk('public')->path((string) $adj['path_relativo']);
            }
            if ($path && is_file($path)) {
                $archivosResueltos[] = [
                    'path' => $path,
                    'name' => $adj['nombre_original'] ?? basename($path),
                ];
            }
        }

        try {
            Mail::to($destinatario)->send(new GuiaFirmadaMail($datosGuia, $archivosResueltos));

            return ApiResponse::success([
                'destinatario' => $destinatario,
                'adjuntos_enviados' => count($archivosResueltos),
            ], 'Correo con guía enviado correctamente.');
        } catch (Throwable $e) {
            Log::error('Error enviando guía por correo: '.$e->getMessage(), [
                'destinatario' => $destinatario,
            ]);

            return ApiResponse::error('No se pudo enviar el correo: '.$e->getMessage());
        }
    }

    /**
     * Envía un ticket de balanza (y PDF opcional) al proveedor.
     *
     * @param  array<string, mixed>  $datosTicket
     * @return array<string, mixed>
     */
    public static function enviar_ticket_balanza(
        string $destinatario,
        array $datosTicket,
        ?string $pdfPath = null,
        ?string $pdfName = null
    ): array {
        if (! filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('El correo destinatario no es válido.');
        }

        $errorMailer = self::validar_mailer_activo();
        if ($errorMailer !== null) {
            return $errorMailer;
        }

        try {
            Mail::to($destinatario)->send(new TicketBalanzaMail($datosTicket, $pdfPath, $pdfName));

            return ApiResponse::success([
                'destinatario' => $destinatario,
                'con_pdf' => $pdfPath !== null && is_file($pdfPath),
            ], 'Correo con ticket de balanza enviado correctamente.');
        } catch (Throwable $e) {
            Log::error('Error enviando ticket de balanza por correo: '.$e->getMessage(), [
                'destinatario' => $destinatario,
            ]);

            return ApiResponse::error('No se pudo enviar el correo: '.$e->getMessage());
        }
    }
}
