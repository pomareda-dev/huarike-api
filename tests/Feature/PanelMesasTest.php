<?php

namespace Tests\Feature;

use App\Models\Mesa;
use App\Models\Reserva;
use App\Models\User;
use App\Support\Fechas;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class PanelMesasTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'America/Lima'));

        $this->token = User::query()
            ->where('correo', 'ana.quispe@elhuarike.pe')
            ->firstOrFail()
            ->createToken('spa')
            ->plainTextToken;
    }

    public function test_el_panel_lista_todas_las_mesas_y_los_asientos_activos(): void
    {
        Mesa::query()->where('numero', 12)->firstOrFail()->forceFill(['activa' => false])->save();

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonCount(12, 'mesas')
            ->assertJsonPath('asientos_activos', 36);
    }

    public function test_crea_una_mesa_con_el_numero_siguiente(): void
    {
        $this->withToken($this->token)->postJson('/api/v1/panel/mesas', [
            'zona' => 'Terraza',
            'capacidad' => 4,
        ])->assertCreated()
            ->assertJsonPath('data.numero', 13)
            ->assertJsonPath('data.zona', 'Terraza')
            ->assertJsonPath('data.activa', true);
    }

    public function test_valida_zona_y_capacidad(): void
    {
        $this->withToken($this->token)->postJson('/api/v1/panel/mesas', [
            'zona' => 'Barra',
            'capacidad' => 12,
        ])->assertStatus(422)
            ->assertJsonPath('errors.zona.0', 'Elige una zona del salón')
            ->assertJsonPath('errors.capacidad.0', 'La capacidad debe ser un número entre 1 y 8');
    }

    public function test_edita_zona_y_capacidad(): void
    {
        $mesa = Mesa::query()->where('numero', 2)->firstOrFail();

        $this->withToken($this->token)->patchJson("/api/v1/panel/mesas/{$mesa->id}", [
            'zona' => 'Salón',
            'capacidad' => 8,
        ])->assertOk()
            ->assertJsonPath('data.zona', 'Salón')
            ->assertJsonPath('data.capacidad', 8);
    }

    public function test_desactivar_una_mesa_la_saca_del_sitio_publico(): void
    {
        $mesa = Mesa::query()->where('numero', 8)->firstOrFail();

        $this->withToken($this->token)->patchJson("/api/v1/panel/mesas/{$mesa->id}/desactivar")
            ->assertOk()
            ->assertJsonPath('data.activa', false);

        $publicas = collect($this->getJson('/api/v1/mesas')->json('mesas'))->pluck('numero')->all();
        $this->assertNotContains(8, $publicas);

        $this->withToken($this->token)->patchJson("/api/v1/panel/mesas/{$mesa->id}/activar")
            ->assertOk()
            ->assertJsonPath('data.activa', true);
    }

    public function test_no_elimina_una_mesa_con_reservas_futuras(): void
    {
        $mesa = Mesa::query()->where('numero', 4)->firstOrFail();

        Reserva::create([
            'folio' => 'HRK-7001',
            'nombre' => 'Cliente futuro',
            'correo' => 'futuro@correo.pe',
            'telefono' => '987654321',
            'fecha' => Fechas::hoy()->addDay()->toDateString(),
            'hora' => '20:00',
            'personas' => 2,
            'mesa_id' => $mesa->id,
            'estado' => 'confirmada',
            'subtotal' => 0,
        ]);

        $this->withToken($this->token)->deleteJson("/api/v1/panel/mesas/{$mesa->id}")
            ->assertStatus(409)
            ->assertJsonPath('motivo', 'mesa-con-reservas');

        $this->assertNotSoftDeleted('mesas', ['id' => $mesa->id]);
    }

    public function test_elimina_con_soft_delete_una_mesa_sin_reservas_futuras(): void
    {
        $mesa = Mesa::query()->where('numero', 11)->firstOrFail();

        $this->withToken($this->token)->deleteJson("/api/v1/panel/mesas/{$mesa->id}")->assertOk();

        $this->assertSoftDeleted('mesas', ['id' => $mesa->id]);
    }

    public function test_un_cliente_no_administra_mesas(): void
    {
        $cliente = User::query()->where('correo', 'demo@elhuarike.com')->firstOrFail();
        $token = $cliente->createToken('spa')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/panel/mesas')->assertStatus(403);
        $this->withToken($token)->postJson('/api/v1/panel/mesas', ['zona' => 'Salón', 'capacidad' => 2])
            ->assertStatus(403);
    }

    public function test_marca_una_mesa_ocupada_y_a_que_hora_libera(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        $this->crearReserva($mesa->id, '12:00');
        $this->crearReserva($mesa->id, '20:00');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', true)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', '13:30')
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', '20:00');
    }

    public function test_una_mesa_libre_muestra_su_proxima_reserva_de_hoy(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        $this->crearReserva($mesa->id, '20:00');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', false)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', null)
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', '20:00');
    }

    public function test_una_mesa_sin_reservas_de_hoy_queda_libre_sin_proxima(): void
    {
        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', false)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', null)
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', null);
    }

    public function test_las_reservas_canceladas_no_ocupan_la_mesa(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        $this->crearReserva($mesa->id, '12:00', 'cancelada');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', false)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', null)
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', null);
    }

    public function test_la_reserva_que_termina_exacto_ahora_ya_no_ocupa_la_mesa(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        // Ventana 11:00 + 90 min = 12:30 exacto: la mesa ya está libre.
        $this->crearReserva($mesa->id, '11:00');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', false)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', null)
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', null);
    }

    public function test_la_reserva_que_empieza_exacto_ahora_ya_ocupa_la_mesa(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        $this->crearReserva($mesa->id, '12:30');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', true)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', '14:00');
    }

    public function test_las_reservas_de_otro_dia_no_cuentan_para_hoy(): void
    {
        $mesa = Mesa::query()->where('numero', 1)->firstOrFail();

        $this->crearReserva($mesa->id, '12:00', 'confirmada', '2026-11-24');
        $this->crearReserva($mesa->id, '20:00', 'confirmada', '2026-11-26');
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:30:00', 'America/Lima'));

        $this->withToken($this->token)->getJson('/api/v1/panel/mesas')
            ->assertOk()
            ->assertJsonPath('mesas.0.ocupacion.ocupada', false)
            ->assertJsonPath('mesas.0.ocupacion.libre_a', null)
            ->assertJsonPath('mesas.0.ocupacion.proxima_reserva', null);
    }

    public function test_el_sitio_publico_no_expone_la_ocupacion_por_mesa(): void
    {
        $mesas = $this->getJson('/api/v1/mesas')->assertOk()->json('mesas');

        $this->assertNotEmpty($mesas);

        foreach ($mesas as $mesa) {
            $this->assertArrayNotHasKey('ocupacion', $mesa);
        }
    }

    /**
     * Reserva mínima para los tests de ocupación.
     */
    private function crearReserva(int $mesaId, string $hora, string $estado = 'confirmada', string $fecha = '2026-11-25'): Reserva
    {
        return Reserva::create([
            'folio' => 'HRK-'.Str::upper(Str::random(8)),
            'nombre' => 'Cliente ocupación',
            'correo' => 'ocupacion@correo.pe',
            'telefono' => '987654321',
            'fecha' => $fecha,
            'hora' => $hora,
            'personas' => 2,
            'mesa_id' => $mesaId,
            'estado' => $estado,
            'subtotal' => 0,
        ]);
    }
}
