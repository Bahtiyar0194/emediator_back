<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

class ContactsTest extends DatabaseTestCase
{
    public function test_site_gets_operator_details_without_login()
    {
        DB::table('operator_details')->update(['phone' => '+77005556677', 'city_kk' => 'Тестқала']);

        $this->getJson('/api/v1/contacts')->assertOk()->assertJson([
            'phone' => '+77005556677',
            'phone_format' => '+7 (700) 555 6677',
            'city' => ['kk' => 'Тестқала'],
        ])->assertJsonStructure([
            'email', 'bin', 'postal_code', 'founder', 'legal_name' => ['ru', 'kk'], 'street' => ['ru', 'kk'],
            'legal_address' => ['ru', 'kk', 'map_link'],
        ])->assertJsonMissing(['bik' => 'CASPKZKA']);

        DB::table('operator_details')->delete();
        $this->getJson('/api/v1/contacts')->assertNotFound();
    }

    public function test_owner_edits_operator_details()
    {
        $this->createUser(self::ADMIN, [5, 4]);
        $form = $this->loginAs(self::ADMIN)->getJson('/api/v1/operator')->assertOk()->json('details');

        // Без изменений форма сохраняется: перенесённые данные проходят проверку
        $this->postJson('/api/v1/operator', $form)->assertOk();

        $this->postJson('/api/v1/operator', [
            'iin' => '970803400549', 'phone' => '+7 (700) 555', 'map_link' => 'javascript:alert(1).x', 'city_ru' => ' ',
        ] + $form)->assertStatus(422)->assertJsonValidationErrors(['iin', 'phone', 'map_link', 'city_ru'], null);
        $this->assertSame($form['iin'], DB::table('operator_details')->value('iin'));

        $this->postJson('/api/v1/operator', [
            'phone' => '+7 (700) 555-6677', 'city_ru' => ' Тестоград ', 'vat_percent' => '16,5', 'bank_iik' => '',
        ] + $form)->assertOk()->assertJson(['contacts' => ['phone_format' => '+7 (700) 555 6677', 'city' => ['ru' => 'Тестоград']]]);
        $this->assertDatabaseHas('operator_details', ['phone' => '+77005556677', 'city_ru' => 'Тестоград', 'vat_percent' => 16.5, 'bank_iik' => null]);
        $this->assertSame(1, DB::table('operator_details')->count());
    }

    public function test_others_cannot_see_or_edit_operator_details()
    {
        $this->getJson('/api/v1/operator')->assertUnauthorized();
        $this->createUser(self::ADMIN, [1, 2, 4]);
        $this->loginAs(self::ADMIN)->getJson('/api/v1/operator')->assertForbidden();
        $this->postJson('/api/v1/operator', [])->assertForbidden();
    }
}
