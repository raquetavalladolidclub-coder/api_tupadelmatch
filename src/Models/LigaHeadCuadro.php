<?php

namespace PadelClub\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cuadro clasificatorio de una categoría de la Liga Head. Las rondas y
 * casillas viajan en JSON (rondas_json).
 *
 * Tabla: liga_head_cuadro
 */
class LigaHeadCuadro extends Model
{
    protected $table = 'liga_head_cuadro';
    protected $primaryKey = 'id';

    public $timestamps = true;

    protected $fillable = ['liga_id', 'categoria', 'num_rondas', 'rondas_json', 'resultado_json', 'publicado'];

    protected $casts = [
        'liga_id'    => 'integer',
        'num_rondas' => 'integer',
        'publicado'  => 'boolean',
    ];

    public function liga()
    {
        return $this->belongsTo(LigaHead::class, 'liga_id');
    }

    /** Rondas ya decodificadas. */
    public function rondas(): array
    {
        $rondas = json_decode((string) $this->rondas_json, true);
        return is_array($rondas) ? $rondas : [];
    }
}
