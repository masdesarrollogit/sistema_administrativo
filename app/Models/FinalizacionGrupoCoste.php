<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalizacionGrupoCoste extends Model
{
    protected $table = 'finalizacion_grupo_costes';

    protected $fillable = [
        'finalizacion_grupo_id', 'cif', 'directos', 'indirectos', 'organizacion',
        'salariales', 'mes_periodo', 'importe_periodo',
    ];

    protected $casts = [
        'directos' => 'decimal:2',
        'indirectos' => 'decimal:2',
        'organizacion' => 'decimal:2',
        'salariales' => 'decimal:2',
        'importe_periodo' => 'decimal:2',
        'mes_periodo' => 'integer',
    ];

    public function finalizacion(): BelongsTo
    {
        return $this->belongsTo(FinalizacionGrupo::class, 'finalizacion_grupo_id');
    }

    /** Coste maximo bonificable: directos + indirectos + organizacion. */
    public function getTotalBonificableAttribute(): float
    {
        return round((float) $this->directos + (float) $this->indirectos + (float) $this->organizacion, 2);
    }

    /** % de cofinanciacion privada sobre el coste total del grupo (como lo muestra FUNDAE). */
    public function getPctCofinanciacionAttribute(): float
    {
        $salariales = (float) $this->salariales;
        $total = $this->total_bonificable + $salariales;

        return $total > 0 ? round($salariales / $total * 100, 2) : 0.0;
    }
}
