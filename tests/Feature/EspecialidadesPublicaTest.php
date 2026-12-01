<?php

namespace Tests\Feature;

use App\Models\Plato;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EspecialidadesPublicaTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_especialidades_traen_solo_destacados_disponibles_en_orden(): void
    {
        $this->seed(DatabaseSeeder::class);

        $respuesta = $this->getJson('/api/v1/especialidades')->assertOk();

        $respuesta->assertJsonCount(4, 'especialidades')
            ->assertJsonStructure([
                'especialidades' => [[
                    'id', 'categoria_id', 'nombre', 'descripcion', 'precio',
                    'etiquetas', 'foto', 'disponible', 'destacado', 'destacado_posicion',
                ]],
            ]);

        // Mismo orden que la query del endpoint: posicion ASC, id ASC.
        $esperados = Plato::query()
            ->disponibles()
            ->destacados()
            ->orderBy('destacado_posicion')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertSame($esperados, array_column($respuesta->json('especialidades'), 'id'));

        // La primera especialidad es el cebiche con su etiqueta "Más pedido".
        $this->assertSame('Cebiche clásico', $respuesta->json('especialidades.0.nombre'));
        $this->assertContains('Más pedido', $respuesta->json('especialidades.0.etiquetas'));
    }

    public function test_un_destacado_agotado_no_aparece(): void
    {
        $this->seed(DatabaseSeeder::class);

        Plato::query()->destacados()->firstOrFail()->forceFill(['disponible' => false])->save();

        $respuesta = $this->getJson('/api/v1/especialidades')->assertOk();

        $this->assertCount(3, $respuesta->json('especialidades'));
    }

    public function test_sin_destacados_devuelve_lista_vacia(): void
    {
        $this->seed(DatabaseSeeder::class);

        Plato::query()->destacados()->update(['destacado' => false]);

        $respuesta = $this->getJson('/api/v1/especialidades')->assertOk();

        $respuesta->assertJsonPath('especialidades', []);
    }
}
