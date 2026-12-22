<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\DatabaseTestCase;

class MediatorApplicationTest extends DatabaseTestCase
{
    const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF скан";

    private function application(array $overrides = []): array
    {
        return array_replace([
            'lang' => 'ru',
            'phone' => '+7 (701) 555-44-33',
            'email' => 'new@example.test',
            'location_id' => 3,
            'association_name_short' => 'ОО «Новое»',
            'association_name_full' => 'Новый центр медиации',
            'cert_num' => '1001',
            'cert_date' => '2025-02-03',
            'registry_url' => 'https://example.test/registry',
            'languages' => ['ru', 'kk', 'ru'],
            'specializations' => ['family'],
            'about' => 'Веду семейные споры',
            'consent' => '1',
            'certificate' => $this->pdf(),
        ], $overrides);
    }

    private function pdf(string $bytes = self::PDF): UploadedFile
    {
        // Настоящий файл, а не fake(): у того тип определяется по имени, а не по содержимому
        File::ensureDirectoryExists($this->storage);
        $path = $this->storage . '/upload-' . bin2hex(random_bytes(4));
        File::put($path, $bytes);

        return new UploadedFile($path, 'cert.pdf', 'application/pdf', null, true);
    }

    private function submit(array $overrides = [])
    {
        return $this->post('/api/v1/cabinet/application', $this->application($overrides), ['Accept' => 'application/json']);
    }

    private function admin(): self
    {
        if (!$this->userId(self::ADMIN)) {
            $this->createUser(self::ADMIN, [1, 4]);
        }

        return $this->loginAs(self::ADMIN);
    }

    private function certificates(): int
    {
        $dir = $this->storage . '/app/private/certificates';

        return File::isDirectory($dir) ? count(File::files($dir)) : 0;
    }

    private function row()
    {
        return DB::table('mediator_applications')->orderByDesc('id')->first();
    }

    public function test_new_mediator_from_application_to_role()
    {
        $id = $this->loginAs(self::USER)->submit()->assertOk()->json('id');
        $this->submit()->assertStatus(422); // вторую, пока ждёт первая, — нельзя

        // Анкета и скан зашифрованы
        $this->assertStringNotContainsString('1001', $this->row()->data);
        $file = File::files($this->storage . '/app/private/certificates')[0];
        $this->assertStringNotContainsString('PDF', File::get($file->getPathname()));
        $this->assertSame(self::PDF, $this->get('/api/v1/cabinet/certificate')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent());

        $list = $this->admin()->getJson('/api/v1/mediator_applications?status=pending&search=Тестов')->assertOk()
            ->assertJsonCount(1, 'applications')->assertJson(['pending' => 1, 'total' => 1]);
        $this->assertSame(['kk', 'ru'], $list->json('applications.0.data.languages'));
        $this->assertFalse($list->json('applications.0.is_mediator'));
        $this->assertNotEmpty($list->json('locations.3'));
        $this->get("/api/v1/mediator_applications/$id/certificate")->assertOk();

        $this->postJson("/api/v1/mediator_applications/$id/approve")->assertOk();
        $this->postJson("/api/v1/mediator_applications/$id/approve")->assertStatus(422);
        $this->getJson('/api/v1/mediator_applications/pending-count')->assertJson(['pending' => 0]);

        $userId = $this->userId(self::USER);
        $this->assertSame(1, DB::table('users_roles')->where(['user_id' => $userId, 'role_type_id' => 3])->count());
        $this->assertSame(\App\Services\SignatureBalance::WELCOME, (int) DB::table('signature_transactions')->where('user_id', $userId)->sum('amount'));

        $profile = $this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')->assertOk();
        $this->assertSame('1001', $profile->json('mediator.cert_num'));
        $this->assertSame(['family'], $profile->json('mediator.specializations'));
        $this->assertSame('+7 (701) 555-44-33', $profile->json('contacts.phone'));
        $this->assertTrue($profile->json('has_certificate'));
        $this->getJson('/api/v1/auth/me')->assertJson(['current_role_id' => 3]);

        // Его можно выбрать в соглашении
        $this->loginAs(self::SECOND)->postJson('/api/v1/agreement/save', $this->form($userId, [
            'agreement_parties' => [$this->party(self::SECOND, '+7 (702) 444-55-66'), $this->party(self::ATTORNEY, '+7 (702) 444-55-67')],
        ]))->assertOk();

        // Анкета не попадает в документ и к его сторонам
        $snapshot = json_decode(Crypt::decryptString(
            DB::table('agreement_parties')->where('is_mediator', 1)->value('party_snapshot')
        ), true);
        $this->assertSame('1001', $snapshot['mediator']['cert_num']);
        $this->assertArrayNotHasKey('cert_file', $snapshot['mediator']);
        $this->assertArrayNotHasKey('about', $snapshot['mediator']);
    }

    public function test_change_of_data_keeps_the_old_until_approved()
    {
        $mediator = $this->createMediator();
        $roles = DB::table('users_roles')->where('user_id', $mediator->user_id)->count();

        $this->loginAs(self::MEDIATOR)->submit()->assertOk();
        $this->getJson('/api/v1/cabinet/profile')->assertOk()
            ->assertJson(['mediator' => ['cert_num' => '777'], 'application' => ['status' => 'pending', 'data' => ['cert_num' => '1001']]]);

        $this->admin()->getJson('/api/v1/mediator_applications')->assertJson([
            'applications' => [['is_mediator' => true, 'new_certificate' => true, 'current' => ['cert_num' => '777']]],
        ]);
        $this->postJson('/api/v1/mediator_applications/' . $this->row()->id . '/approve')->assertOk();

        $this->assertSame(['1001'], DB::table('mediators')->pluck('cert_num')->all());
        $this->assertSame($roles, DB::table('users_roles')->where('user_id', $mediator->user_id)->count());
        $this->assertSame(1, DB::table('signature_transactions')->count()); // стартовые подписи — один раз
        // Следующее изменение — с прежним сканом
        $this->loginAs(self::MEDIATOR)->submit(['certificate' => null])->assertOk();
        $this->getJson('/api/v1/cabinet/profile')
            ->assertJson(['application' => ['has_certificate' => true, 'new_certificate' => false]]);

        // Адрес из профиля не затёрт
        $data = json_decode(Crypt::decryptString(DB::table('users')->where('user_id', $mediator->user_id)->value('data')), true);
        $this->assertSame('Тестовая', $data['location']['street']);
    }

    public function test_approval_does_not_unblock_a_mediator()
    {
        $this->createMediator();
        DB::table('mediators')->update(['status_type_id' => 2]);
        $this->loginAs(self::MEDIATOR)->submit()->assertOk();
        $this->admin()->postJson('/api/v1/mediator_applications/' . $this->row()->id . '/approve')->assertOk();

        $this->assertSame(2, (int) DB::table('mediators')->value('status_type_id'));
    }

    public function test_returned_application_is_corrected()
    {
        $id = $this->loginAs(self::USER)->submit()->assertOk()->json('id');

        $this->admin()->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'returned'])
            ->assertStatus(422)->assertJsonStructure(['comment']);
        $this->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'returned', 'comment' => 'Скан не читается'])->assertOk();

        $this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')
            ->assertJson(['application' => ['status' => 'returned', 'comment' => 'Скан не читается']]);

        // Новый скан заменяет прежний, заявка та же
        $this->assertSame($id, $this->submit(['certificate' => $this->pdf(self::PDF . ' 2')])->assertOk()->json('id'));
        $this->assertSame(1, $this->certificates());
        $this->assertSame(self::PDF . ' 2', $this->get('/api/v1/cabinet/certificate')->getContent());

        // Без нового скана остаётся этот же
        $this->admin()->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'returned', 'comment' => 'Номер'])->assertOk();
        $this->loginAs(self::USER)->submit(['certificate' => null])->assertOk();
        $this->assertSame(1, $this->certificates());
    }

    public function test_rejected_user_gets_no_role_and_may_apply_again()
    {
        $id = $this->loginAs(self::USER)->submit()->assertOk()->json('id');
        $this->admin()->postJson("/api/v1/mediator_applications/$id/decline", ['status' => 'rejected', 'comment' => 'Нет в реестре'])->assertOk();

        $this->assertSame(0, DB::table('mediators')->count());
        $this->assertNotSame($id, $this->loginAs(self::USER)->submit()->assertOk()->json('id'));
    }

    public function test_removed_mediator_returns_by_application()
    {
        $mediator = $this->createMediator();
        $record = DB::table('mediators')->value('id');
        DB::table('users_roles')->where('user_id', $mediator->user_id)->where('role_type_id', 3)->delete();
        DB::table('mediators')->update(['status_type_id' => 2]);

        $id = $this->loginAs(self::MEDIATOR)->submit()->assertOk()->json('id');
        $this->admin()->postJson("/api/v1/mediator_applications/$id/approve")->assertOk();

        $this->assertEquals([$record, 1, '1001'], [
            DB::table('mediators')->value('id'), DB::table('mediators')->value('status_type_id'), DB::table('mediators')->value('cert_num'),
        ]);
        $this->assertTrue(User::find($mediator->user_id)->hasRole('mediator'));
    }

    public function test_withdrawal_removes_the_application_and_the_scan()
    {
        $this->loginAs(self::USER)->submit()->assertOk();
        $this->postJson('/api/v1/cabinet/application/withdraw')->assertOk();
        $this->postJson('/api/v1/cabinet/application/withdraw')->assertStatus(422);

        $this->assertNull($this->row());
        $this->assertSame(0, $this->certificates());
    }

    public function test_application_validation()
    {
        $this->loginAs(self::USER);

        foreach ([
            'phone' => '+7 (701) 555', 'email' => 'нет', 'location_id' => 1, 'cert_date' => '2027-01-01',
            'registry_url' => 'javascript:alert(1)', 'languages' => [], 'consent' => '0',
            'certificate' => null, 'about' => str_repeat('я', 1001),
        ] as $field => $value) {
            // Лимит отправок — не предмет этого теста
            \Illuminate\Support\Facades\Cache::flush();
            $this->submit([$field => $value])->assertStatus(422)->assertJsonStructure([$field]);
        }

        \Illuminate\Support\Facades\Cache::flush();
        $this->submit(['specializations' => ['magic']])->assertStatus(422);
        $this->submit(['certificate' => $this->pdf('<html><script>alert(1)</script></html>')])
            ->assertStatus(422)->assertJson(['certificate' => ['Подойдёт PDF, JPG или PNG']]);
        $this->assertNull($this->row());
        $this->assertSame(0, $this->certificates());
    }

    public function test_applications_are_closed_for_others()
    {
        $this->getJson('/api/v1/cabinet/profile')->assertStatus(401);

        $id = $this->loginAs(self::USER)->submit()->assertOk()->json('id');
        $this->createMediator();
        $this->loginAs(self::MEDIATOR);

        $this->getJson('/api/v1/mediator_applications')->assertStatus(403);
        $this->getJson("/api/v1/mediator_applications/$id/certificate")->assertStatus(403);
        $this->postJson("/api/v1/mediator_applications/$id/approve")->assertStatus(403);
        $this->postJson("/api/v1/mediator_applications/$id/decline")->assertStatus(403);
        $this->getJson('/api/v1/cabinet/certificate')->assertStatus(404); // чужой скан не виден
    }

    public function test_avatar()
    {
        $this->loginAs(self::USER);
        $upload = function (UploadedFile $file) {
            return $this->post('/api/v1/cabinet/avatar', ['photo' => $file], ['Accept' => 'application/json']);
        };

        $first = $upload(UploadedFile::fake()->image('a.png', 900, 1200))->assertOk()->json('avatar');
        $response = $this->get("/api/v1/auth/get_avatar/$first")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $size = getimagesize($response->baseResponse->getFile()->getPathname());
        $this->assertSame([640, 640], [$size[0], $size[1]]);

        // Новое фото заменяет прежнее
        $second = $upload(UploadedFile::fake()->image('b.jpg', 300, 200))->assertOk()->json('avatar');
        $this->get("/api/v1/auth/get_avatar/$first")->assertStatus(404);
        $this->assertSame($second, DB::table('users')->where('user_id', $this->userId(self::USER))->value('avatar'));

        $upload(UploadedFile::fake()->createWithContent('c.jpg', '<?php echo 1;'))->assertStatus(422);
        $this->get('/api/v1/auth/get_avatar/..%2F..%2F.env')->assertStatus(404);

        $this->postJson('/api/v1/cabinet/avatar/delete')->assertOk()->assertJson(['avatar' => null]);
        $this->get("/api/v1/auth/get_avatar/$second")->assertStatus(404);
    }
}
