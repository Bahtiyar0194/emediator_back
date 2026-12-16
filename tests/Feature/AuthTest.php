<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;
use Tests\Support\FakeSigex;

class AuthTest extends DatabaseTestCase
{
    public function test_first_login_creates_the_user_and_the_next_one_finds_them()
    {
        $this->loginAs(self::USER);
        $this->loginAs(self::USER);

        $this->assertSame(1, User::where('iin', self::USER['iin'])->count());

        $this->getJson('/api/v1/auth/me')->assertOk()->assertJson([
            'iin' => self::USER['iin'],
            'last_name' => 'Тестов',
            'first_name' => 'Айдар',
            'given_name' => 'Серикович',
            'roles' => [['role_type_slug' => 'user']],
        ]);
    }

    public function test_rejected_signature()
    {
        $this->postJson('/api/v1/auth/login', ['lang' => 'ru', 'sigex' => ['nonce' => 'n', 'signature' => 'garbage']])
            ->assertStatus(400)->assertJson(['code' => 4556]);

        $this->assertSame(0, User::count());
    }

    public function test_banned_user_cannot_login()
    {
        $user = $this->createUser(self::USER);
        User::where('user_id', $user->user_id)->update(['status_type_id' => 2]);

        $this->postJson('/api/v1/auth/login', ['lang' => 'ru', 'sigex' => ['signature' => FakeSigex::signature(self::USER)]])
            ->assertStatus(403)->assertJson(['code' => 4570]);
    }

    public function test_logout_revokes_the_token()
    {
        $this->loginAs(self::USER)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_token_works_for_thirty_days()
    {
        $this->loginAs(self::USER);

        Carbon::setTestNow(now()->addDays(29));
        $this->getJson('/api/v1/auth/me')->assertOk();

        Carbon::setTestNow(now()->addDays(2));
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    // Токены, выданные до обновления, должны работать: люди не входят заново
    public function test_existing_token_format_is_accepted()
    {
        $user = $this->createUser(self::USER);
        $plain = str_repeat('a', 40);
        $id = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => User::class, 'tokenable_id' => $user->user_id, 'name' => 'API Token',
            'token' => hash('sha256', $plain), 'abilities' => '["*"]', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withToken("$id|$plain")->getJson('/api/v1/auth/me')->assertOk()->assertJson(['user_id' => $user->user_id]);
    }

    public function test_login_by_qr_and_return_from_the_app()
    {
        $nonce = $this->postJson('/api/v1/auth/get_token')->assertOk()->json('nonce');
        $qr = $this->postJson('/api/v1/auth/get_qr', ['data' => $nonce, 'mode' => 'auth'])->assertOk();

        // Картинка QR — настоящий PNG
        $this->assertSame("\x89PNG", substr(base64_decode($qr->json('qrCode')), 0, 4));

        $this->postJson('/api/v1/auth/send_qr', ['url' => $qr->json('signURL'), 'data' => $nonce, 'title' => ['nameRu' => 'Вход']])
            ->assertOk()->assertJson(['url' => $qr->json('signURL')]);

        // До подписи возврат из приложения ждёт, после — один раз отдаёт токен
        $return = ['token' => hash_hmac('sha256', $nonce, config('app.key')), 'lang' => 'ru'];
        $this->postJson('/api/v1/auth/by_token', $return)->assertStatus(202);

        $this->sigex->phoneSignature = FakeSigex::signature(self::USER);
        $this->postJson('/api/v1/auth/sign_qr', ['url' => $qr->json('signURL'), 'data' => $nonce, 'lang' => 'ru', 'mode' => 'auth'])
            ->assertOk()->assertJsonStructure(['token']);

        $token = $this->postJson('/api/v1/auth/by_token', $return)->assertOk()->json('token');
        $this->postJson('/api/v1/auth/by_token', $return)->assertStatus(400);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJson(['iin' => self::USER['iin']]);
    }

    public function test_return_link_expires()
    {
        $nonce = 'nonce';
        $this->postJson('/api/v1/auth/get_qr', ['data' => $nonce, 'mode' => 'auth'])->assertOk();
        Carbon::setTestNow(now()->addMinutes(16));

        $this->postJson('/api/v1/auth/by_token', ['token' => hash_hmac('sha256', $nonce, config('app.key')), 'lang' => 'ru'])
            ->assertStatus(400)->assertJson(['code' => 4800]);
    }

    public function test_only_sigex_addresses_are_requested()
    {
        foreach (['https://evil.test/api/egovQr/1', 'https://sigex.kz/api/egovQr/../auth', 'http://sigex.kz/api/egovQr/1'] as $url) {
            $this->postJson('/api/v1/auth/send_qr', ['url' => $url, 'data' => 'x', 'title' => ['nameRu' => 'x']])->assertStatus(422);
            $this->postJson('/api/v1/auth/sign_qr', ['url' => $url, 'data' => 'x', 'lang' => 'ru', 'mode' => 'auth'])->assertStatus(422);
        }
    }
}
