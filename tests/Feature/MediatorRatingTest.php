<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/**
 * Оценки медиаторов (договор присоединения, пункты 8.6–8.7).
 */
class MediatorRatingTest extends DatabaseTestCase
{
    // Соглашение, подписанное всеми; первую сторону подписывает представитель
    private function completed(): string
    {
        $mediator = $this->userId(self::MEDIATOR) ?: $this->createMediator()->user_id;

        $uuid = $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($mediator, ['agreement_parties' => [
            $this->withAttorney($this->party(self::USER, '+7 (701) 111-22-33')),
            $this->party(self::SECOND, '+7 (702) 444-55-66'),
        ]]))->assertOk()->json('uuid');

        foreach ([self::ATTORNEY, self::SECOND, self::MEDIATOR] as $person) {
            $this->sign($uuid, 'agreement', $person)->assertOk();
        }

        return $uuid;
    }

    private function types(array $person): array
    {
        return DB::table('user_notifications')->where('user_id', $this->userId($person))
            ->where('document', 'agreement')->orderBy('id')->pluck('type')->all();
    }

    private function rating(string $uuid, array $person)
    {
        return $this->loginAs($person)->postJson("/api/v1/agreement/get/$uuid", ['lang' => 'ru'])->assertOk()->json('rating');
    }

    public function test_signers_of_a_completed_agreement_are_asked_to_rate()
    {
        $uuid = $this->completed();

        // Оценивает подписавший за сторону: представитель, а не представляемый; медиатор — нет
        $this->assertSame([['rater' => $this->userId(self::ATTORNEY)], ['rater' => $this->userId(self::SECOND)]],
            DB::table('mediator_ratings')->orderBy('rater_id')->get(['rater_id'])->map(fn ($r) => ['rater' => (int) $r->rater_id])->sortBy('rater')->values()->all());
        $this->assertContains('completed_rate', $this->types(self::ATTORNEY));
        $this->assertContains('completed_rate', $this->types(self::SECOND));
        $this->assertSame('completed', last($this->types(self::USER)));
        $this->assertNotContains('completed_rate', $this->types(self::MEDIATOR));

        $this->assertSame(['stars' => null], $this->rating($uuid, self::SECOND));
        $this->assertNull($this->rating($uuid, self::USER));
        $this->assertNull($this->rating($uuid, self::MEDIATOR));
    }

    public function test_rating_once_and_only_by_the_signer()
    {
        $uuid = $this->completed();

        $this->loginAs(self::SECOND)->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 6])->assertStatus(422);
        $this->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 4])->assertOk()->assertJsonPath('rating.stars', 4);
        // Изменить нельзя
        $this->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 1])->assertStatus(422);
        $this->assertSame(4, (int) DB::table('mediator_ratings')->whereNotNull('stars')->value('stars'));

        $this->loginAs(self::USER)->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 5])->assertStatus(403);
        $this->loginAs(self::MEDIATOR)->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 5])->assertStatus(403);
    }

    public function test_unfinished_agreement_cannot_be_rated()
    {
        $mediator = $this->createMediator()->user_id;
        $uuid = $this->loginAs(self::USER)->postJson('/api/v1/agreement/save', $this->form($mediator))->assertOk()->json('uuid');
        $this->sign($uuid, 'agreement', self::USER)->assertOk();

        $this->assertSame(0, DB::table('mediator_ratings')->count());
        $this->loginAs(self::USER)->postJson("/api/v1/agreement/rate/$uuid", ['stars' => 5])->assertStatus(403);
    }

    public function test_average_is_shown_from_three_ratings_and_excluded_ones_do_not_count()
    {
        $mediator = $this->createMediator();
        $agreements = [];

        // Три соглашения, по одной оценке в каждом
        foreach ([5, 4, 3] as $stars) {
            $uuid = $this->completed();
            $agreements[] = $uuid;
            $this->loginAs(self::SECOND)->postJson("/api/v1/agreement/rate/$uuid", ['stars' => $stars])->assertOk();

            $summary = $this->loginAs(self::MEDIATOR)->getJson('/api/v1/cabinet/profile')->assertOk()->json('catalog.rating');
            $this->assertSame(count($agreements), $summary['count']);
            $this->assertSame(count($agreements) < 3 ? null : 4, $summary['average'] === null ? null : (int) round($summary['average']));
        }

        $this->assertEquals(4.0, app(\App\Services\MediatorRatings::class)->summary($mediator->user_id)['average']);

        // Проверка жалобы: владелец или главный администратор видит оценки и исключает одну
        $admin = $this->createUser(self::ADMIN, [1]);
        $this->loginAs(self::MEDIATOR)->getJson("/api/v1/ratings/user/{$mediator->user_id}")->assertStatus(403);

        $list = $this->loginAs(self::ADMIN)->getJson("/api/v1/ratings/user/{$mediator->user_id}")->assertOk();
        $this->assertCount(3, $list->json('items'));
        $low = collect($list->json('items'))->firstWhere('stars', 3);
        $this->assertSame('Примерова Алия Маратовна', $low['rater']);

        $this->postJson("/api/v1/ratings/{$low['id']}/exclude", ['excluded' => true])->assertOk()
            ->assertJsonPath('summary', ['count' => 2, 'average' => null]);
        $this->assertSame((int) $admin->user_id, (int) DB::table('mediator_ratings')->where('id', $low['id'])->value('excluded_by'));

        $this->postJson("/api/v1/ratings/{$low['id']}/exclude", ['excluded' => false])->assertOk()
            ->assertJsonPath('summary.count', 3);
    }
}
