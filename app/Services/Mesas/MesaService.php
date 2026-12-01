<?php

namespace App\Services\Mesas;

use App\Enums\EstadoReserva;
use App\Exceptions\ReglaNegocioException;
use App\Models\Mesa;
use App\Models\Reserva;
use App\Support\Fechas;
use Illuminate\Support\Facades\DB;

/**
 * Mesas del salón (docs §5.2): numeración consecutiva, activación y borrado
 * protegido por las reservas futuras.
 */
class MesaService
{
    /**
     * @param  array{zona: string, capacidad: int}  $datos
     */
    public function crear(array $datos): Mesa
    {
        return DB::transaction(function () use ($datos): Mesa {
            // "mayor + 1" sobre las mesas existentes, incluidas las borradas,
            // para no reutilizar un número que aparece en reservas históricas.
            $siguiente = ((int) Mesa::withTrashed()->max('numero')) + 1;

            return Mesa::create([
                'numero' => $siguiente,
                'zona' => $datos['zona'],
                'capacidad' => $datos['capacidad'],
                'activa' => true,
            ]);
        });
    }

    /**
     * @param  array{zona: string, capacidad: int, activa?: bool}  $datos
     */
    public function actualizar(Mesa $mesa, array $datos): Mesa
    {
        $mesa->fill([
            'zona' => $datos['zona'],
            'capacidad' => $datos['capacidad'],
            'activa' => $datos['activa'] ?? $mesa->activa,
        ])->save();

        return $mesa;
    }

    public function desactivar(Mesa $mesa): Mesa
    {
        $mesa->forceFill(['activa' => false])->save();

        return $mesa;
    }

    public function activar(Mesa $mesa): Mesa
    {
        $mesa->forceFill(['activa' => true])->save();

        return $mesa;
    }

    /**
     * Una mesa con reservas futuras activas no se puede borrar.
     */
    public function eliminar(Mesa $mesa): void
    {
        $futuras = Reserva::query()
            ->where('mesa_id', $mesa->id)
            ->whereDate('fecha', '>=', now(config('huarike.zona_horaria'))->toDateString())
            ->whereNotIn('estado', ['cancelada', 'lista-espera'])
            ->count();

        if ($futuras > 0) {
            throw new ReglaNegocioException(
                'Esta mesa tiene reservas futuras activas. Cámbialas de mesa antes de eliminarla.',
                ['motivo' => 'mesa-con-reservas'],
            );
        }

        $mesa->delete();
    }

    /**
     * Asientos de las mesas activas (`asientosActivos`).
     */
    public function asientosActivos(): int
    {
        return (int) Mesa::query()->activas()->sum('capacidad');
    }

    /**
     * Ocupación de cada mesa hoy para el indicador del panel: si la mesa
     * está ocupada ahora (ventana de `duracion_minutos` desde el inicio de
     * la reserva), a qué hora libera y cuál es su próxima reserva del día.
     * Solo cuentan los estados que retienen mesa (`ocupanMesa`) y las
     * reservas de hoy con mesa asignada.
     *
     * @return array<int, array{ocupada: bool, libre_a: ?string, proxima_reserva: ?string}>
     */
    public function ocupacionPorMesa(): array
    {
        $ahora = Fechas::ahora();
        $hoy = $ahora->toDateString();
        $duracion = (int) config('huarike.duracion_minutos', 90);

        $reservas = Reserva::query()
            ->whereDate('fecha', $hoy)
            ->whereNotNull('mesa_id')
            ->whereIn('estado', EstadoReserva::ocupanMesa())
            ->orderBy('hora')
            ->get(['mesa_id', 'hora']);

        $porMesa = [];

        foreach ($reservas as $reserva) {
            $mesaId = (int) $reserva->mesa_id;
            $inicio = Fechas::instante($hoy, $reserva->hora);
            $fin = $inicio->addMinutes($duracion);

            $porMesa[$mesaId] ??= ['ocupada' => false, 'libre_a' => null, 'proxima_reserva' => null];

            // En curso: inicio ≤ ahora < fin. Ordenadas por hora, la última
            // ventana en curso es la que libera más tarde.
            if ($inicio->lessThanOrEqualTo($ahora) && $fin->greaterThan($ahora)) {
                $porMesa[$mesaId]['ocupada'] = true;
                $porMesa[$mesaId]['libre_a'] = $fin->format('H:i');

                continue;
            }

            // Próxima del día: primer inicio posterior a ahora.
            if ($porMesa[$mesaId]['proxima_reserva'] === null && $inicio->greaterThan($ahora)) {
                $porMesa[$mesaId]['proxima_reserva'] = $inicio->format('H:i');
            }
        }

        return $porMesa;
    }
}
