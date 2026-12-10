<?php

namespace PadelClub\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Formato de grupos de una categoría de la Liga Head.
 *
 * Tabla: liga_head_grupos
 */
class LigaHeadGrupo extends Model
{
    protected $table = 'liga_head_grupos';
    protected $primaryKey = 'id';

    public $timestamps = true;

    protected $fillable = ['liga_id', 'categoria', 'num_grupos', 'num_jornadas'];

    protected $casts = [
        'liga_id'      => 'integer',
        'num_grupos'   => 'integer',
        'num_jornadas' => 'integer',
    ];

    public function liga()
    {
        return $this->belongsTo(LigaHead::class, 'liga_id');
    }
}
