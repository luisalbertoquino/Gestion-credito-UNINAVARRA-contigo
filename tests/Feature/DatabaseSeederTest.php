<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_crea_los_usuarios_con_las_claves_configuradas(): void
    {
        config(['seeders.admin_password' => 'clave-admin-1', 'seeders.financiera_password' => 'clave-finan-1']);

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'administrador@uninavarra.edu.co')->sole();
        $financiera = User::where('email', 'financiera@uninavarra.edu.co')->sole();
        $this->assertTrue($admin->isAdmin());
        $this->assertFalse($financiera->isAdmin());
        $this->assertTrue(Hash::check('clave-admin-1', $admin->password));
        $this->assertTrue(Hash::check('clave-finan-1', $financiera->password));

        // Repetirlo con otras claves (o sin ellas) no toca a los usuarios existentes.
        config(['seeders.admin_password' => null, 'seeders.financiera_password' => 'otra-clave-1']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($admin->password, $admin->fresh()->password);
        $this->assertSame($financiera->password, $financiera->fresh()->password);
    }

    public function test_sin_claves_configuradas_no_crea_usuarios(): void
    {
        config(['seeders.admin_password' => null, 'seeders.financiera_password' => null]);

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('Debió exigir las contraseñas.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SEED_FINANCIERA_PASSWORD', $e->getMessage());
        }

        $this->assertSame(0, User::count());
    }
}
