<?php

namespace PadelClub\Controllers;

use PadelClub\Models\LigaHead;
use PadelClub\Models\LigaHeadCategoria;
use PadelClub\Models\LigaHeadCuadro;
use PadelClub\Models\LigaHeadGrupo;
use PadelClub\Models\LigaHeadJornada;
use PadelClub\Models\LigaHeadPartido;
use PadelClub\Models\LigaHeadPareja;
use PadelClub\Models\LigaHeadSet;
use PadelClub\Models\User;
use PadelClub\Services\LigaHeadService;
use PadelClub\Services\PushNotifier;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * LIGA HEAD: liga por parejas, todos contra todos, una jornada por semana.
 */
class LigaHeadController
{
    private $service;
    private $push;

    public function __construct()
    {
        $this->service = new LigaHeadService();
        $this->push = new PushNotifier();
    }

    // ------------------------------------------------------------------
    // App
    // ------------------------------------------------------------------

    /** Ligas visibles para el jugador (con su estado de inscripción). */
    public function index(Request $request, Response $response)
    {
        $userId = $request->getAttribute('user_id');
        $params = $request->getQueryParams();

        $query = LigaHead::query()
            ->whereIn('estado', ['inscripcion', 'cerrada', 'en_curso', 'finalizada'])
            ->orderByDesc('inscripcion_desde');

        if (!empty($params['categoria'])) {
            $cat = strtolower(trim($params['categoria']));
            $query->where(function ($q) use ($cat) {
                $q->where('categoria', $cat)
                  ->orWhereHas('categorias', fn ($sub) => $sub->where('categoria', $cat));
            });
        }
        if (!empty($params['genero'])) {
            $query->where('genero', strtolower(trim($params['genero'])));
        }

        $ligas = $query->get()->map(function (LigaHead $liga) use ($userId) {
            return $this->formatearLiga($liga, $userId);
        })->values();

        return $this->successResponse($response, ['ligas' => $ligas]);
    }

    /** Detalle de la liga: jornadas, parejas y clasificación. */
    public function detalle(Request $request, Response $response, $args)
    {
        $userId = $request->getAttribute('user_id');
        $liga = LigaHead::find((int) $args['id']);

        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $pareja = $liga->parejaDe($userId);

        $categoria = $this->categoriaSolicitada($request, $liga);

        $parejas = $liga->parejas()->with(['jugador1', 'jugador2'])
            ->where('categoria', $categoria)
            ->whereIn('estado', ['confirmada', 'pendiente'])
            ->orderBy('grupo')->orderBy('id')->get();

        // Los teléfonos solo viajan al jugador en el detalle de sus partidos
        // (calendario/resultados), nunca en el listado general.
        $parejasFormateadas = $parejas->map(fn ($p) => $this->formatearPareja($p, false))->values();
        $grupos = $this->gruposDeCategoria($liga, $categoria);

        return $this->successResponse($response, [
            'liga'          => $this->formatearLiga($liga, $userId),
            'mi_pareja'     => $pareja ? $this->formatearPareja($pareja, false) : null,
            'categoria_actual' => $categoria,
            'parejas'       => $parejasFormateadas,
            'grupos'        => $grupos,
            'jornadas'      => $this->jornadas($liga, $categoria, (int) $userId),
            'clasificacion' => $this->clasificacionConFotos($liga, $categoria),
            'cuadro'        => $this->cuadro($liga, $categoria),
        ]);
    }

    /**
     * Grupos de la categoría: número de grupos y parejas de cada uno, con su
     * clasificación.
     */
    private function gruposDeCategoria(LigaHead $liga, ?string $categoria): array
    {
        $config = LigaHeadGrupo::where('liga_id', $liga->id)
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->orderBy('id')->first();
        $numGrupos = $config ? max(1, (int) $config->num_grupos) : 1;

        $parejas = $liga->parejasConfirmadas()
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->with(['jugador1', 'jugador2'])
            ->orderBy('id')->get();

        $porGrupo = [];
        for ($g = 1; $g <= $numGrupos; $g++) {
            $porGrupo[$g] = [];
        }
        foreach ($parejas as $pareja) {
            $g = $pareja->grupo !== null ? (int) $pareja->grupo : 1;
            $g = max(1, min($numGrupos, $g));
            $porGrupo[$g][] = $this->formatearPareja($pareja, false);
        }

        $segmentos = [];
        for ($g = 1; $g <= $numGrupos; $g++) {
            $segmentos[] = [
                'numero'        => $g,
                'nombre'        => 'Grupo ' . $g,
                'parejas'       => $porGrupo[$g],
                'clasificacion' => $this->clasificacionConFotos($liga, $categoria, $g),
            ];
        }

        return [
            'num_grupos'   => $numGrupos,
            'num_jornadas' => $config ? (int) ($config->num_jornadas ?? 0) : 0,
            'segmentos'    => $segmentos,
        ];
    }

    /** Cuadro clasificatorio publicado (solo el que se ve en la app). */
    private function cuadro(LigaHead $liga, ?string $categoria): ?array
    {
        $config = LigaHeadCuadro::where('liga_id', $liga->id)
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->orderBy('id')->first();

        if (!$config || !$config->publicado) {
            return null;
        }

        $rondas = $this->cuadroConValidacion($config);
        $nombres = [];
        $jugadoresPorPareja = [];
        $parejas = $liga->parejas()->with(['jugador1', 'jugador2'])->get();
        foreach ($parejas as $pareja) {
            $nombres[(int) $pareja->id] = $this->service->nombrePareja($pareja);
            $jugadoresPorPareja[(int) $pareja->id] = [(int) $pareja->jugador1_id, (int) $pareja->jugador2_id];
        }

        $rondasFormateadas = [];
        foreach ($rondas as $ronda) {
            $partidos = [];
            foreach (($ronda['partidos'] ?? []) as $pos => $partido) {
                $idA = (int) ($partido['a'] ?? 0);
                $idB = (int) ($partido['b'] ?? 0);
                $partidos[] = [
                    'posicion' => $pos,
                    'pareja_a' => [
                        'id'       => $idA,
                        'nombre'   => $nombres[$idA] ?? null,
                        'jugadores' => array_values(array_filter($jugadoresPorPareja[$idA] ?? [])),
                    ],
                    'pareja_b' => [
                        'id'       => $idB,
                        'nombre'   => $nombres[$idB] ?? null,
                        'jugadores' => array_values(array_filter($jugadoresPorPareja[$idB] ?? [])),
                    ],
                    'sets'      => $partido['sets'] ?? [],
                    'ganador'   => $partido['ganador'] !== null ? (int) $partido['ganador'] : null,
                    'validacion' => $partido['validacion'] ?? null,
                ];
            }
            $rondasFormateadas[] = [
                'nombre'   => $ronda['nombre'] ?? '',
                'desde'    => $ronda['desde'] ?? '',
                'hasta'    => $ronda['hasta'] ?? '',
                'partidos' => $partidos,
            ];
        }

        return ['rondas' => $rondasFormateadas];
    }

    /** Inscribirse con un compañero. */
    public function inscribir(Request $request, Response $response, $args)
    {
        $userId = $request->getAttribute('user_id');
        $data   = $request->getParsedBody() ?? [];
        $companeroId = (int) ($data['companero_id'] ?? 0);

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        if (!$liga->inscripcionesAbiertas()) {
            return $this->errorResponse($response, 'El plazo de inscripción está cerrado');
        }

        if ($companeroId === 0 || $companeroId === (int) $userId) {
            return $this->errorResponse($response, 'Elige a tu compañero de pareja');
        }

        $jugador    = User::find($userId);
        $companero  = User::find($companeroId);
        if (!$jugador || !$companero) {
            return $this->errorResponse($response, 'Jugador no encontrado', 404);
        }

        // Nadie puede estar en dos parejas de la misma liga.
        foreach ([$userId, $companeroId] as $id) {
            if ($liga->parejaDe($id)) {
                return $this->errorResponse($response, 'Ese jugador ya está apuntado en esta liga');
            }
        }

        // Cualquier jugador se puede apuntar a cualquier categoría que se
        // juegue en esta liga. Si el cliente no envía una categoría válida y
        // la del jugador no se juega en esta liga, se usa la primera de la
        // liga para no bloquear a jugadores nuevos.
        $categorias = $liga->categoriasLista();
        $pedida = strtolower(trim((string) ($data['categoria'] ?? '')));
        if ($pedida !== '' && in_array($pedida, $categorias, true)) {
            $categoriaLiga = $pedida;
        } elseif (in_array(strtolower((string) ($jugador->categoria ?? '')), $categorias, true)) {
            $categoriaLiga = strtolower((string) $jugador->categoria);
        } else {
            $categoriaLiga = (string) ($categorias[0] ?? '');
        }
        if ($categoriaLiga === '' || !in_array($categoriaLiga, $categorias, true)) {
            return $this->errorResponse($response, 'Elige una categoría de esta liga');
        }

        if ($liga->genero !== 'mixto') {
            foreach ([$jugador, $companero] as $jug) {
                if (strtolower((string) ($jug->genero ?? 'mixto')) !== $liga->genero) {
                    return $this->errorResponse($response, 'Esta liga es ' . $liga->genero);
                }
            }
        }

        // Plazas de esa categoría.
        $ocupadas = $liga->parejas()
            ->where('categoria', $categoriaLiga)
            ->whereIn('estado', ['pendiente', 'confirmada'])
            ->count();
        if ($ocupadas >= (int) $liga->plazas_max) {
            return $this->errorResponse($response, 'La categoría ' . ucfirst($categoriaLiga) . ' está completa');
        }

        $pareja = LigaHeadPareja::create([
            'liga_id'     => $liga->id,
            'categoria'   => $categoriaLiga,
            'jugador1_id' => (int) $userId,
            'jugador2_id' => $companeroId,
            'estado'      => 'pendiente',
        ]);

        // El nivel del jugador pasa a ser el de la categoría de la liga.
        foreach ([$jugador, $companero] as $jug) {
            if (strtolower((string) ($jug->categoria ?? '')) !== $categoriaLiga) {
                $jug->categoria = $categoriaLiga;
                $jug->save();
            }
        }

        return $this->successResponse($response, [
            'message' => 'Inscripción registrada. Se confirmará cuando el club reciba el pago.',
            'pareja'  => $this->formatearPareja($pareja),
        ], 201);
    }

    /** Calendario: jornadas con sus partidos. */
    /**
     * Partidos de liga con fecha, para mostrarlos en la agenda de partidos.
     * GET /liga-head/partidos?fecha=YYYY-MM-DD
     */
    public function partidosConFecha(Request $request, Response $response)
    {
        $params = $request->getQueryParams();
        $fecha = $params['fecha'] ?? null;

        $consulta = LigaHeadPartido::with([
                'liga',
                'jornada',
                'sets',
                'parejaA.jugador1',
                'parejaA.jugador2',
                'parejaB.jugador1',
                'parejaB.jugador2',
            ])
            ->whereNotNull('fecha')
            ->whereNotIn('estado', ['cancelado']);

        if ($fecha) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $fecha)) {
                return $this->errorResponse($response, 'Fecha no válida (YYYY-MM-DD)');
            }
            $consulta->where('fecha', $fecha);
        } else {
            $consulta->where('fecha', '>=', date('Y-m-d'))->orderBy('fecha')->limit(50);
        }

        $partidos = $consulta->orderBy('hora')->get();

        return $this->successResponse($response, [
            'partidos' => $partidos->map(fn ($partido) => [
                'id'             => (int) $partido->id,
                'liga_id'        => (int) $partido->liga_id,
                'liga'           => $partido->liga->nombre ?? 'Liga Head',
                'jornada'        => (int) ($partido->jornada->numero ?? 0),
                'categoria'      => $partido->categoria,
                'fecha'          => $partido->fecha,
                'hora'           => $partido->hora ? substr((string) $partido->hora, 0, 5) : null,
                'confirmado'     => (bool) $partido->confirmado_club,
                'pareja_a'       => [
                    'id'        => (int) $partido->pareja_a_id,
                    'nombre'    => $this->service->nombrePareja($partido->parejaA),
                    'jugadores' => $this->jugadoresPareja($partido->parejaA),
                ],
                'pareja_b'       => [
                    'id'        => (int) $partido->pareja_b_id,
                    'nombre'    => $this->service->nombrePareja($partido->parejaB),
                    'jugadores' => $this->jugadoresPareja($partido->parejaB),
                ],
                'sets'           => $partido->sets->map(fn ($set) => [
                    'a' => (int) $set->games_a,
                    'b' => (int) $set->games_b,
                ])->values()->all(),
            ])->values()->all(),
        ]);
    }

    public function calendario(Request $request, Response $response, $args)
    {
        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $categoria = $this->categoriaSolicitada($request, $liga);

        return $this->successResponse($response, [
            'liga'      => $this->formatearLiga($liga, $request->getAttribute('user_id')),
            'categoria' => $categoria,
            'jornadas'  => $this->jornadas($liga, $categoria, (int) $request->getAttribute('user_id')),
            'cuadro'    => $this->cuadro($liga, $categoria),
            'grupos'    => $this->gruposDeCategoria($liga, $categoria),
        ]);
    }

    /**
     * Cuadro con la validación de cada enfrentamiento. Los resultados
     * propuestos por los participantes esperan la validación del rival; los
     * del club valen directamente.
     */
    private function cuadroConValidacion(LigaHeadCuadro $config): array
    {
        $rondas = $config->rondas();
        $validacion = json_decode((string) $config->resultado_json, true);
        if (!is_array($validacion)) {
            $validacion = [];
        }

        foreach ($rondas as $r => &$ronda) {
            foreach (($ronda['partidos'] ?? []) as $p => &$partido) {
                $estado = $validacion[$r . '-' . $p] ?? null;
                $partido['validacion'] = $estado;
                // Un resultado propuesto no cuenta hasta que el rival lo valida.
                if ($estado && ($estado['estado'] ?? '') === 'propuesto') {
                    $partido['sets'] = [];
                    $partido['ganador'] = null;
                    $partido['estado'] = 'pendiente';
                }
            }
            unset($partido);
        }
        unset($ronda);

        return $rondas;
    }

    /** Añade las fotos de cada pareja a las filas de clasificación. */
    private function clasificacionConFotos(LigaHead $liga, ?string $categoria = null, ?int $grupo = null): array
    {
        $filas = $this->service->clasificacion($liga, $categoria, $grupo);
        $fotos = [];
        $ids = [];
        $parejas = $liga->parejasConfirmadas()
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->with(['jugador1', 'jugador2'])
            ->get();
        foreach ($parejas as $pareja) {
            $fotos[$pareja->id] = $this->fotosPareja($pareja);
            $ids[$pareja->id] = [(int) $pareja->jugador1_id, (int) $pareja->jugador2_id];
        }
        foreach ($filas as &$fila) {
            $fila['fotos'] = $fotos[$fila['pareja_id']] ?? [];
            $fila['jugadores_ids'] = $ids[$fila['pareja_id']] ?? [];
        }
        return $filas;
    }

    /** Clasificación. */
    public function clasificacion(Request $request, Response $response, $args)
    {
        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $categoria = $this->categoriaSolicitada($request, $liga);
        $grupo = (int) ($request->getQueryParams()['grupo'] ?? 0);

        return $this->successResponse($response, [
            'liga'          => $this->formatearLiga($liga, $request->getAttribute('user_id')),
            'categoria'     => $categoria,
            'clasificacion' => $this->clasificacionConFotos($liga, $categoria, $grupo > 0 ? $grupo : null),
            'grupos'        => $this->gruposDeCategoria($liga, $categoria),
        ]);
    }

    /** Un jugador de la pareja propone el resultado. */
    public function proponerResultado(Request $request, Response $response, $args)
    {
        $userId  = $request->getAttribute('user_id');
        $data    = $request->getParsedBody() ?? [];
        $sets    = $data['sets'] ?? null;

        $partido = LigaHeadPartido::find((int) $args['id']);
        if (!$partido) {
            return $this->errorResponse($response, 'Partido no encontrado', 404);
        }

        $pareja = LigaHeadPareja::find($partido->pareja_a_id);
        $parejaB = LigaHeadPareja::find($partido->pareja_b_id);
        $esJugador = in_array((int) $userId, [
            (int) $pareja->jugador1_id, (int) $pareja->jugador2_id,
            (int) $parejaB->jugador1_id, (int) $parejaB->jugador2_id,
        ], true);

        if (!$esJugador) {
            return $this->errorResponse($response, 'No juegas este partido', 403);
        }

        if ($partido->confirmado_club) {
            return $this->errorResponse($response, 'El resultado ya está confirmado');
        }

        if (!is_array($sets) || count($sets) === 0 || count($sets) > 3) {
            return $this->errorResponse($response, 'Manda entre 1 y 3 sets');
        }

        $partido->sets()->delete();
        $numero = 1;
        foreach ($sets as $set) {
            $a = (int) ($set['a'] ?? -1);
            $b = (int) ($set['b'] ?? -1);
            if ($a < 0 || $b < 0) {
                return $this->errorResponse($response, 'Games inválidos');
            }
            LigaHeadSet::create([
                'partido_id' => $partido->id,
                'numero'     => $numero++,
                'games_a'    => $a,
                'games_b'    => $b,
            ]);
        }

        // Fecha y hora del partido (opcionales; el club puede cambiarlas).
        $fecha = trim((string) ($data['fecha'] ?? ''));
        $hora  = trim((string) ($data['hora'] ?? ''));
        $fechaOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) ? $fecha : null;
        $horaOk  = preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hora) ? $hora : null;

        $partido->update([
            'fecha'             => $fechaOk ?: $partido->fecha,
            'hora'              => $horaOk ?: $partido->hora,
            'estado'            => 'jugado',
            'propuesto_por'     => (int) $userId,
            'propuesto_at'      => date('Y-m-d H:i:s'),
            'validado_rival'    => 0,
            'validado_rival_at' => null,
            'confirmado_club'   => 0,
            'confirmado_por'    => null,
            'confirmado_at'     => null,
        ]);

        $rival = ((int) $partido->pareja_a_id === (int) ($pareja->id ?? 0)) ? $parejaB : $pareja;
        $this->push->aPareja(
            $rival,
            'Resultado pendiente de validar',
            'Hay un resultado nuevo en tu partido de Liga Head. Revísalo en la app.',
            ['liga_id' => (int) $partido->liga_id]
        );

        return $this->successResponse($response, [
            'message' => 'Resultado enviado. La pareja rival tiene 2 horas para validarlo.',
            'partido' => $this->formatearPartido($partido->fresh()),
        ]);
    }

    /** La pareja rival valida el resultado. */
    public function validarResultado(Request $request, Response $response, $args)
    {
        $userId  = $request->getAttribute('user_id');
        $partido = LigaHeadPartido::find((int) $args['id']);

        if (!$partido) {
            return $this->errorResponse($response, 'Partido no encontrado', 404);
        }

        $parejaA = LigaHeadPareja::find($partido->pareja_a_id);
        $parejaB = LigaHeadPareja::find($partido->pareja_b_id);
        $ids = [
            (int) $parejaA->jugador1_id, (int) $parejaA->jugador2_id,
            (int) $parejaB->jugador1_id, (int) $parejaB->jugador2_id,
        ];

        if (!in_array((int) $userId, $ids, true)) {
            return $this->errorResponse($response, 'No juegas este partido', 403);
        }
        if ((int) $partido->propuesto_por === (int) $userId) {
            return $this->errorResponse($response, 'El resultado lo tiene que validar la pareja rival');
        }
        if ($partido->confirmado_club) {
            return $this->errorResponse($response, 'El resultado ya está confirmado');
        }

        $partido->update([
            'validado_rival'    => 1,
            'validado_rival_at' => date('Y-m-d H:i:s'),
        ]);

        $this->push->aUsuario(
            (int) $partido->propuesto_por,
            'Resultado validado',
            'La pareja rival ha validado el resultado. Falta que el club lo confirme.',
            ['liga_id' => (int) $partido->liga_id]
        );

        return $this->successResponse($response, [
            'message' => 'Resultado validado. Falta la confirmación del club.',
            'partido' => $this->formatearPartido($partido->fresh()),
        ]);
    }


    /** Jugadores de la categoría de la liga que aún no tienen pareja. */
    public function companeros(Request $request, Response $response, $args)
    {
        $userId = (int) $request->getAttribute('user_id');
        $liga   = LigaHead::find((int) $args['id']);

        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $ocupados = $liga->parejas()
            ->whereIn('estado', ['pendiente', 'confirmada'])
            ->get()
            ->flatMap(fn ($p) => [(int) $p->jugador1_id, (int) $p->jugador2_id])
            ->all();

        $categoria = $this->categoriaSolicitada($request, $liga);

        // Cualquier jugador activo puede ser compañero: al apuntarse, su nivel
        // pasa al de la categoría elegida.
        $sql = User::query()
            ->where('id', '!=', $userId)
            ->where('is_active', 1)
            ->whereNotIn('id', $ocupados ?: [0]);

        if ($liga->genero !== 'mixto') {
            $sql->where('genero', $liga->genero);
        }

        $jugadores = $sql->orderBy('fullName')->get()->map(function (User $u) {
            return [
                'id'     => (int) $u->id,
                'nombre' => $u->fullName ?: $u->username,
                'categoria' => $u->categoria,
                'genero' => $u->genero,
                'foto'   => $u->imagePath,
            ];
        })->values();

        return $this->successResponse($response, ['jugadores' => $jugadores]);
    }

    // ------------------------------------------------------------------
    // Club (admin)
    // ------------------------------------------------------------------

    /** Crear una liga. */
    public function crear(Request $request, Response $response)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede crear ligas', 403);
        }

        $data = $request->getParsedBody() ?? [];
        foreach (['nombre', 'inscripcion_desde', 'inscripcion_hasta', 'fecha_inicio'] as $campo) {
            if (empty($data[$campo])) {
                return $this->errorResponse($response, 'Falta el campo ' . $campo);
            }
        }

        $categorias = $data['categorias'] ?? ($data['categoria'] ?? []);
        if (is_string($categorias)) {
            $categorias = [$categorias];
        }
        $categorias = array_values(array_filter(array_map(
            fn ($c) => strtolower(trim((string) $c)),
            is_array($categorias) ? $categorias : []
        )));
        if (empty($categorias)) {
            return $this->errorResponse($response, 'Indica al menos una categoría');
        }

        $liga = LigaHead::create([
            'nombre'            => (string) $data['nombre'],
            'genero'            => in_array(($data['genero'] ?? 'mixto'), ['masculino', 'femenino', 'mixto'], true) ? $data['genero'] : 'mixto',
            'categoria'         => $categorias[0],
            'precio'            => (float) ($data['precio'] ?? 20),
            'plazas_max'        => (int) ($data['plazas_max'] ?? 16),
            'plazas_min'        => (int) ($data['plazas_min'] ?? 4),
            'inscripcion_desde' => $data['inscripcion_desde'],
            'inscripcion_hasta' => $data['inscripcion_hasta'],
            'fecha_inicio'      => $data['fecha_inicio'],
            'ida_vuelta'        => !empty($data['ida_vuelta']),
            'reglamento'        => $data['reglamento'] ?? null,
            'estado'            => 'inscripcion',
            'creado_por'        => (int) $request->getAttribute('user_id'),
        ]);

        foreach ($categorias as $cat) {
            LigaHeadCategoria::firstOrCreate(['liga_id' => $liga->id, 'categoria' => $cat]);
        }

        return $this->successResponse($response, [
            'message' => 'Liga creada',
            'liga'    => $this->formatearLiga($liga->fresh(), null),
        ], 201);
    }

    /** Cerrar inscripciones y generar el calendario. */
    public function generar(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede generar el calendario', 403);
        }

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $data = $request->getParsedBody() ?? [];
        $pedida = strtolower(trim((string) ($data['categoria'] ?? '')));
        $categorias = $liga->categoriasLista();
        $aGenerar = ($pedida !== '' && in_array($pedida, $categorias, true)) ? [$pedida] : $categorias;

        $resumen = ['jornadas' => 0, 'partidos' => 0, 'categorias' => []];
        foreach ($aGenerar as $categoria) {
            try {
                $resultado = $this->service->generarCalendario($liga, $categoria);
                $resumen['jornadas'] = max($resumen['jornadas'], $resultado['jornadas']);
                $resumen['partidos'] += $resultado['partidos'];
                $resumen['categorias'][] = $categoria;
            } catch (\RuntimeException $e) {
                if (count($aGenerar) === 1) {
                    return $this->errorResponse($response, $e->getMessage());
                }
            }
        }

        if (empty($resumen['categorias'])) {
            return $this->errorResponse($response, 'No hay parejas confirmadas suficientes para generar el calendario');
        }

        foreach ($resumen['categorias'] as $categoriaGenerada) {
            $jugadores = [];
            foreach ($liga->parejasConfirmadas()->where('categoria', $categoriaGenerada)->get() as $pareja) {
                $jugadores[] = (int) $pareja->jugador1_id;
                $jugadores[] = (int) $pareja->jugador2_id;
            }
            if ($jugadores) {
                $this->push->aUsuarios(
                    $jugadores,
                    'Calendario publicado',
                    'Ya está el calendario de ' . ucfirst($categoriaGenerada) . ' en la Liga Head. Mira tu jornada en la app.',
                    ['liga_id' => (int) $liga->id]
                );
            }
        }

        return $this->successResponse($response, [
            'message'  => 'Calendario generado',
            'jornadas' => $resumen['jornadas'],
            'partidos' => $resumen['partidos'],
            'liga'     => $this->formatearLiga($liga->fresh(), null),
        ]);
    }

    /** Confirmar o rechazar una pareja (tras el pago en el club). */
    public function cambiarEstadoPareja(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede confirmar inscripciones', 403);
        }

        $data   = $request->getParsedBody() ?? [];
        $estado = strtolower((string) ($data['estado'] ?? ''));
        if (!in_array($estado, ['confirmada', 'rechazada'], true)) {
            return $this->errorResponse($response, 'Estado no válido');
        }

        $pareja = LigaHeadPareja::find((int) $args['id']);
        if (!$pareja) {
            return $this->errorResponse($response, 'Pareja no encontrada', 404);
        }

        if ($estado === 'confirmada') {
            $liga = $pareja->liga;
            $confirmadas = $liga->parejas()->where('estado', 'confirmada')->count();
            if ($confirmadas >= (int) $liga->plazas_max) {
                return $this->errorResponse($response, 'La liga está completa');
            }
        }

        $pareja->update([
            'estado'         => $estado,
            'confirmada_por' => (int) $request->getAttribute('user_id'),
            'confirmada_at'  => date('Y-m-d H:i:s'),
        ]);

        return $this->successResponse($response, [
            'message' => $estado === 'confirmada' ? 'Pareja confirmada' : 'Pareja rechazada',
            'pareja'  => $this->formatearPareja($pareja->fresh()),
        ]);
    }

    /** El club da por bueno el resultado propuesto. */
    public function confirmarResultado(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede confirmar resultados', 403);
        }

        $partido = LigaHeadPartido::find((int) $args['id']);
        if (!$partido) {
            return $this->errorResponse($response, 'Partido no encontrado', 404);
        }
        if ($partido->sets()->count() === 0) {
            return $this->errorResponse($response, 'Ese partido no tiene resultado');
        }

        $partido->update([
            'estado'          => 'jugado',
            'confirmado_club' => 1,
            'confirmado_por'  => (int) $request->getAttribute('user_id'),
            'confirmado_at'   => date('Y-m-d H:i:s'),
        ]);

        return $this->successResponse($response, [
            'message' => 'Resultado confirmado',
            'partido' => $this->formatearPartido($partido->fresh()),
        ]);
    }

    /** Crea/actualiza los grupos de una categoría (el club lo hace desde el panel). */
    public function crearGrupos(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede crear grupos', 403);
        }

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $data = $request->getParsedBody() ?? [];
        $categoria = strtolower(trim((string) ($data['categoria'] ?? ''))) ?: ($liga->categoriasLista()[0] ?? $liga->categoria);
        $numGrupos = max(1, min(8, (int) ($data['num_grupos'] ?? 1)));
        $numJornadas = isset($data['num_jornadas']) ? max(1, (int) $data['num_jornadas']) : null;

        $config = LigaHeadGrupo::firstOrNew([
            'liga_id'   => $liga->id,
            'categoria' => $categoria,
        ]);
        $config->num_grupos = $numGrupos;
        if ($numJornadas !== null) {
            $config->num_jornadas = $numJornadas;
        }
        $config->save();

        // Reparto equilibrado de las parejas confirmadas.
        $parejas = $liga->parejasConfirmadas()->where('categoria', $categoria)->orderBy('id')->get();
        $asignadas = [];
        foreach ($parejas as $pareja) {
            $candidatos = range(1, $numGrupos);
            usort($candidatos, fn ($x, $y) => [($asignadas[$x] ?? 0), $x] <=> [($asignadas[$y] ?? 0), $y]);
            $grupo = $candidatos[0];
            $asignadas[$grupo] = ($asignadas[$grupo] ?? 0) + 1;
            $pareja->grupo = $grupo;
            $pareja->save();
        }

        return $this->successResponse($response, [
            'message' => 'Grupos creados',
            'grupos'  => $this->gruposDeCategoria($liga, $categoria),
        ]);
    }

    /** Mueve una pareja de grupo. */
    public function moverParejaGrupo(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede mover parejas de grupo', 403);
        }

        $pareja = LigaHeadPareja::find((int) $args['id']);
        if (!$pareja) {
            return $this->errorResponse($response, 'Pareja no encontrada', 404);
        }

        $data = $request->getParsedBody() ?? [];
        $grupo = (int) ($data['grupo'] ?? 0);
        if ($grupo < 1 || $grupo > 8) {
            return $this->errorResponse($response, 'Grupo no válido');
        }

        $pareja->grupo = $grupo;
        $pareja->save();

        return $this->successResponse($response, [
            'message' => 'Pareja movida al grupo ' . $grupo,
            'pareja'  => $this->formatearPareja($pareja->fresh()),
        ]);
    }

    /** Cuadro publicado o el de la categoría, para el club y la app. */
    private function cuadroDeCategoria(LigaHead $liga, ?string $categoria): ?LigaHeadCuadro
    {
        return LigaHeadCuadro::where('liga_id', $liga->id)
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->orderBy('id')->first();
    }

    /** El jugador propone el resultado de un cruce del cuadro. */
    public function proponerResultadoCuadro(Request $request, Response $response, $args)
    {
        $userId = (int) $request->getAttribute('user_id');
        $data   = $request->getParsedBody() ?? [];

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }
        $categoria = $this->categoriaSolicitada($request, $liga);
        $config = $this->cuadroDeCategoria($liga, $categoria);
        if (!$config) {
            return $this->errorResponse($response, 'Esta liga todavía no tiene cuadro', 404);
        }

        $rondas = $config->rondas();
        $r = (int) ($data['ronda'] ?? -1);
        $p = (int) ($data['partido'] ?? -1);
        $cruce = $rondas[$r]['partidos'][$p] ?? null;
        if (!$cruce || (int) ($cruce['a'] ?? 0) === 0 || (int) ($cruce['b'] ?? 0) === 0) {
            return $this->errorResponse($response, 'Ese cruce no está completo todavía');
        }

        // Solo juegan ese cruce los jugadores de sus dos parejas.
        $jugadores = [];
        foreach ([$cruce['a'], $cruce['b']] as $parejaId) {
            $pareja = LigaHeadPareja::find((int) $parejaId);
            if ($pareja) {
                $jugadores[] = (int) $pareja->jugador1_id;
                $jugadores[] = (int) $pareja->jugador2_id;
            }
        }
        if (!in_array($userId, $jugadores, true)) {
            return $this->errorResponse($response, 'Solo pueden poner el resultado los jugadores del partido', 403);
        }

        $sets = $data['sets'] ?? null;
        if (!is_array($sets) || count($sets) === 0 || count($sets) > 3) {
            return $this->errorResponse($response, 'Manda entre 1 y 3 sets');
        }
        $setsLimpios = [];
        foreach ($sets as $set) {
            $a = (int) ($set['a'] ?? -1);
            $b = (int) ($set['b'] ?? -1);
            if ($a < 0 || $b < 0) {
                return $this->errorResponse($response, 'Games inválidos');
            }
            $setsLimpios[] = [$a, $b];
        }

        $validacion = json_decode((string) $config->resultado_json, true);
        if (!is_array($validacion)) {
            $validacion = [];
        }
        $validacion[$r . '-' . $p] = [
            'estado'        => 'propuesto',
            'sets'          => $setsLimpios,
            'propuesto_por' => $userId,
            'propuesto_at'  => date('Y-m-d H:i:s'),
            'validado_por'  => null,
            'validado_at'   => null,
        ];
        $config->resultado_json = json_encode($validacion, JSON_UNESCAPED_UNICODE);
        $config->save();

        return $this->successResponse($response, [
            'message' => 'Resultado enviado. Falta que lo valide la pareja rival.',
        ]);
    }

    /** La pareja rival valida (o rechaza) el resultado del cruce. */
    public function validarResultadoCuadro(Request $request, Response $response, $args)
    {
        $userId = (int) $request->getAttribute('user_id');
        $data   = $request->getParsedBody() ?? [];

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }
        $categoria = $this->categoriaSolicitada($request, $liga);
        $config = $this->cuadroDeCategoria($liga, $categoria);
        if (!$config) {
            return $this->errorResponse($response, 'Esta liga todavía no tiene cuadro', 404);
        }

        $r = (int) ($data['ronda'] ?? -1);
        $p = (int) ($data['partido'] ?? -1);
        $rondas = $config->rondas();
        $cruce = $rondas[$r]['partidos'][$p] ?? null;
        if (!$cruce) {
            return $this->errorResponse($response, 'Ese cruce no existe');
        }

        $jugadoresPorPareja = [];
        foreach (['a', 'b'] as $lado) {
            $pareja = LigaHeadPareja::find((int) ($cruce[$lado] ?? 0));
            if ($pareja) {
                $jugadoresPorPareja[$lado] = [(int) $pareja->jugador1_id, (int) $pareja->jugador2_id];
            }
        }
        $todos = array_merge($jugadoresPorPareja['a'] ?? [], $jugadoresPorPareja['b'] ?? []);
        if (!in_array($userId, $todos, true)) {
            return $this->errorResponse($response, 'Solo pueden validar los jugadores del partido', 403);
        }

        $validacion = json_decode((string) $config->resultado_json, true);
        $clave = $r . '-' . $p;
        $estado = $validacion[$clave] ?? null;
        if (!$estado || ($estado['estado'] ?? '') !== 'propuesto') {
            return $this->errorResponse($response, 'No hay ningún resultado pendiente de validar');
        }
        if ((int) ($estado['propuesto_por'] ?? 0) === $userId) {
            return $this->errorResponse($response, 'El resultado lo tiene que validar la pareja rival');
        }
        if (in_array($userId, $jugadoresPorPareja['a'] ?? [], true)
            && in_array((int) ($estado['propuesto_por'] ?? 0), $jugadoresPorPareja['a'] ?? [], true)) {
            return $this->errorResponse($response, 'El resultado lo tiene que validar la pareja rival');
        }
        if (in_array($userId, $jugadoresPorPareja['b'] ?? [], true)
            && in_array((int) ($estado['propuesto_por'] ?? 0), $jugadoresPorPareja['b'] ?? [], true)) {
            return $this->errorResponse($response, 'El resultado lo tiene que validar la pareja rival');
        }

        if (empty($data['aceptar'])) {
            // Rechazo: se borra la propuesta y se puede volver a poner.
            unset($validacion[$clave]);
            $config->resultado_json = json_encode($validacion, JSON_UNESCAPED_UNICODE);
            $config->save();
            return $this->successResponse($response, ['message' => 'Resultado rechazado. La otra pareja puede volver a ponerlo.']);
        }

        $validacion[$clave]['estado'] = 'validado';
        $validacion[$clave]['validado_por'] = $userId;
        $validacion[$clave]['validado_at'] = date('Y-m-d H:i:s');
        $config->resultado_json = json_encode($validacion, JSON_UNESCAPED_UNICODE);
        $config->save();

        // Pasa el ganador a la ronda siguiente.
        $ganador = $this->ganadorDeCruce($cruce, $estado['sets'] ?? []);
        if ($ganador !== null) {
            $rondas = $this->propagarGanador($rondas, $r, $p, (int) $ganador, $estado['sets'] ?? []);
            $config->rondas_json = json_encode($rondas, JSON_UNESCAPED_UNICODE);
            $config->save();
        }

        return $this->successResponse($response, ['message' => 'Resultado validado. El ganador pasa a la siguiente ronda.']);
    }

    /** El club mete o cambia un resultado del cuadro sin validación. */
    public function ponerResultadoCuadroClub(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede modificar resultados', 403);
        }

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }
        $categoria = strtolower(trim((string) ($request->getQueryParams()['categoria'] ?? '')));
        $categoria = in_array($categoria, $liga->categoriasLista(), true) ? $categoria : ($liga->categoriasLista()[0] ?? $liga->categoria);
        $config = $this->cuadroDeCategoria($liga, $categoria);
        if (!$config) {
            return $this->errorResponse($response, 'Esta liga todavía no tiene cuadro', 404);
        }

        $data = $request->getParsedBody() ?? [];
        $r = (int) ($data['ronda'] ?? -1);
        $p = (int) ($data['partido'] ?? -1);
        $rondas = $config->rondas();
        $cruce = $rondas[$r]['partidos'][$p] ?? null;
        if (!$cruce) {
            return $this->errorResponse($response, 'Ese cruce no existe');
        }

        $sets = [];
        foreach ((array) ($data['sets'] ?? []) as $set) {
            $sets[] = [(int) ($set['a'] ?? 0), (int) ($set['b'] ?? 0)];
        }
        if (!$sets) {
            return $this->errorResponse($response, 'Manda al menos un set');
        }

        $ganador = $this->ganadorDeCruce($cruce, $sets);
        if ($ganador === null) {
            return $this->errorResponse($response, 'El marcador está empatado: no hay ganador');
        }

        $validacion = json_decode((string) $config->resultado_json, true);
        if (!is_array($validacion)) {
            $validacion = [];
        }
        $validacion[$r . '-' . $p] = [
            'estado'        => 'club',
            'sets'          => $sets,
            'propuesto_por' => (int) $request->getAttribute('user_id'),
            'propuesto_at'  => date('Y-m-d H:i:s'),
            'validado_por'  => (int) $request->getAttribute('user_id'),
            'validado_at'   => date('Y-m-d H:i:s'),
        ];

        $rondas = $this->propagarGanador($rondas, $r, $p, (int) $ganador, $sets);
        $config->resultado_json = json_encode($validacion, JSON_UNESCAPED_UNICODE);
        $config->rondas_json = json_encode($rondas, JSON_UNESCAPED_UNICODE);
        $config->save();

        return $this->successResponse($response, ['message' => 'Resultado del cuadro guardado']);
    }

    /** Ganador de un cruce por sets (null si empate o faltan parejas). */
    private function ganadorDeCruce(array $cruce, array $sets): ?int
    {
        $a = (int) ($cruce['a'] ?? 0);
        $b = (int) ($cruce['b'] ?? 0);
        if ($a === 0 || $b === 0) {
            return null;
        }
        $sa = 0;
        $sb = 0;
        foreach ($sets as $set) {
            if ((int) ($set[0] ?? 0) > (int) ($set[1] ?? 0)) {
                $sa++;
            } elseif ((int) ($set[1] ?? 0) > (int) ($set[0] ?? 0)) {
                $sb++;
            }
        }
        if ($sa === $sb) {
            return null;
        }
        return $sa > $sb ? $a : $b;
    }

    /** Mete el ganador en la casilla correspondiente de la ronda siguiente. */
    private function propagarGanador(array $rondas, int $r, int $p, int $ganador, array $sets): array
    {
        $rondas[$r]['partidos'][$p]['sets'] = $sets;
        $rondas[$r]['partidos'][$p]['ganador'] = $ganador;
        $rondas[$r]['partidos'][$p]['estado'] = 'jugado';

        $siguiente = $r + 1;
        if (isset($rondas[$siguiente]['partidos'][intdiv($p, 2)])) {
            $lado = $p % 2 === 0 ? 'a' : 'b';
            $rondas[$siguiente]['partidos'][intdiv($p, 2)][$lado] = $ganador;
        }
        return $rondas;
    }

    /** Listado de parejas para el club. */
    public function parejas(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->errorResponse($response, 'Solo el club puede ver las inscripciones', 403);
        }

        $liga = LigaHead::find((int) $args['id']);
        if (!$liga) {
            return $this->errorResponse($response, 'Liga no encontrada', 404);
        }

        $cat = strtolower(trim((string) ($request->getQueryParams()['categoria'] ?? '')));

        $parejas = $liga->parejas()
            ->when($cat !== '', fn ($q) => $q->where('categoria', $cat))
            ->with(['jugador1', 'jugador2'])->orderBy('id')->get()
            ->map(fn ($p) => $this->formatearPareja($p))->values();

        return $this->successResponse($response, [
            'liga'    => $this->formatearLiga($liga, null),
            'parejas' => $parejas,
        ]);
    }

    // ------------------------------------------------------------------
    // Formato
    // ------------------------------------------------------------------

    private function formatearLiga(LigaHead $liga, $userId): array
    {
        $ocupadas   = $liga->parejas()->whereIn('estado', ['pendiente', 'confirmada'])->count();
        $confirmadas = $liga->parejas()->where('estado', 'confirmada')->count();
        $miPareja = $userId ? $liga->parejaDe($userId) : null;

        $patrocinador = trim((string) ($liga->patrocinador ?? ''));
        return [
            'id'                => $liga->id,
            'nombre'            => $liga->nombre,
            'patrocinador'      => $patrocinador !== '' ? $patrocinador : null,
            // Nombre tal y como se enseña en la app.
            'nombre_visible'    => $patrocinador !== '' ? $liga->nombre . ' · ' . $patrocinador : $liga->nombre,
            'banner_patrocinador' => $this->urlImagen($liga->banner_patrocinador ?? ''),
            'genero'            => $liga->genero,
            'categoria'         => $liga->categoria,
            'categorias'        => $liga->categoriasLista(),
            'precio'            => number_format((float) $liga->precio, 2, ',', '.') . ' €',
            'plazas_max'        => (int) $liga->plazas_max,
            'plazas_min'        => (int) $liga->plazas_min,
            'inscripcion_desde' => $liga->inscripcion_desde,
            'inscripcion_hasta' => $liga->inscripcion_hasta,
            'fecha_inicio'      => $liga->fecha_inicio,
            'ida_vuelta'        => (bool) $liga->ida_vuelta,
            'jornadas'          => (int) ($liga->jornadas ?? 0),
            'reglamento'        => $liga->reglamento,
            'reglamento_pdf'    => $this->urlImagen($liga->reglamento_pdf ?? ''),
            // La pestaña del cuadro solo se ofrece si está publicado.
            'tiene_cuadro'      => LigaHeadCuadro::where('liga_id', $liga->id)
                ->where('publicado', 1)->exists(),
            'imagen'            => $this->urlImagen($liga->imagen ?? ''),
            'estado'            => $liga->estado,
            'parejas_inscritas' => $ocupadas,
            'parejas_confirmadas' => $confirmadas,
            'plazas_libres'     => max(0, (int) $liga->plazas_max - $ocupadas),
            'inscripcion_abierta' => $liga->inscripcionesAbiertas(),
            'inscrito'          => $miPareja !== null,
            'mi_pareja_estado'  => $miPareja->estado ?? null,
            'mi_categoria'      => $miPareja->categoria ?? null,
        ];
    }

    private function formatearPareja(LigaHeadPareja $pareja, bool $conTelefono = false): array
    {
        return [
            'id'         => $pareja->id,
            'liga_id'    => $pareja->liga_id,
            'categoria'  => $pareja->categoria,
            'grupo'      => $pareja->grupo !== null ? (int) $pareja->grupo : null,
            'nombre'     => $this->service->nombrePareja($pareja->load(['jugador1', 'jugador2'])),
            'jugador1'   => array_merge([
                'id'     => $pareja->jugador1_id,
                'nombre' => $pareja->jugador1->fullName ?? $pareja->jugador1->username ?? '',
                'foto'   => $this->urlFoto($pareja->jugador1->imagePath ?? ''),
            ], $conTelefono ? ['telefono' => $pareja->jugador1->phone ?? null] : []),
            'jugador2'   => array_merge([
                'id'     => $pareja->jugador2_id,
                'nombre' => $pareja->jugador2->fullName ?? $pareja->jugador2->username ?? '',
                'foto'   => $this->urlFoto($pareja->jugador2->imagePath ?? ''),
            ], $conTelefono ? ['telefono' => $pareja->jugador2->phone ?? null] : []),
            'fotos'      => [
                $this->urlFoto($pareja->jugador1->imagePath ?? ''),
                $this->urlFoto($pareja->jugador2->imagePath ?? ''),
            ],
            'estado'     => $pareja->estado,
        ];
    }

    private function jornadas(LigaHead $liga, ?string $categoria = null, ?int $paraJugador = null): array
    {
        // El teléfono de los jugadores se enseña a los inscritos en la liga.
        $inscrito = $paraJugador !== null && $liga->parejas()
            ->where('estado', '!=', 'rechazada')
            ->where(function ($q) use ($paraJugador) {
                $q->where('jugador1_id', $paraJugador)->orWhere('jugador2_id', $paraJugador);
            })
            ->exists();
        $jornadas = $liga->jornadas()
            ->when($categoria, fn ($q) => $q->where('categoria', $categoria))
            ->with(['partidos.sets', 'partidos.parejaA.jugador1', 'partidos.parejaA.jugador2',
            'partidos.parejaB.jugador1', 'partidos.parejaB.jugador2'])->get();

        return $jornadas->map(function (LigaHeadJornada $jornada) use ($paraJugador, $inscrito) {
            return [
                'id'          => $jornada->id,
                'numero'      => $jornada->numero,
                'fecha_desde' => $jornada->fecha_desde,
                'fecha_hasta' => $jornada->fecha_hasta,
                'partidos'    => $jornada->partidos->map(fn ($p) => $this->formatearPartido($p, $paraJugador, $inscrito))->values(),
            ];
        })->values()->all();
    }

    /**
     * Un partido para la app. Si se indica el jugador, las parejas incluyen
     * los teléfonos (solo se mandan cuando el jugador participa en el partido).
     */
    private function formatearPartido(LigaHeadPartido $partido, ?int $paraJugador = null, bool $telefonosPublicos = false): array
    {
        $partido->load(['parejaA.jugador1', 'parejaA.jugador2', 'parejaB.jugador1', 'parejaB.jugador2', 'sets']);

        $participa = $paraJugador !== null && in_array($paraJugador, [
            (int) ($partido->parejaA->jugador1_id ?? 0),
            (int) ($partido->parejaA->jugador2_id ?? 0),
            (int) ($partido->parejaB->jugador1_id ?? 0),
            (int) ($partido->parejaB->jugador2_id ?? 0),
        ], true);

        // Pedido del cliente: el teléfono se manda a todos los inscritos de la
        // liga (para avisarse y cuadrar el partido).
        $conTelefono = $participa || $telefonosPublicos;

        return [
            'id'             => $partido->id,
            'jornada_id'     => $partido->jornada_id,
            'participa'      => $participa,
            // Grupo del partido (para poder filtrar por grupo en la app).
            'grupo'          => $partido->parejaA && $partido->parejaA->grupo !== null
                ? (int) $partido->parejaA->grupo : null,
            'pareja_a'       => [
                'id'       => $partido->pareja_a_id,
                'nombre'   => $this->service->nombrePareja($partido->parejaA),
                'fotos'    => $this->fotosPareja($partido->parejaA),
                'jugadores' => $this->jugadoresPareja($partido->parejaA, $conTelefono),
            ],
            'pareja_b'       => [
                'id'       => $partido->pareja_b_id,
                'nombre'   => $this->service->nombrePareja($partido->parejaB),
                'fotos'    => $this->fotosPareja($partido->parejaB),
                'jugadores' => $this->jugadoresPareja($partido->parejaB, $conTelefono),
            ],
            'fecha'          => $partido->fecha,
            'hora'           => $partido->hora,
            'estado'         => $partido->estado,
            'sets'           => $partido->sets->map(fn ($s) => [
                'numero'  => $s->numero,
                'games_a' => $s->games_a,
                'games_b' => $s->games_b,
            ])->values(),
            'validado_rival'  => (bool) $partido->validado_rival,
            'confirmado_club' => (bool) $partido->confirmado_club,
        ];
    }

    /** Categoría pedida en la URL (o la primera de la liga). */
    private function categoriaSolicitada(Request $request, LigaHead $liga): ?string
    {
        $pedida = strtolower(trim((string) ($request->getQueryParams()['categoria'] ?? '')));
        $lista = $liga->categoriasLista();

        if ($pedida !== '' && in_array($pedida, $lista, true)) {
            return $pedida;
        }
        return $lista[0] ?? $liga->categoria;
    }

    /** URL absoluta de la imagen de la liga. */
    private function urlImagen($ruta): ?string
    {
        $ruta = trim((string) $ruta);
        if ($ruta === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $ruta)) {
            return $ruta;
        }
        $base = rtrim($_ENV['ADMIN_URL'] ?? 'https://admin.tupadelmatch.es', '/');
        return $base . '/' . ltrim($ruta, '/');
    }

    /** URL absoluta de la foto de un jugador (API o panel). */
    private function urlFoto($ruta): ?string
    {
        $ruta = trim((string) $ruta);
        if ($ruta === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $ruta)) {
            return $ruta;
        }
        $base = str_starts_with($ruta, '/')
            ? 'https://api.tupadelmatch.es'
            : 'https://admin.tupadelmatch.es/';
        return rtrim($base, '/') . '/' . ltrim($ruta, '/');
    }

    /** Id, nombre y foto de cada jugador de la pareja. */
    private function jugadoresPareja($pareja, bool $conTelefono = false): array
    {
        if (!$pareja) {
            return [];
        }

        $corto = function ($user) {
            $nombre = trim((string) ($user->fullName ?? '') ?: (string) ($user->username ?? ''));
            if ($nombre === '') {
                return 'Jugador';
            }
            $partes = preg_split('/\s+/', $nombre);
            return count($partes) >= 3 ? $partes[0] . ' ' . $partes[2] : $nombre;
        };

        $lista = [];
        foreach (['jugador1', 'jugador2'] as $relacion) {
            $user = $pareja->{$relacion};
            if ($user) {
                $fila = [
                    'id'     => (int) $user->id,
                    'nombre' => $corto($user),
                    'foto'   => $this->urlFoto($user->imagePath ?? ''),
                ];
                if ($conTelefono) {
                    $fila['telefono'] = $user->phone ?: null;
                }
                $lista[] = $fila;
            }
        }
        return $lista;
    }

    /** Fotos de los dos jugadores de una pareja. */
    private function fotosPareja($pareja): array
    {
        if (!$pareja) {
            return [null, null];
        }
        return [
            $this->urlFoto($pareja->jugador1->imagePath ?? ''),
            $this->urlFoto($pareja->jugador2->imagePath ?? ''),
        ];
    }

    private function esAdmin(Request $request): bool
    {
        $user = User::find($request->getAttribute('user_id'));
        return $user && $user->role === 'admin';
    }

    private function successResponse(Response $response, $data, $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($statusCode);
    }

    private function errorResponse(Response $response, string $message, $statusCode = 400): Response
    {
        $response->getBody()->write(json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($statusCode);
    }
}
