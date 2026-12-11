<?php
use Slim\App;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use PadelClub\Controllers\AuthController;
use PadelClub\Controllers\PasswordResetController;
use PadelClub\Controllers\SystemController;
use PadelClub\Controllers\PartidoController;
use PadelClub\Controllers\LigaController;
use PadelClub\Controllers\SurveyController;
use PadelClub\Controllers\AdminController;
use PadelClub\Controllers\SupportController;
use PadelClub\Controllers\ComunicacionController;
use PadelClub\Controllers\FanaticController;
use PadelClub\Controllers\LigaHeadController;
use PadelClub\Controllers\JugadorController;
use PadelClub\Middleware\AuthMiddleware;

return function (App $app) {
    // Rutas del sistema (públicas)
    $app->get('/version', [SystemController::class, 'getVersion']);
    $app->get('/health', [SystemController::class, 'healthCheck']);

    // Comunicaciones del club (banner de la app)
    $app->get('/comunicaciones', [ComunicacionController::class, 'index'])
        ->add(new AuthMiddleware());

    // Ficha pública de un jugador (perfil y estadísticas)
    $app->get('/jugadores/{id:[0-9]+}', [JugadorController::class, 'perfil'])->add(new AuthMiddleware());

    // LIGA HEAD (liga por parejas, todos contra todos)
    $app->get('/liga-head', [LigaHeadController::class, 'index'])->add(new AuthMiddleware());
    $app->post('/liga-head', [LigaHeadController::class, 'crear'])->add(new AuthMiddleware());
    $app->get('/liga-head/{id:[0-9]+}', [LigaHeadController::class, 'detalle'])->add(new AuthMiddleware());
    $app->post('/liga-head/{id:[0-9]+}/inscribir', [LigaHeadController::class, 'inscribir'])->add(new AuthMiddleware());
    $app->get('/liga-head/partidos', [LigaHeadController::class, 'partidosConFecha'])->add(new AuthMiddleware());

    $app->get('/liga-head/{id:[0-9]+}/calendario', [LigaHeadController::class, 'calendario'])->add(new AuthMiddleware());
    $app->get('/liga-head/{id:[0-9]+}/clasificacion', [LigaHeadController::class, 'clasificacion'])->add(new AuthMiddleware());
    $app->get('/liga-head/{id:[0-9]+}/parejas', [LigaHeadController::class, 'parejas'])->add(new AuthMiddleware());
    $app->get('/liga-head/{id:[0-9]+}/companeros', [LigaHeadController::class, 'companeros'])->add(new AuthMiddleware());
    $app->post('/liga-head/{id:[0-9]+}/generar', [LigaHeadController::class, 'generar'])->add(new AuthMiddleware());
    $app->post('/liga-head/partidos/{id:[0-9]+}/resultado', [LigaHeadController::class, 'proponerResultado'])->add(new AuthMiddleware());
    $app->post('/liga-head/partidos/{id:[0-9]+}/validar', [LigaHeadController::class, 'validarResultado'])->add(new AuthMiddleware());
    $app->post('/liga-head/partidos/{id:[0-9]+}/confirmar', [LigaHeadController::class, 'confirmarResultado'])->add(new AuthMiddleware());
    $app->post('/liga-head/parejas/{id:[0-9]+}/estado', [LigaHeadController::class, 'cambiarEstadoPareja'])->add(new AuthMiddleware());
    $app->post('/liga-head/{id:[0-9]+}/grupos', [LigaHeadController::class, 'crearGrupos'])->add(new AuthMiddleware());
    $app->post('/liga-head/parejas/{id:[0-9]+}/grupo', [LigaHeadController::class, 'moverParejaGrupo'])->add(new AuthMiddleware());
    // Cuadro clasificatorio: resultado por los jugadores (con validación del rival) y por el club.
    $app->post('/liga-head/{id:[0-9]+}/cuadro/resultado', [LigaHeadController::class, 'proponerResultadoCuadro'])->add(new AuthMiddleware());
    $app->post('/liga-head/{id:[0-9]+}/cuadro/validar', [LigaHeadController::class, 'validarResultadoCuadro'])->add(new AuthMiddleware());
    $app->post('/liga-head/{id:[0-9]+}/cuadro/club', [LigaHeadController::class, 'ponerResultadoCuadroClub'])->add(new AuthMiddleware());

    // Ayuda y soporte
    $app->get('/soporte', [SupportController::class, 'info']);
    $app->post('/soporte/contacto', [SupportController::class, 'contacto'])->add(new AuthMiddleware());
    
    // Endpoint de debug temporal
    $app->get('/debug-headers', function (Request $request, Response $response) {
        $headers = $request->getHeaders();
        
        $response->getBody()->write(json_encode([
            'success' => true,
            'headers' => $headers,
            'authorization_header' => $request->getHeaderLine('Authorization'),
            'server_vars' => [
                'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? 'No definido',
                'REDIRECT_HTTP_AUTHORIZATION' => $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? 'No definido'
            ]
        ], JSON_PRETTY_PRINT));
        
        return $response->withHeader('Content-Type', 'application/json');
    });
    
    // Rutas de autenticación (públicas)
    $app->post('/auth/google', [AuthController::class, 'loginWithGoogle']);
    $app->post('/auth/register', [AuthController::class, 'register']);
    $app->post('/auth/login', [AuthController::class, 'login']);

    // Recuperación de contraseña
    $app->post('/auth/forgot-password', [PasswordResetController::class, 'requestReset']);
    $app->post('/auth/validate-reset-token', [PasswordResetController::class, 'validateToken']);
    $app->post('/auth/reset-password', [PasswordResetController::class, 'resetPassword']);
    $app->post('/auth/send-new-password', [PasswordResetController::class, 'sendNewPassword']);

    // Opcional: Endpoint para probar emails
    $app->post('/auth/test-email', [PasswordResetController::class, 'testEmail']);

    // Opcional: Envío masivo
    $app->post('/auth/send-new-password-multiple', [PasswordResetController::class, 'sendNewPasswordToMultiple']);
    
    // Rutas protegidas - Partidos
    $app->get('/partidos', [PartidoController::class, 'listarPartidos'])->add(new AuthMiddleware());
    $app->get('/mis_partidos', [PartidoController::class, 'listarMisPartidos'])->add(new AuthMiddleware());
    $app->get('/misProximosPartidos', [PartidoController::class, 'listarPartidosProximos'])->add(new AuthMiddleware());

    // FANATIC
    $app->get('/fanatic', [FanaticController::class, 'index'])->add(new AuthMiddleware());
    $app->get('/fanatic/evaluaciones', [FanaticController::class, 'misEvaluaciones'])->add(new AuthMiddleware());
    $app->get('/fanatic/{id}', [FanaticController::class, 'detalle'])->add(new AuthMiddleware());
    $app->post('/fanatic/registro', [FanaticController::class, 'registrar'])->add(new AuthMiddleware());
        
    $app->get('/partidos/{id}', [PartidoController::class, 'obtenerPartido'])
        ->add(new AuthMiddleware());
        
    $app->post('/partidos', [PartidoController::class, 'crearPartido'])
        ->add(new AuthMiddleware());
        
    $app->post('/partidos/{id}/inscribirse', [PartidoController::class, 'inscribirsePartido'])
        ->add(new AuthMiddleware());
        
    $app->delete('/partidos/{id}/inscripcion', [PartidoController::class, 'cancelarInscripcion'])
        ->add(new AuthMiddleware());
        
    $app->get('/mis-inscripciones', [PartidoController::class, 'misInscripciones'])
        ->add(new AuthMiddleware());
    
    // Rutas de perfil (protegidas)
    $app->get('/auth/user', [AuthController::class, 'validateToken'])->add(new AuthMiddleware());
    $app->get('/auth/profile', [AuthController::class, 'getProfile'])->add(new AuthMiddleware());
        
    $app->put('/auth/profile', [AuthController::class, 'updateProfile'])->add(new AuthMiddleware());
    $app->put('/auth/encuesta', [AuthController::class, 'updateEncuesta'])->add(new AuthMiddleware());
    $app->delete('/auth/account', [AuthController::class, 'deleteAccount'])->add(new AuthMiddleware());
        
    // Ruta de bienvenida (CORREGIDA)
    $app->get('/', function (Request $request, Response $response) {
        $response->getBody()->write(json_encode([
            'message' => 'Bienvenido a la API del Club de Pádel',
            'version' => '1.0.0',
            'endpoints' => [
                // ... endpoints existentes ...
                'survey' => [
                    'POST /api/leveling-survey' => 'Enviar encuesta de nivelación (protegido)',
                    'GET /api/leveling-survey' => 'Obtener encuesta del usuario (protegido)',
                    'POST /api/update-user-level' => 'Actualizar nivel del usuario (protegido)',
                    'GET /api/leveling-stats' => 'Obtener estadísticas de nivelación (protegido)'
                ]
            ],
            'timestamp' => date('Y-m-d H:i:s')
        ]));
        
        return $response->withHeader('Content-Type', 'application/json');
    });

    // Resultados de partidos
    $app->post('/partidosLiga/{id}/resultados', [LigaController::class, 'guardarResultados'])->add(new AuthMiddleware());
    $app->get('/partidosLiga/pendientes-resultados', [LigaController::class, 'obtenerPartidosPendientesResultados'])->add(new AuthMiddleware());
    
    // Ranking y estadísticas
    $app->get('/ligas/{codLiga}/ranking', [LigaController::class, 'obtenerRankingLiga'])->add(new AuthMiddleware());
    $app->get('/ligas/{codLiga}/estadisticas[/{usuarioId}]', [LigaController::class, 'obtenerEstadisticasJugador'])->add(new AuthMiddleware());
    $app->get('/ligas/{codLiga}/ultimos-partidos', [LigaController::class, 'obtenerUltimosPartidosLiga'])->add(new AuthMiddleware());

    // Rutas de encuesta de nivelación
    $app->post('/api/leveling-survey', [SurveyController::class, 'submitSurvey'])->add(new AuthMiddleware());
    $app->get('/api/leveling-survey', [SurveyController::class, 'getUserSurvey'])->add(new AuthMiddleware());
    $app->post('/api/update-user-level', [SurveyController::class, 'updateUserLevel'])->add(new AuthMiddleware());
    $app->get('/api/leveling-stats', [SurveyController::class, 'getLevelingStats'])->add(new AuthMiddleware());

    $app->put('/auth/update', [AuthController::class, 'updateUserField'])->add(new AuthMiddleware());

    // Rutas de perfil y configuración
    // $app->put('/auth/profile', [AuthController::class, 'updateProfile'])->add(new AuthMiddleware());
    $app->put('/auth/info', [AuthController::class, 'updateUserInfo'])->add(new AuthMiddleware());
    $app->put('/auth/password', [AuthController::class, 'changePassword'])->add(new AuthMiddleware());
    $app->post('/usauther/upload-image', [AuthController::class, 'uploadProfileImage'])->add(new AuthMiddleware());

    // Ruta para actualizar campo específico (que ya tienes)
    $app->put('/auth/field', [AuthController::class, 'updateUserField'])->add(new AuthMiddleware());

    // ==================== RUTAS DE ADMINISTRACIÓN ====================
    $app->get('/admin/users', [AdminController::class, 'listUsers'])->add(new AuthMiddleware());
    $app->get('/admin/users/search', [AdminController::class, 'searchUsers'])->add(new AuthMiddleware());
    $app->get('/admin/users/{id}', [AdminController::class, 'getUser'])->add(new AuthMiddleware());
    $app->put('/admin/users/{id}', [AdminController::class, 'updateUser'])->add(new AuthMiddleware());
    $app->put('/admin/users/{id}/password', [AdminController::class, 'changeUserPassword'])->add(new AuthMiddleware());
};