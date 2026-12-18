<?php
namespace PadelClub\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Partido extends Model
{
    protected $table      = 'partidos';
    protected $primaryKey = 'id';
    public $timestamps    = true;
    
    protected $fillable = [
        'idClub',
        'nombre',
        'fecha',
        'hora',
        'duracion',
        'pista',
        'tipo',
        'tipoReserva',
        'categoria',
        'genero',
        'estado',
        'precio_individual',
        'precio_pista_completa',
        'codLiga',
        'creador_id',
        'recordatorio_enviado',
        'recordatorio_enviado_at'
    ];
    
    protected $casts = [
        'fecha' => 'date',
        'hora' => 'string'
    ];
    
    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creador_id');
    }
    
    public function inscripciones(): HasMany
    {
        return $this->hasMany(InscripcionPartido::class, 'partido_id');
    }
    
    public function jugadoresConfirmados(): HasMany
    {
        return $this->inscripciones()->where('estado', 'confirmado');
    }
    
    public function getPlazasDisponiblesAttribute(): int
    {
        $maxJugadores = $this->tipo === 'individual' ? 2 : 4;
        $confirmados = $this->jugadoresConfirmados()->count();
        return max(0, $maxJugadores - $confirmados);
    }
    
    public function getEstaCompletoAttribute(): bool
    {
        return $this->plazas_disponibles === 0;
    }
    
    public function usuarioInscrito($userId): bool
    {
        return $this->inscripciones()
            ->where('user_id', $userId)
            ->whereIn('estado', ['pendiente', 'confirmado'])
            ->exists();
    }

    public function resultados(): HasOne
    {
        return $this->hasOne(ResultadoPartido::class, 'partido_id');
    }

    public function estadisticasLiga(): HasMany
    {
        return $this->hasMany(EstadisticaLiga::class, 'cod_liga', 'codLiga');
    }

    public function getEsPartidoLigaAttribute(): bool
    {
        return !empty($this->codLiga);
    }

    public function getTieneResultadosAttribute(): bool
    {
        return $this->resultados()->exists();
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class, 'idClub');
    }

    public function pistaDetalle(): BelongsTo
    {
        return $this->belongsTo(Pista::class, 'pista', 'id');
    }

}
