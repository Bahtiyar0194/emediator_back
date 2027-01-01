<?php

namespace Tests\Feature;

use App\Services\AgreementService;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

// Ф.И.О. медиатора в родительном падеже: профиль, исправление медиатором, шапка соглашения
class MediatorGenitiveTest extends DatabaseTestCase
{
    const AUTO = 'Медиаторова Бауыржана Аскаровича';

    public function test_profile_offers_the_declined_name()
    {
        $this->createMediator();

        $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertOk()
            ->assertJsonPath('name_genitive', ['value' => self::AUTO, 'auto' => self::AUTO, 'custom' => false]);

        $this->createUser(self::USER);
        $this->loginAs(self::USER)->getJson('/api/v1/cabinet/profile')->assertOk()->assertJsonPath('name_genitive', null);
    }

    public function test_mediator_corrects_and_resets_the_name()
    {
        $this->createMediator();
        $this->loginAs(self::MEDIATOR);

        $this->postJson('/api/v1/cabinet/name_genitive', ['value' => '  Медиаторова   Бауржана Аскаровича '])->assertOk()
            ->assertJsonPath('name_genitive.value', 'Медиаторова Бауржана Аскаровича')
            ->assertJsonPath('name_genitive.custom', true);
        $this->assertSame('Медиаторова Бауржана Аскаровича', DB::table('mediators')->value('name_genitive'));

        // Тот же вариант, что предлагаем сами, не храним: дальше действует склонение по правилам
        $this->postJson('/api/v1/cabinet/name_genitive', ['value' => self::AUTO])->assertOk()
            ->assertJsonPath('name_genitive.custom', false);
        $this->assertNull(DB::table('mediators')->value('name_genitive'));

        $this->postJson('/api/v1/cabinet/name_genitive', ['value' => 'X'])->assertOk();
        $this->postJson('/api/v1/cabinet/name_genitive', ['value' => ''])->assertOk()
            ->assertJsonPath('name_genitive.value', self::AUTO);
        $this->assertNull(DB::table('mediators')->value('name_genitive'));

        $this->postJson('/api/v1/cabinet/name_genitive', ['value' => str_repeat('а', 256)])->assertStatus(422);
    }

    public function test_not_a_mediator_cannot_save()
    {
        $this->createUser(self::USER);

        $this->loginAs(self::USER)->postJson('/api/v1/cabinet/name_genitive', ['value' => 'Кого-то'])->assertStatus(422);
    }

    public function test_russian_header_uses_gender_and_genitive()
    {
        $mediator = $this->createMediator();
        DB::table('mediators')->update(['association_name_full' => 'Общественное объединение «Центр медиации «Тест»»']);

        $parties = [$this->withAttorney($this->party(self::SECOND, '+7 (702) 444-55-66'))];
        $html = app(AgreementService::class)->create_agreement_preview($parties, $mediator->user_id, 'ru', 'agreement');
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));

        $this->assertStringContainsString('медиатора общественного объединения «Центр медиации «Тест»» ' . self::AUTO . ', действующего', $text);
        $this->assertStringNotContainsString('объединения "Общественное', $text);
        $this->assertStringContainsString('проживающая', $text);          // сторона — женщина
        $this->assertStringContainsString('представляющий её интересы', $text); // представитель — мужчина
        $this->assertStringNotContainsString('(-ая)', $text);

        // Исправленный медиатором вариант идёт в документ как есть
        DB::table('mediators')->update(['name_genitive' => 'Медиаторова Бауржана Аскаровича']);
        $html = app(AgreementService::class)->create_agreement_preview($parties, $mediator->user_id, 'ru', 'agreement');
        $this->assertStringContainsString('Медиаторова Бауржана Аскаровича', $html);
    }

    public function test_kazakh_header_uses_genitive_suffix()
    {
        $mediator = $this->createMediator();
        $parties = [$this->party(self::SECOND, '+7 (702) 444-55-66')];

        $html = app(AgreementService::class)->create_agreement_preview($parties, $mediator->user_id, 'kk', 'agreement');
        $text = preg_replace('/\s+/u', ' ', strip_tags($html));
        $name = \App\Support\KazakhNames::genitive($mediator->last_name, $mediator->first_name, $mediator->given_name);

        $this->assertMatchesRegularExpression('/(ның|нің|дың|дің|тың|тің)$/u', $name);
        $this->assertStringContainsString("кәсіби медиаторы $name қатысуымен", $text);
    }
}
