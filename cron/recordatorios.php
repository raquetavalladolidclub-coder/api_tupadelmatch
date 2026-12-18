<?php
/**
 * Recordatorio del partido: envía el correo una hora antes de que empiece,
 * una sola vez por partido.
 *
 * Pensado para ejecutarse cada 15 minutos desde Plesk o cron:
 *   php /var/www/vhosts/tupadelmatch.es/api.tupadelmatch.es/cron/recordatorios.php
 *
 * No repite envíos: marca el partido con recordatorio_enviado.
 */
date_default_timezone_set('Europe/Madrid');

require __DIR__ . '/../vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
require __DIR__ . '/../config/database.php';

use PadelClub\Models\Partido;
use PadelClub\Services\NotificationService;

$servicio = new NotificationService();
$ahora = time();
$limite = $ahora + 3600;
$hoy = date('Y-m-d', $ahora);
$manana = date('Y-m-d', $ahora + 86400);

$partidos = Partido::whereIn('fecha', [$hoy, $manana])
    ->where('recordatorio_enviado', 0)
    ->whereNotIn('estado', ['cancelado', 'finalizado'])
    ->get()
    ->filter(function ($partido) use ($ahora, $limite) {
        $inicio = strtotime($partido->fecha->format('Y-m-d') . ' ' . $partido->hora);
        return $inicio >= $ahora && $inicio <= $limite;
    })
    ->values();

echo 'Recordatorios (próxima hora, ' . date('d/m/Y H:i', $ahora) . '): ' . $partidos->count() . " partido(s)\n";

foreach ($partidos as $partido) {
    $jugadores = $partido->jugadoresConfirmados()->with('usuario')->get()->pluck('usuario');
    if ($jugadores->isEmpty()) {
        Partido::where('id', $partido->id)->update([
            'recordatorio_enviado'    => 1,
            'recordatorio_enviado_at' => date('Y-m-d H:i:s'),
        ]);
        echo '  · partido ' . $partido->id . ": sin jugadores, se marca para no repetir\n";
        continue;
    }

    $enviados = $servicio->sendMatchReminder($partido, $jugadores);

    Partido::where('id', $partido->id)->update([
        'recordatorio_enviado'    => 1,
        'recordatorio_enviado_at' => date('Y-m-d H:i:s'),
    ]);

    echo '  · partido ' . $partido->id . ': ' . $enviados . ' correo(s) de ' . $jugadores->count() . " jugador(es)\n";
}

echo "Fin.\n";
