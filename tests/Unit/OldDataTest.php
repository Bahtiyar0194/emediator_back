<?php

namespace Tests\Unit;

use Illuminate\Encryption\Encrypter;
use PHPUnit\Framework\TestCase;

// Строка зашифрована Laravel 8. Если новая версия её не прочтёт, пропадёт доступ
// к соглашениям, профилям и PDF
class OldDataTest extends TestCase
{
    const ENCRYPTED_BY_LARAVEL_8 = 'eyJpdiI6IitvaGFjbXlMTk00amYvVFlTcGdydHc9PSIsInZhbHVlIjoiZUxSN0ZTNkQ3eXVTY3BDV3NReXEwVTVadk12dnJwYkprVUFsZDd1UmFvc3JIdWZoTnZ0cEU3WHE0L0hEZTZXWCIsIm1hYyI6IjFjOGFjYWM4ZWE1OWMzZjkxMjc3NzNhOTZiNmM3ODE3NjUwMzJkOWFiYmNmNjlkMGQ4Nzc3NzEyNTYzNGJkZjQiLCJ0YWciOiIifQ==';

    public function test_data_encrypted_before_the_upgrade_is_readable()
    {
        $encrypter = new Encrypter(str_repeat('k', 32), 'AES-256-CBC');

        $this->assertSame('Қолхат: 1 200 000 тенге', $encrypter->decryptString(self::ENCRYPTED_BY_LARAVEL_8));
    }
}
