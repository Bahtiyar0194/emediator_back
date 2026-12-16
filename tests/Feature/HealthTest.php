<?php

namespace Tests\Feature;

use Tests\DatabaseTestCase;

class HealthTest extends DatabaseTestCase
{
    // Этот ответ ждёт monitor:site
    public function test_health_page()
    {
        $this->get('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
