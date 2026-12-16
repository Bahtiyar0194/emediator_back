<?php

namespace Tests\Feature;

use App\Support\DocumentFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\DatabaseTestCase;

// Страница /document?q=uuid: участник — по входу, гость — по 4 цифрам телефона стороны
class DocumentAccessTest extends DatabaseTestCase
{
    private $uuid;

    protected function setUp(): void
    {
        parent::setUp();

        $mediator = $this->createMediator();
        $this->uuid = $this->loginAs(self::USER)
            ->postJson('/api/v1/agreement/save', $this->form($mediator->user_id))->assertOk()->json('uuid');
        $this->asGuest();
    }

    public function test_guest_needs_the_phone()
    {
        $this->getJson("/api/v1/document/get/$this->uuid")->assertStatus(401)->assertJson(['code' => 4900]);
        $this->getJson("/api/v1/document/get/$this->uuid?phone=0000")->assertStatus(403)->assertJson(['code' => 4902, 'attempts_left' => 9]);

        $response = $this->getJson("/api/v1/document/get/$this->uuid?phone=2233")->assertOk()
            ->assertJson(['type' => 'agreement', 'signed_file' => true]);

        // Телефоны и адреса сторон наружу не отдаём
        $this->assertStringNotContainsString('111-22-33', $response->getContent());
        $this->assertStringNotContainsString('street', $response->getContent());
    }

    public function test_phone_check_locks_after_ten_mistakes()
    {
        for ($i = 0; $i < 10; $i++) {
            Cache::flush(); // ограничение частоты проверяем не здесь
            $this->getJson("/api/v1/document/get/$this->uuid?phone=0000");
        }

        Cache::flush();
        $this->getJson("/api/v1/document/get/$this->uuid?phone=2233")->assertStatus(423)->assertJson(['code' => 4903]);
        $this->loginAs(self::USER)->getJson("/api/v1/document/get/$this->uuid")->assertOk();
    }

    public function test_requests_are_throttled()
    {
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/v1/document/get/unknown')->assertStatus(404);
        }

        $this->getJson('/api/v1/document/get/unknown')->assertStatus(429);
    }

    public function test_stranger_is_refused()
    {
        $this->loginAs(self::STRANGER)->getJson("/api/v1/document/get/$this->uuid")
            ->assertStatus(403)->assertJson(['code' => 4901]);
    }

    public function test_files_are_decrypted_for_participants()
    {
        $this->loginAs(self::SECOND);
        $pdf = $this->get("/api/v1/document/get_file/agreement/signed/$this->uuid")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertTrue(DocumentFiles::get('agreement', 'signed', $this->uuid) === $pdf->getContent());

        $original = $this->getJson("/api/v1/document/get_file/agreement/original/$this->uuid")->assertOk()->json('data');
        $this->assertTrue(DocumentFiles::get('agreement', 'original', $this->uuid) === base64_decode($original));

        $this->getJson("/api/v1/document/get_file/agreement/secret/$this->uuid")->assertStatus(400);
        $this->asGuest()->getJson("/api/v1/document/get_file/agreement/signed/$this->uuid")->assertStatus(401);
    }

    // Старые открытые PDF читаются и переносятся в зашифрованное хранилище
    public function test_legacy_open_files()
    {
        $path = DocumentFiles::legacyPath('agreement', 'signed', $this->uuid);
        File::delete(DocumentFiles::path('agreement', 'signed', $this->uuid));
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '%PDF-old');

        $this->assertSame('%PDF-old', DocumentFiles::get('agreement', 'signed', $this->uuid));
        $this->artisan('documents:encrypt-files')->assertExitCode(0);
        $this->assertFalse(File::exists($path));
        $this->assertSame('%PDF-old', DocumentFiles::get('agreement', 'signed', $this->uuid));
    }
}
