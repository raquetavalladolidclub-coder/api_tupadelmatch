<?php
namespace PadelClub\Services;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PadelClub\Models\User;

class NotificationService
{
    private $mailer;
    private $templatesPath;
    private $appName = 'PADEL MATCH';
    private $supportEmail = 'club@raquetapadel.es';
    private $logoUrl      = 'https://admin.tupadelmatch.es/assets/images/logo.png';
    private $emailLogoUrl = 'https://admin.tupadelmatch.es/assets/images/logo_pm_email.png';

    /** Ruta local del logo para incrustarlo en el correo (cid), así se ve siempre. */
    private $logoPath;

    public function __construct()
    {
        $this->templatesPath = __DIR__ . '/../Templates/Emails/';
        $this->logoPath      = __DIR__ . '/../../public/assets/images/logo.png';
        
        // Configurar PHPMailer (ajusta con tus credenciales)
        $this->mailer = new PHPMailer(true);
        $this->configureMailer();
    }

    private function configureMailer()
    {
        // Configuración SMTP - AJUSTA ESTOS VALORES
        $this->mailer->isSMTP();
        $this->mailer->SMTPDebug  = 0;
        $this->mailer->Host       = $_ENV['MAIL_HOST'] ?? 'smtp.gmail.com';
        $this->mailer->SMTPAuth   = true;
        $this->mailer->Username   = $_ENV['MAIL_USERNAME'];
        $this->mailer->Password   = $_ENV['MAIL_PASSWORD'];
        $this->mailer->SMTPSecure = $_ENV['MAIL_ENCRYPTION'] ?? 'tls';
        $this->mailer->Port       = $_ENV['MAIL_PORT'] ?? 587;
        $this->mailer->CharSet    = 'UTF-8';
        
        // Configuración general
        $this->mailer->setFrom('notificaciones@tupadelmatch.es', $this->appName);
        $this->mailer->isHTML(true);
        $this->mailer->CharSet = 'UTF-8';
    }

    /**
     * Respeta la preferencia "notificacionesEmail" del destinatario.
     * Nunca bloquea emails transaccionales (contraseña, bienvenida, soporte).
     */
    private function aceptaNotificacionesEmail($destinatario): bool
    {
        if ($destinatario instanceof User) {
            return (int) ($destinatario->notificacionesEmail ?? 1) === 1;
        }

        if (is_string($destinatario) && $destinatario !== '') {
            $user = User::where('email', $destinatario)->first();
            if ($user) {
                return (int) ($user->notificacionesEmail ?? 1) === 1;
            }
        }

        return true;
    }

    /**
     * Envía una notificación general usando un template
     */
    public function sendGeneralNotificationWithTemplate($to, $template, $data = [])
    {
        try {
            // Agregar datos comunes a todos los templates
            $data = array_merge($data, [
                'app_name'      => $this->appName,
                'support_email' => $this->supportEmail,
                'logo_url'      => $this->logoUrl,
                'email_logo_url' => $this->emailLogoUrl,
                'current_year'  => date('Y')
            ]);

            // Cargar el template
            $templateContent = $this->loadTemplate($template, $data);
            
            if (!$templateContent) {
                throw new \Exception("Template '$template' no encontrado");
            }

            // Logo incrustado: los clientes que bloquean imágenes remotas lo siguen viendo
            $this->mailer->clearAttachments();
            if (strpos($templateContent, 'cid:logo_pm') !== false && is_file($this->logoPath)) {
                $this->mailer->addEmbeddedImage($this->logoPath, 'logo_pm', 'logo.png', 'base64', 'image/png');
            }

            // Configurar el email
            $this->mailer->clearAddresses();
            
            if (is_array($to)) {
                foreach ($to as $email => $name) {
                    $this->mailer->addAddress($email, $name);
                }
            } else {
                $this->mailer->addAddress($to);
            }

            // Determinar asunto según el template
            $subject = $this->getSubjectForTemplate($template, $data);
            $this->mailer->Subject = $subject;
            $this->mailer->Body    = $templateContent;
            $this->mailer->AltBody = $this->generatePlainText($templateContent);

            // Enviar el email
            $this->mailer->send();
            error_log("Email enviado exitosamente a: " . (is_array($to) ? implode(', ', array_keys($to)) : $to));
            return true;

        } catch (Exception $e) {
            error_log("Error enviando email: " . $e->getMessage());
            return false;
        }
    }

    /**
     * ==============================================
     * NUEVAS FUNCIONES PARA RECUPERACIÓN DE CONTRASEÑA
     * ==============================================
     */

    /**
     * Envía email con enlace para restablecer contraseña
     */
    public function sendPasswordResetEmail(User $user, string $resetLink): bool
    {
        $data = [
            'user_name'      => $user->nombre ?? $user->username ?? 'Usuario',
            'user_email'     => $user->email,
            'reset_link'     => $resetLink,
            'expires_in'     => '24 horas',
            'support_contact' => $this->supportEmail,
            'current_date'   => date('d/m/Y H:i'),
            'ip_address'     => $_SERVER['REMOTE_ADDR'] ?? 'No disponible',
            
            // URLs adicionales
            'login_url'      => 'https://tupadelmatch.es/login',
            'faq_url'        => 'https://tupadelmatch.es/ayuda/recuperar-contrasena',
            'security_tips_url' => 'https://tupadelmatch.es/seguridad'
        ];

        // Obtener el nombre completo del usuario
        if (!empty($user->nombre) && !empty($user->apellidos)) {
            $data['user_full_name'] = trim($user->nombre . ' ' . $user->apellidos);
        } else if (!empty($user->fullName)) {
            $data['user_full_name'] = $user->fullName;
        } else {
            $data['user_full_name'] = $data['user_name'];
        }

        // Agregar información de seguridad
        $data['security_tips'] = [
            '1. Nunca compartas tu contraseña',
            '2. Cambia tu contraseña regularmente',
            '3. Usa una combinación de letras, números y símbolos',
            '4. No uses la misma contraseña en múltiples sitios'
        ];

        return $this->sendGeneralNotificationWithTemplate(
            $user->email,
            'password_reset.html',
            $data
        );
    }

    /**
     * Envía email con nueva contraseña generada automáticamente
     */
    public function sendNewPasswordEmail(User $user, string $newPassword): bool
    {
        $data = [
            'user_name'      => $user->nombre ?? $user->username ?? 'Usuario',
            'user_email'     => $user->email,
            'new_password'   => $newPassword,
            'generated_date' => date('d/m/Y H:i'),
            'expires_in'     => 'Nunca (puedes cambiarla cuando quieras)',
            
            // Instrucciones importantes
            'change_password_url' => 'https://tupadelmatch.es/perfil/cambiar-contrasena',
            'login_url'           => 'https://tupadelmatch.es/login',
            'security_center_url' => 'https://tupadelmatch.es/perfil/seguridad',
            
            // Advertencias de seguridad
            'warning_message' => 'Esta contraseña ha sido generada automáticamente. Por seguridad, te recomendamos cambiarla inmediatamente después de iniciar sesión.'
        ];

        // Obtener nombre completo
        if (!empty($user->nombre) && !empty($user->apellidos)) {
            $data['user_full_name'] = trim($user->nombre . ' ' . $user->apellidos);
        } else if (!empty($user->fullName)) {
            $data['user_full_name'] = $user->fullName;
        } else {
            $data['user_full_name'] = $data['user_name'];
        }

        // Pasos recomendados
        $data['recommended_steps'] = [
            '1. Inicia sesión con la contraseña proporcionada',
            '2. Ve a tu perfil > Configuración de seguridad',
            '3. Cambia la contraseña por una personal',
            '4. Activa la autenticación de dos factores (recomendado)'
        ];

        return $this->sendGeneralNotificationWithTemplate(
            $user->email,
            'new_password.html',
            $data
        );
    }

    /**
     * Envía confirmación de cambio de contraseña exitoso
     */
    public function sendPasswordChangedConfirmation(User $user): bool
    {
        $data = [
            'user_name'          => $user->nombre ?? $user->username ?? 'Usuario',
            'user_email'         => $user->email,
            'change_date'        => date('d/m/Y H:i'),
            'ip_address'         => $_SERVER['REMOTE_ADDR'] ?? 'No disponible',
            'device_info'        => $_SERVER['HTTP_USER_AGENT'] ?? 'No disponible',
            
            // Información de seguridad
            'support_contact'    => $this->supportEmail,
            'login_url'          => 'https://tupadelmatch.es/login',
            'security_check_url' => 'https://tupadelmatch.es/perfil/actividad',
            
            // Mensaje de seguridad
            'security_message' => 'Si no reconoces este cambio, por favor contacta inmediatamente con nuestro equipo de soporte.'
        ];

        // Obtener nombre completo
        if (!empty($user->nombre) && !empty($user->apellidos)) {
            $data['user_full_name'] = trim($user->nombre . ' ' . $user->apellidos);
        } else if (!empty($user->fullName)) {
            $data['user_full_name'] = $user->fullName;
        } else {
            $data['user_full_name'] = $data['user_name'];
        }

        return $this->sendGeneralNotificationWithTemplate(
            $user->email,
            'password_changed.html',
            $data
        );
    }

    /**
     * Envía email de bienvenida al nuevo usuario
     * (Ya existe pero la mantengo por si acaso)
     */
    public function sendWelcomeEmail($userEmail, $userName, $password = null)
    {
        $data = [
            'user_name' => $userName,
            'email'     => $userEmail,
            'password'  => $password,
            'login_url' => 'https://tupadelmatch.es/login',
            'app_name'  => $this->appName
        ];

        return $this->sendGeneralNotificationWithTemplate(
            $userEmail, 
            'welcome.html', 
            $data
        );
    }

    /**
     * Método simplificado para enviar email de recuperación desde el controlador
     */
    public function sendPasswordReset(User $user, string $resetToken): bool
    {
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? 'https://admin.tupadelmatch.es';
        $resetLink = $frontendUrl . '/?action=reset-password&token=' . $resetToken;
        
        return $this->sendPasswordResetEmail($user, $resetLink);
    }

    /**
     * ==============================================
     * MÉTODOS AUXILIARES ACTUALIZADOS
     * ==============================================
     */

    private function loadTemplate($templateName, $data)
    {
        // Asegurar que tenga la extensión .html
        if (!str_ends_with($templateName, '.html')) {
            $templateName .= '.html';
        }

        $templatePath = $this->templatesPath . $templateName;
        
        if (file_exists($templatePath)) {
            $content = file_get_contents($templatePath);
            
            // Primero procesar bloques condicionales: {{#key}}...{{/key}}
            // Si la clave NO existe o está vacía/ausente, eliminar el bloque completo
            foreach ($data as $key => $value) {
                // 'players' se renderiza más abajo con renderPlayerItem(); si se
                // procesa aquí, el bloque se vacía y los jugadores desaparecen.
                if ($key === 'players') {
                    continue;
                }

                $pattern = '/\{\{#' . preg_quote($key, '/') . '\}\}(.*?)\{\{\/' . preg_quote($key, '/') . '\}\}/s';
                if (empty($value) || (is_array($value) && empty($value))) {
                    // Eliminar bloque completo
                    $content = preg_replace($pattern, '', $content);
                } else {
                    // Mostrar contenido interno del bloque (sin las etiquetas)
                    $content = preg_replace_callback($pattern, function($matches) {
                        return $matches[1];
                    }, $content);
                }
            }
            
            // Limpiar los bloques condicionales que hayan quedado sin definir.
            // 'players' se excluye: se renderiza después con renderPlayerItem().
            $content = preg_replace('/\{\{#(?!players\})([^}]+)\}\}.*?\{\{\/\1\}\}/s', '', $content);
            
            // Reemplazar variables
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    // Procesar arrays específicos
                    if ($key === 'players' && strpos($content, '{{#players}}') !== false) {
                        $playerContent = '';
                        foreach ($value as $player) {
                            $playerContent .= $this->renderPlayerItem($player);
                        }
                        // Reemplazar bloque completo
                        $pattern = '/\{\{#players\}\}.*?\{\{\/players\}\}/s';
                        $replacement = $playerContent;
                        $content = preg_replace($pattern, $replacement, $content);
                    }
                    // Procesar arrays para security_tips, recommended_steps, etc.
                    elseif (in_array($key, ['security_tips', 'recommended_steps', 'security_options'])) {
                        $listContent = '<ul>';
                        foreach ($value as $item) {
                            if (is_array($item)) {
                                // Para security_options que tiene título, descripción y URL
                                if (isset($item['title'])) {
                                    $listContent .= '<li>';
                                    $listContent .= '<strong>' . htmlspecialchars($item['title']) . '</strong>: ';
                                    $listContent .= htmlspecialchars($item['description'] ?? '');
                                    if (isset($item['url'])) {
                                        $listContent .= ' <a href="' . htmlspecialchars($item['url']) . '">Ver más</a>';
                                    }
                                    $listContent .= '</li>';
                                } else {
                                    $listContent .= '<li>' . htmlspecialchars($item) . '</li>';
                                }
                            } else {
                                $listContent .= '<li>' . htmlspecialchars($item) . '</li>';
                            }
                        }
                        $listContent .= '</ul>';
                        $content = str_replace('{{' . $key . '}}', $listContent, $content);
                    }
                } else {
                    // Bloque de club: llega ya como HTML seguro desde clubEmailData().
                    if ($key === 'club_block') {
                        $content = str_replace('{{club_block}}', (string) $value, $content);
                        continue;
                    }

                    // Reemplazar variables simples
                    $content = str_replace('{{' . $key . '}}', htmlspecialchars($value ?? '', ENT_QUOTES), $content);
                    // También soportar formato sin llaves por si acaso
                    $content = str_replace('$' . $key . '$', htmlspecialchars($value ?? '', ENT_QUOTES), $content);
                }
            }
            
            // Limpiar cualquier variable no reemplazada
            $content = preg_replace('/\{\{[^}]+\}\}/', '', $content);
            
            return $content;
        }
        
        // Si no encuentra el template, crear uno básico
        error_log("Template no encontrado: $templateName. Paths probados: " . $templatePath);
        return $this->createBasicTemplate($templateName, $data);
    }

    private function getSubjectForTemplate($template, $data)
    {
        $subjects = [
            'welcome.html'                      => '¡Bienvenido a ' . $this->appName . '!',
            'jugadorApuntado.html'              => 'Nuevo jugador en tu partido',
            'confirmacionInscripcionPartido.html' => '✅ Inscripción confirmada - ' . $this->appName,
            'reservaPistaCompleta.html'         => '🏟️ Pista completa reservada - ' . $this->appName,
            'partido_completo.html'             => '🎉 ¡Tu partido está completo!',
            'jugador_eliminado.html'            => 'Un jugador ha cancelado su participación',
            'cancelacion_usuario_confirmacion.html' => '✅ Cancelación confirmada - ' . $this->appName,
            'completoBajaPartido.html'          => '🚨 ¡Plaza disponible en partido completo!',
            'recordarPartico.html'              => '⏰ Tu partido empieza pronto - ' . $this->appName,
            'recordatorio_24h.html'             => '⏰ Recordatorio: Tu partido de pádel mañana',
            'invitacionPrivada.html'            => '🎯 Invitación a partido privado',
            'reviewPartido.html'                => '🏆 ¿Cómo te fue el partido?',
            
            'password_reset.html'               => 'Restablece tu contraseña de ' . $this->appName,
            'new_password.html'                 => 'Tu nueva contraseña de ' . $this->appName,
            'password_changed.html'             => 'Confirmación de cambio de contraseña - ' . $this->appName
        ];

        if (isset($subjects[$template])) {
            return $subjects[$template];
        }
        
        if (isset($data['user_name'])) {
            return 'Hola ' . $data['user_name'] . ' - Notificación de ' . $this->appName;
        }
        
        return 'Notificación de ' . $this->appName;
    }

    /**
     * ==============================================
     * MÉTODOS EXISTENTES (se mantienen igual)
     * ==============================================
     */

    /**
     * Obtener el número real de la pista (no el ID)
     * Consulta la tabla pistas vía la relación pistaDetalle del partido
     */
    /**
     * URL pública de la foto de un jugador. Las rutas vienen en dos formatos:
     * "/uploads/profiles/..." (API) y "uploads/imagenes/usuarios/..." (panel).
     */
    private function urlFotoUsuario($imagePath): string
    {
        $ruta = trim((string) $imagePath);
        if ($ruta === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $ruta)) {
            return $ruta;
        }

        $base = str_starts_with($ruta, '/')
            ? 'https://api.tupadelmatch.es'
            : 'https://admin.tupadelmatch.es/';

        return rtrim($base, '/') . '/' . ltrim($ruta, '/');
    }

    /**
     * Datos completos del club donde se juega el partido, listos para el email.
     * Devuelve los campos sueltos y un bloque HTML ya montado ({{club_block}}).
     */
    private function clubEmailData($partido): array
    {
        $club = $partido->club;

        // Muchos partidos no tienen club asignado: usamos el club activo.
        if (!$club) {
            $club = \PadelClub\Models\Club::where('activo', 1)->orderBy('id')->first();
        }

        $nombre      = trim((string) ($club->nombre ?? ''));
        $direccion   = trim((string) ($club->direccion ?? ''));
        $direccion   = trim(preg_replace('/\s*[\r\n]+\s*/', ', ', $direccion), ', ');
        $telefono    = trim((string) ($club->telefono ?? ''));
        $email       = trim((string) ($club->email ?? ''));
        $responsable = trim((string) ($club->responsable ?? ''));
        $logo        = trim((string) ($club->url_logo ?? ''));

        if ($logo !== '' && !preg_match('#^https?://#i', $logo)) {
            $logo = 'https://admin.tupadelmatch.es/' . ltrim($logo, '/');
        }

        $esc = function ($valor) {
            return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
        };

        $filas = '';
        if ($nombre !== '') {
            $filas .= '<p style="margin:0 0 4px;"><strong>🏟️ Club:</strong> ' . $esc($nombre) . '</p>';
        }
        if ($direccion !== '') {
            $filas .= '<p style="margin:0 0 4px;"><strong>📍 Dirección:</strong> ' . $esc($direccion) . '</p>';
        }
        if ($telefono !== '') {
            $filas .= '<p style="margin:0 0 4px;"><strong>📞 Teléfono:</strong> ' . $esc($telefono) . '</p>';
        }
        if ($email !== '') {
            $filas .= '<p style="margin:0 0 4px;"><strong>✉️ Email:</strong> '
                . '<a href="mailto:' . $esc($email) . '" style="color:#05496a;">' . $esc($email) . '</a></p>';
        }
        if ($responsable !== '') {
            $filas .= '<p style="margin:0;"><strong>👤 Responsable:</strong> ' . $esc($responsable) . '</p>';
        }

        if ($filas === '') {
            $filas = '<p style="margin:0;">Datos del club no disponibles.</p>';
        }

        $logoHtml = $logo !== ''
            ? '<img src="' . $esc($logo) . '" alt="' . $esc($nombre) . '" style="max-height:56px;max-width:160px;display:block;margin-bottom:8px;">'
            : '';

        $bloque = '<div style="margin:16px 0;padding:12px 14px;background:#f8f8f6;border-left:4px solid #05496a;border-radius:8px;text-align:left;font-size:14px;color:#2c3e50;">'
            . $logoHtml . $filas . '</div>';

        return [
            'club_name'        => $nombre,
            'club_address'     => $direccion,
            'club_phone'       => $telefono,
            'club_email'       => $email,
            'club_responsable' => $responsable,
            'club_block'       => $bloque,
        ];
    }

    private function getCourtName($partido)
    {
        try {
            if (!empty($partido->pista)) {
                $pista = \PadelClub\Models\Pista::find($partido->pista);
                if ($pista && $pista->numero !== null && $pista->numero !== '') {
                    return (int) $pista->numero;
                }
            }
        } catch (\Exception $e) {
            error_log("getCourtName error: " . $e->getMessage());
        }
        return $partido->pista;
    }

    public function sendPlayerJoinedNotification($partido, $jugador, $organizadorEmail)
    {
        if (!$this->aceptaNotificacionesEmail($organizadorEmail)) {
            return true;
        }

        $jugadores = $partido->jugadoresConfirmados()->with('usuario')->get()->map(function ($insc) {
            return [
                'name'        => $insc->usuario->fullName ?? $insc->usuario->username,
                'skill_level' => $insc->usuario->categoria ?? 'N/A',
                'phone'       => $insc->usuario->phone ?? 'No disponible',
                'image'       => $this->urlFotoUsuario($insc->usuario->imagePath ?? ''),
                'initials'    => $this->getInitials($insc->usuario->fullName ?? $insc->usuario->username),
            ];
        })->toArray();

        $data = [
            'player_name'       => $jugador->fullName ?? $jugador->username,
            'organizer_name'    => $organizadorEmail,
            'players'           => $jugadores,
            'match_date'        => $partido->fecha->format('d/m/Y'),
            'match_time'        => $partido->hora,
            'court_name'        => $this->getCourtName($partido),
            'court_address'     => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'skill_level'       => $partido->categoria,
            'price'             => $partido->precio_individual,
            'current_players'   => $partido->jugadoresConfirmados()->count(),
            'max_players'       => $partido->tipo === 'individual' ? 2 : 4,
            'match_details_url' => 'https://tupadelmatch.es/partido/' . $partido->id
        ];
        $data = array_merge($data, $this->clubEmailData($partido));

        return $this->sendGeneralNotificationWithTemplate(
            $organizadorEmail,
            'jugadorApuntado.html',
            $data
        );
    }

    /**
     * Notificar a todos los jugadores cuando un partido se completa
     */
    public function sendMatchFullNotification($partido, $jugadores)
    {
        $jugadoresArray = $jugadores->map(function($user) {
            return [
                'name'        => $user->fullName ?? $user->username,
                'skill_level' => $user->categoria ?? 'N/A',
                'phone'       => $user->phone ?? 'No disponible',
                'image'       => $this->urlFotoUsuario($user->imagePath ?? ''),
                'initials'    => $this->getInitials($user->fullName ?? $user->username)
            ];
        })->toArray();

        $baseData = [
            'match_date'    => $partido->fecha->format('d/m/Y'),
            'match_time'    => $partido->hora,
            'court_name'    => $this->getCourtName($partido),
            'court_address' => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'club_phone'    => $partido->club ? $partido->club->telefono : 'No disponible',
            'skill_level'   => $partido->categoria,
            'price'         => number_format($partido->precio_individual, 2) . '€',
            'total_players' => count($jugadoresArray),
            'max_players'   => $partido->tipo === 'individual' ? 2 : 4,
            'players'       => $jugadoresArray,
        ];
        $baseData = array_merge($baseData, $this->clubEmailData($partido));

        $success = true;
        foreach ($jugadores as $jugador) {
            if (!$this->aceptaNotificacionesEmail($jugador)) {
                continue;
            }

            $data = $baseData;
            $data['player_name'] = $jugador->fullName ?? $jugador->username;
            $result = $this->sendGeneralNotificationWithTemplate(
                $jugador->email,
                'partido_completo.html',
                $data
            );
            if (!$result) $success = false;
        }

        return $success;
    }

    /**
     * Notificar al organizador cuando un jugador se da de baja
     */
    public function sendPlayerLeftNotification($partido, $jugador, $organizadorEmail)
    {
        if (!$this->aceptaNotificacionesEmail($organizadorEmail)) {
            return true;
        }

        $organizador = $partido->creador;

        $data = [
            'organizer_name'    => $organizador->fullName ?? $organizador->username ?? 'Organizador',
            'player_name'       => $jugador->fullName ?? $jugador->username,
            'match_date'        => $partido->fecha->format('d/m/Y'),
            'match_time'        => $partido->hora,
            'court_name'        => $this->getCourtName($partido),
            'court_address'     => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'price'             => number_format($partido->precio_individual, 2) . '€',
            'available_spots'   => $partido->plazas_disponibles,
            'cancellation_date' => date('d/m/Y'),
            'cancellation_time' => date('H:i'),
            'match_details_url' => 'https://tupadelmatch.es/partido/' . $partido->id,
        ];
        $data = array_merge($data, $this->clubEmailData($partido));

        return $this->sendGeneralNotificationWithTemplate(
            $organizadorEmail,
            'jugador_eliminado.html',
            $data
        );
    }

    /**
     * Enviar confirmación al usuario que cancela su inscripción
     */
    public function sendCancellationConfirmationToUser($partido, $usuario, $inscripcion)
    {
        if (!$this->aceptaNotificacionesEmail($usuario)) {
            return true;
        }

        $data = [
            'player_name'        => $usuario->nombre ?? $usuario->username,
            'cancellation_code'  => 'CAN-' . str_pad($inscripcion->id, 6, '0', STR_PAD_LEFT),
            'match_date'         => $partido->fecha->format('d/m/Y'),
            'match_time'         => $partido->hora,
            'court_name'         => $this->getCourtName($partido),
            'court_address'      => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'price'              => number_format($partido->precio_individual, 2) . '€',
            'skill_level'        => $partido->categoria,
            'cancellation_policy' => 'Cancelación gratuita hasta 24h antes del partido',
            'penalty_applied'    => null,
            'cancellation_date'  => date('d/m/Y H:i'),
        ];
        $data = array_merge($data, $this->clubEmailData($partido));

        return $this->sendGeneralNotificationWithTemplate(
            $usuario->email,
            'cancelacion_usuario_confirmacion.html',
            $data
        );
    }

    /**
     * Notificar a jugadores cuando se libera una plaza en partido completo
     */
    public function sendSpotAvailableNotification($partido, $jugadorQueSeBaja, $jugadoresEnEspera)
    {
        $baseData = [
            'match_date'         => $partido->fecha->format('d/m/Y'),
            'match_time'         => $partido->hora,
            'court_name'         => $this->getCourtName($partido),
            'court_address'      => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'price'              => number_format($partido->precio_individual, 2),
            'skill_level'        => $partido->categoria,
            'current_players'    => $partido->jugadoresConfirmados()->count(),
            'max_players'        => $partido->tipo === 'individual' ? 2 : 4,
            'quick_join_url'     => 'https://tupadelmatch.es/partido/' . $partido->id,
            'expiration_time'    => date('H:i', strtotime('+2 hours')),
            'available_matches_url' => 'https://tupadelmatch.es/partidos',
            'left_player_name'      => $jugadorQueSeBaja->fullName ?? $jugadorQueSeBaja->username ?? 'Un jugador',
        ];
        $baseData = array_merge($baseData, $this->clubEmailData($partido));

        $success = true;
        foreach ($jugadoresEnEspera as $jugador) {
            if (!$this->aceptaNotificacionesEmail($jugador)) {
                continue;
            }

            $data = $baseData;
            $data['player_name'] = $jugador->fullName ?? $jugador->username;
            $result = $this->sendGeneralNotificationWithTemplate(
                $jugador->email,
                'completoBajaPartido.html',
                $data
            );
            if (!$result) $success = false;
        }

        return $success;
    }

    /**
     * Confirmación para quien reserva la pista entera (tipoReserva completo).
     * Se envía en lugar de la confirmación normal de inscripción.
     */
    public function sendFullCourtConfirmation($partido, $usuario, $inscripcion)
    {
        if (!$this->aceptaNotificacionesEmail($usuario)) {
            return true;
        }

        $data = [
            'player_name'      => $usuario->nombre ?? $usuario->fullName ?? $usuario->username,
            'reservation_code' => 'PIS-' . str_pad($inscripcion->id, 6, '0', STR_PAD_LEFT),
            'match_date'       => $partido->fecha->format('d/m/Y'),
            'match_time'       => $partido->hora,
            'duration'         => (int) $partido->duracion,
            'court_name'       => $this->getCourtName($partido),
            'price_court'      => number_format((float) ($partido->precio_pista_completa ?? 0), 2) . '€',
        ];
        $data = array_merge($data, $this->clubEmailData($partido));

        return $this->sendGeneralNotificationWithTemplate(
            $usuario->email,
            'reservaPistaCompleta.html',
            $data
        );
    }


    /**
     * Recordatorio del partido de mañana a los jugadores confirmados.
     * Devuelve cuántos correos se enviaron.
     */
    public function sendMatchReminder($partido, $jugadores): int
    {
        $enviados = 0;

        $base = [
            'match_date'       => $partido->fecha->format('d/m/Y'),
            'match_time'       => $partido->hora,
            'court_name'       => $this->getCourtName($partido),
            'price'            => number_format((float) $partido->precio_individual, 2) . '€',
            'organizer_name'   => $partido->creador->fullName ?? $partido->creador->username ?? 'Organizador',
            'organizer_phone'  => $partido->creador->phone ?? 'No disponible',
        ];
        $base = array_merge($base, $this->clubEmailData($partido));

        foreach ($jugadores as $jugador) {
            if (!$this->aceptaNotificacionesEmail($jugador) || empty($jugador->email)) {
                continue;
            }

            $data = $base;
            $data['player_name'] = $jugador->fullName ?? $jugador->username;

            if ($this->sendGeneralNotificationWithTemplate($jugador->email, 'recordarPartico.html', $data)) {
                $enviados++;
            }
        }

        return $enviados;
    }

    public function sendPlayerConfirmationEmail($partido, $usuario, $inscripcion)
    {
        if (!$this->aceptaNotificacionesEmail($usuario)) {
            return true;
        }

        // Obtener lista de jugadores confirmados
        $jugadores = $partido->jugadoresConfirmados()
            ->with('usuario')
            ->get()
            ->map(function($insc) {
                return [
                    'name'        => $insc->usuario->fullName ?? $insc->usuario->username,
                    'skill_level' => $insc->usuario->categoria ?? 'N/A',
                    'phone'       => $insc->usuario->phone ?? 'No disponible',
                    'image'       => $this->urlFotoUsuario($insc->usuario->imagePath ?? ''),
                    'initials'    => $this->getInitials($insc->usuario->fullName ?? $insc->usuario->username)
                ];
            })
            ->toArray();
        
        $data = [
            'player_name'       => $usuario->nombre ?? $usuario->username,
            'inscription_id'    => $inscripcion->id,
            'reservation_code'  => 'RES-' . str_pad($inscripcion->id, 6, '0', STR_PAD_LEFT),
            'confirmation_date' => date('d/m/Y H:i'),
            
            'match_date'      => $partido->fecha->format('d/m/Y'),
            'match_time'      => $partido->hora,
            'court_name'      => $this->getCourtName($partido),
            'court_address'   => $partido->club ? $partido->club->direccion : 'Dirección no disponible',
            'club_phone'      => $partido->club ? $partido->club->telefono : 'No disponible',
            'skill_level'     => $partido->categoria,
            'price'           => number_format($partido->precio_individual, 2) . '€',
            'current_players' => $partido->jugadoresConfirmados()->count(),
            'max_players'     => $partido->tipo === 'individual' ? 2 : 4,
            
            'organizer_name'  => $partido->creador->fullName ?? 'Organizador',
            'organizer_phone' => $partido->creador->phone ?? 'No disponible',
            
            'players' => $jugadores,
            
            'match_details_url' => 'https://tupadelmatch.es/partido/' . $partido->id,
            'calendar_url'      => 'https://tupadelmatch.es/partido/' . $partido->id . '/calendar',
            'share_url'         => 'https://tupadelmatch.es/partido/' . $partido->id . '/share',
        ];
        $data = array_merge($data, $this->clubEmailData($partido));
        
        return $this->sendGeneralNotificationWithTemplate(
            $usuario->email,
            'confirmacionInscripcionPartido.html',
            $data
        );
    }

    /**
     * Renderiza un item de jugador para el template (soporte para {{#players}}...{{/players}})
     */
    private function renderPlayerItem($player)
    {
        $nombre = htmlspecialchars($player['name'] ?? 'Jugador', ENT_QUOTES, 'UTF-8');
        $nivel  = htmlspecialchars(ucfirst($player['skill_level'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $foto   = trim((string) ($player['image'] ?? ''));
        if ($foto === '') {
            $foto = $this->logoUrl; // sin foto: logo de Padel Match
        }
        $foto = htmlspecialchars($foto, ENT_QUOTES, 'UTF-8');

        return '<table role="presentation" class="player-item" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-bottom:1px solid #edf1f2;">'
            . '<tr>'
            . '<td width="44" style="padding:7px 6px 7px 10px;vertical-align:middle;">'
            . '<img src="' . $foto . '" width="32" height="32" alt="' . $nombre . '" '
            . 'style="display:block;width:32px;height:32px;border-radius:16px;object-fit:cover;background:#e3f8fc;border:1px solid #e2e8ea;">'
            . '</td>'
            . '<td style="padding:7px 10px 7px 2px;vertical-align:middle;font-size:13px;color:#2c3e50;">'
            . '<strong>' . $nombre . '</strong><br>'
            . '<span style="font-size:11.5px;color:#7f8c8d;">Nivel ' . $nivel . '</span>'
            . '</td>'
            . '</tr></table>';
    }

    /**
     * Genera un token para cancelar inscripción
     */
    private function generatePlainText($htmlContent)
    {
        // Fuera head/estilos: antes el texto plano empezaba con todo el CSS.
        $html = preg_replace('/<head\b.*?<\/head>/is', '', $htmlContent);
        $html = preg_replace('/<style\b.*?<\/style>/is', '', $html);
        $html = preg_replace('/<script\b.*?<\/script>/is', '', $html);

        // Convertir la estructura en saltos de línea legibles.
        $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $html = preg_replace('/<\/t[dh]>/i', '  ', $html);
        $html = preg_replace('/<\/(p|div|tr|h1|h2|h3|li|table|ul|ol)>/i', "\n", $html);

        $plain = strip_tags($html);
        $plain = html_entity_decode($plain, ENT_QUOTES, 'UTF-8');
        $plain = preg_replace('/[ \t]+/', ' ', $plain);
        $plain = preg_replace('/ *\n */', "\n", $plain);
        $plain = preg_replace('/\n{3,}/', "\n\n", $plain);

        return trim($plain);
    }

    private function getInitials($name)
    {
        $parts = explode(' ', $name);
        $initials = '';
        
        if (count($parts) >= 2) {
            $initials = strtoupper(substr($parts[0], 0, 1) . substr($parts[1], 0, 1));
        } else {
            $initials = strtoupper(substr($name, 0, 2));
        }
        
        return $initials;
    }

    private function createBasicTemplate($templateName, $data)
    {
        $subject = $this->getSubjectForTemplate($templateName, $data);
        
        $html = '<!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <title>' . htmlspecialchars($subject) . '</title>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background-color: #4CAF50; color: white; padding: 20px; text-align: center; }
                .content { padding: 30px; background-color: #f9f9f9; }
                .footer { text-align: center; padding: 20px; color: #666; font-size: 12px; }
            </style>
        </head>
        <body>
            <div class="container">
                <div class="header">
                    <h1>' . htmlspecialchars($subject) . '</h1>
                </div>
                
                <div class="content">';
        
        foreach ($data as $key => $value) {
            if (!is_array($value) && !in_array($key, ['app_name', 'support_email', 'current_year'])) {
                $html .= '<p><strong>' . htmlspecialchars($key) . ':</strong> ' . htmlspecialchars($value) . '</p>';
            }
        }
        
        $html .= '
                </div>
                
                <div class="footer">
                    <p>Este es un email automático de ' . htmlspecialchars($data['app_name'] ?? 'TuPadelMatch') . '.</p>
                    <p>&copy; ' . ($data['current_year'] ?? date('Y')) . ' ' . htmlspecialchars($data['app_name'] ?? 'TuPadelMatch') . '. Todos los derechos reservados.</p>
                </div>
            </div>
        </body>
        </html>';
        
        return $html;
    }

    /**
     * Envía un mensaje del formulario de Ayuda y Soporte.
     */
    public function sendSupportMessage(string $to, string $fromEmail, string $message): bool
    {
        $this->mailer->clearAllRecipients();
        $this->mailer->clearReplyTos();
        $this->mailer->addAddress($to);
        $this->mailer->addReplyTo($fromEmail);

        $this->mailer->Subject = 'Soporte app - ' . $fromEmail;
        $this->mailer->isHTML(true);
        $this->mailer->Body = '
            <h2>Nuevo mensaje de soporte</h2>
            <p><strong>De:</strong> ' . htmlspecialchars($fromEmail) . '</p>
            <p>' . nl2br(htmlspecialchars($message)) . '</p>';
        $this->mailer->AltBody = "De: {$fromEmail}\n\n{$message}";

        return $this->mailer->send();
    }
}
