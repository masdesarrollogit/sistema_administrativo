<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Borrador / copia comunicada del XML de Finalizacion de Grupo FUNDAE.
 * Se prepara desde un grupo FUNDAE importado (tabla `grupos`, estado Valido).
 */
class FinalizacionGrupo extends Model
{
    public const ESTADO_BORRADOR   = 'borrador';
    public const ESTADO_GENERADO   = 'generado';
    public const ESTADO_COMUNICADO = 'comunicado';
    public const ESTADO_NO_BONIFICABLE = 'no_bonificable';   // ningún participante a bonificar (decisión manual)

    protected $table = 'finalizaciones_grupo';

    protected $fillable = [
        'grupo_fundae_id', 'numero_accion', 'codigo_grupo', 'grupo_formativo_id',
        'cif', 'empresa_id', 'denominacion', 'fecha_inicio', 'fecha_fin', 'horas',
        'cofinanciacion_exigida_pct', 'estado', 'errores_count', 'avisos_count',
        'xml_path', 'generado_en', 'generado_por', 'comunicado_en',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'horas' => 'integer',
        'cofinanciacion_exigida_pct' => 'decimal:2',
        'generado_en' => 'datetime',
        'comunicado_en' => 'datetime',
    ];

    public function participantes(): HasMany
    {
        return $this->hasMany(FinalizacionGrupoParticipante::class)->orderBy('id');
    }

    /** Solo los marcados para bonificar: son los que van al XML y cuentan en los costes. */
    public function participantesBonificables(): HasMany
    {
        return $this->participantes()->where('bonificar', true);
    }

    public function costes(): HasMany
    {
        return $this->hasMany(FinalizacionGrupoCoste::class)->orderBy('id');
    }

    public function grupoFormativo(): BelongsTo
    {
        return $this->belongsTo(GrupoFormativo::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function grupoFundae(): BelongsTo
    {
        return $this->belongsTo(Grupo::class, 'grupo_fundae_id', 'grupo_id');
    }

    public function getCodigoAttribute(): string
    {
        return "{$this->numero_accion}/{$this->codigo_grupo}";
    }

    public function totalBonificacion(): float
    {
        return (float) $this->costes->sum(fn ($c) => $c->total_bonificable);
    }
}
