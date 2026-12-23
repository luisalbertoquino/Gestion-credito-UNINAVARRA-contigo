<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_la_raiz_redirige_a_estudios(): void
    {
        $this->get('/')->assertRedirect('/estudios');
    }

    public function test_no_se_exponen_rutas_innecesarias(): void
    {
        $this->get('/up')->assertNotFound();
        $this->get('/api/user')->assertNotFound();
        $this->get('/sanctum/csrf-cookie')->assertNotFound();
    }
}
