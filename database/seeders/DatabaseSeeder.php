<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->crearUsuario('financiera@uninavarra.edu.co', 'Financiera UNINAVARRA', 'financiera', 'SEED_FINANCIERA_PASSWORD');
        $this->crearUsuario('administrador@uninavarra.edu.co', 'Administrador UNINAVARRA', 'admin', 'SEED_ADMIN_PASSWORD');

        $this->call([
            ProgramaSeeder::class,
            ParametroSeeder::class,
            DocumentoRequeridoSeeder::class,
        ]);
    }

    /**
     * Crea el usuario inicial solo si no existe; uno existente no se modifica.
     */
    private function crearUsuario(string $email, string $nombre, string $rol, string $variable): void
    {
        if (User::where('email', $email)->exists()) {
            return;
        }

        $password = (string) config("seeders.{$rol}_password");

        if (strlen($password) < 8) {
            throw new RuntimeException("Define {$variable} en .env (mínimo 8 caracteres) para crear {$email}.");
        }

        User::create(['name' => $nombre, 'email' => $email, 'password' => $password, 'role' => $rol]);
    }
}
