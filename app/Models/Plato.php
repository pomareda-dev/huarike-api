<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Plato extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'platos';

    protected $fillable = [
        'categoria_id',
        'nombre',
        'descripcion',
        'precio',
        'etiquetas',
        'foto',
        'disponible',
        'destacado',
        'destacado_posicion',
    ];

    protected function casts(): array
    {
        return [
            'precio' => 'decimal:2',
            'etiquetas' => 'array',
            'disponible' => 'boolean',
            'destacado' => 'boolean',
            'destacado_posicion' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Categoria, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    /**
     * @param  Builder<Plato>  $query
     */
    public function scopeDisponibles(Builder $query): void
    {
        $query->where('disponible', true);
    }

    /**
     * Platos destacados para la sección "Especialidades" del home.
     *
     * @param  Builder<Plato>  $query
     */
    public function scopeDestacados(Builder $query): void
    {
        $query->where('destacado', true);
    }
}
