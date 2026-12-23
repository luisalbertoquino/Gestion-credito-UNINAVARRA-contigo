<?php

namespace Tests\Feature;

use App\Models\DocumentoRequerido;
use App\Models\Estudio;
use App\Models\Parametro;
use App\Models\Programa;
use App\Models\User;
use Database\Seeders\DocumentoRequeridoSeeder;
use Database\Seeders\ParametroSeeder;
use Database\Seeders\ProgramaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pantallas por rol y flujo principal (calcular, guardar, historial, exportar).
 */
class SmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([ProgramaSeeder::class, ParametroSeeder::class, DocumentoRequeridoSeeder::class]);
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create(['role' => $rol]);
    }

    /** Matrícula 1.200.000, 50 % inicial, 6 cuotas sin interés: cuota de 100.000. */
    private function formulario(array $cambios = []): array
    {
        $programa = Programa::orderBy('orden')->first();
        $programa->update(['matricula' => 1200000, 'cuota_inicial_pct' => null, 'tasa_mensual' => null]);

        return array_merge([
            'est_nombre' => 'Ana',
            'est_apellidos' => 'Pérez',
            'est_doc' => '1001',
            'est_ingreso' => 0,
            'cod_nombre' => 'Luis',
            'cod_apellidos' => 'Rojas',
            'cod_actividad' => 'Empleado',
            'cod_ingreso' => 3000000,
            'cod_egresos' => 1000000,
            'programa_id' => $programa->id,
            'cuotaInicialPct' => 50,
            'numCuotas' => 6,
            'fechaMatricula' => '2027-01-15',
            'documentos' => array_fill_keys(
                ['ced_deudor', 'ced_codeudor', 'cert_laboral', 'colillas'],
                'https://example.com/doc.pdf'
            ),
        ], $cambios);
    }

    public static function pantallas(): array
    {
        return [
            'estudios' => ['/estudios', true],
            'historial' => ['/estudios/historial', true],
            'exportar' => ['/estudios/exportar', true],
            'perfil' => ['/profile', true],
            'parametros' => ['/parametros', false],
            'usuarios' => ['/usuarios', false],
        ];
    }

    #[DataProvider('pantallas')]
    public function test_acceso_por_rol(string $url, bool $financieraPuede): void
    {
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($this->usuario('admin'))->get($url)->assertOk();
        $this->actingAs($this->usuario('financiera'))->get($url)->assertStatus($financieraPuede ? 200 : 403);
    }

    public function test_usuario_autenticado_que_visita_login_va_al_dashboard(): void
    {
        $this->actingAs($this->usuario('financiera'))->get('/login')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect('/estudios');
    }

    public function test_calcular_credito(): void
    {
        $this->actingAs($this->usuario('financiera'))
            ->postJson('/estudios/calcular', $this->formulario())
            ->assertOk()
            ->assertJson([
                'valido' => true,
                'decision' => 'VERDE',
                'resumen' => ['matricula' => 1200000, 'cuotaInicial' => 600000, 'saldo' => 600000, 'nCuotas' => 6, 'cuota' => 100000],
            ])
            ->assertJsonCount(6, 'plan.filas')
            ->assertJsonPath('plan.filas.0.fecha', '2027-01-15')
            ->assertJsonPath('plan.filas.5.fecha', '2027-06-15')
            ->assertJsonPath('plan.filas.5.saldo', 0);
    }

    public function test_calcular_con_interes_y_fuera_de_rango(): void
    {
        $this->actingAs($this->usuario('financiera'));
        $datos = $this->formulario();
        Programa::find($datos['programa_id'])->update(['tasa_mensual' => 2]);

        $cuota = $this->postJson('/estudios/calcular', $datos)->assertOk()->json('resumen.cuota');
        $this->assertEqualsWithDelta(107115.49, $cuota, 0.01);

        $this->postJson('/estudios/calcular', ['cuotaInicialPct' => 10] + $datos)
            ->assertOk()
            ->assertJson(['valido' => false, 'pctValido' => false]);
    }

    public function test_guardar_ver_exportar_y_eliminar_estudio(): void
    {
        $financiera = $this->usuario('financiera');

        $this->actingAs($financiera)->post('/estudios', $this->formulario())
            ->assertRedirect('/estudios')
            ->assertSessionHas('status');

        $estudio = Estudio::sole();
        $this->assertSame('VERDE', $estudio->decision);
        $this->assertEquals(100000, $estudio->cuota);
        $this->assertSame($financiera->id, $estudio->user_id);
        $this->assertCount(4, $estudio->documentos);

        $this->get('/estudios/historial')->assertOk()->assertSee('Ana Pérez');
        $csv = $this->get('/estudios/exportar')->assertOk()->streamedContent();
        $this->assertStringContainsString('Ana Pérez', $csv);

        $this->delete("/estudios/{$estudio->id}")->assertForbidden();
        $this->assertModelExists($estudio);

        $this->actingAs($this->usuario('admin'))->delete("/estudios/{$estudio->id}")->assertRedirect();
        $this->assertModelMissing($estudio);
    }

    public function test_admin_actualiza_parametros_y_agrega_programa_y_documento(): void
    {
        $parametros = Parametro::actual()->refresh()->only([
            'cuota_inicial_minima_pct', 'min_cuotas', 'max_cuotas', 'umbral_verde', 'umbral_amarillo',
            'min_cobertura', 'nombre_institucion', 'texto_verde', 'subtexto_verde', 'texto_amarillo',
            'subtexto_amarillo', 'texto_rojo', 'subtexto_rojo',
        ]);
        $programas = Programa::orderBy('orden')->get()
            ->map->only(['id', 'grupo', 'nombre', 'matricula', 'cuota_inicial_pct', 'tasa_mensual'])->all();
        $programas[] = ['grupo' => 'Pregrado', 'nombre' => 'Programa nuevo', 'matricula' => 1000000, 'cuota_inicial_pct' => 40, 'tasa_mensual' => null];
        $documentos = DocumentoRequerido::orderBy('orden')->get()
            ->map(fn ($d) => ['id' => $d->id, 'nombre' => $d->nombre, 'siempre_requerido' => $d->siempre_requerido, 'actividades' => $d->actividades])->all();
        $documentos[] = ['nombre' => 'Documento nuevo', 'actividades' => ['Empleado']];

        $datos = ['tasa_mensual' => 1.5, 'programas' => $programas, 'documentos' => $documentos] + $parametros;

        $this->actingAs($this->usuario('financiera'))->put('/parametros', $datos)->assertForbidden();

        $this->actingAs($this->usuario('admin'))->put('/parametros', $datos)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertSame(1.5, Parametro::actual()->tasa_mensual);
        $this->assertSame(count($programas), Programa::count());
        $this->assertSame(count($documentos), DocumentoRequerido::count());
        $this->assertDatabaseHas('programas', ['nombre' => 'Programa nuevo', 'cuota_inicial_pct' => 40]);
        $this->assertDatabaseHas('documento_requeridos', ['clave' => 'documento_nuevo']);
    }

    public function test_admin_restaura_parametros_de_fabrica(): void
    {
        Parametro::actual()->update(['tasa_mensual' => 3]);

        $this->actingAs($this->usuario('admin'))->post('/parametros/restaurar')->assertSessionHas('status');

        $this->assertSame(0.0, Parametro::actual()->tasa_mensual);
        $this->assertSame(17, Programa::count());
    }

    public function test_admin_gestiona_usuarios(): void
    {
        $admin = $this->usuario('admin');
        $datos = ['name' => 'Nuevo', 'email' => 'nuevo@example.com', 'password' => 'clave-segura-1', 'role' => 'financiera'];

        $this->actingAs($this->usuario('financiera'))->post('/usuarios', $datos)->assertForbidden();

        $this->actingAs($admin)->post('/usuarios', $datos)->assertSessionHasNoErrors();
        $nuevo = User::where('email', 'nuevo@example.com')->sole();

        $this->put("/usuarios/{$nuevo->id}", ['name' => 'Editado', 'password' => ''] + $datos)->assertSessionHasNoErrors();
        $this->assertSame('Editado', $nuevo->refresh()->name);

        $this->delete("/usuarios/{$admin->id}")->assertSessionHas('error');
        $this->assertModelExists($admin);
        $this->delete("/usuarios/{$nuevo->id}")->assertSessionHas('status');
        $this->assertModelMissing($nuevo);

        $this->post('/logout');
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
    }
}
