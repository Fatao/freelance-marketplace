<?php

namespace Tests\Feature\Services;

use App\Models\SavedSearch;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Тесты метода NotificationService::notifyMatchingSavedSearchesExternal().
 * Метод send() подменён заглушкой (mock) и считает вызовы.
 */
class NotificationServiceExternalMatchTest extends TestCase
{
    use RefreshDatabase;

    private function makeSearch(array $attrs = []): SavedSearch
    {
        return SavedSearch::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'name'    => 'Мой поиск',
        ], $attrs));
    }

    /** Частичный mock: настоящий notifyMatching..., поддельный send(). */
    private function service(callable $expect): NotificationService
    {
        /** @var MockInterface&NotificationService $service */
        $service = \Mockery::mock(NotificationService::class)->makePartial();
        $expect($service);

        return $service;
    }

    public function test_keyword_found_in_title_sends_notification_once(): void
    {
        $search = $this->makeSearch(['keywords' => 'laravel']);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')
            ->once()
            ->with(
                $search->user_id,
                'external_order_match',
                'Краулер нашёл подходящий внешний заказ: «Нужен Laravel разработчик»',
                ['saved_search_id' => $search->id]
            ));

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel разработчик', []);
    }

    public function test_keyword_match_is_case_insensitive(): void
    {
        $this->makeSearch(['keywords' => 'LARAVEL']);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->once());

        $service->notifyMatchingSavedSearchesExternal('сайт на laravel', []);
    }

    public function test_keyword_not_in_title_does_not_send(): void
    {
        $this->makeSearch(['keywords' => 'django']);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->never());

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel разработчик', ['php']);
    }

    public function test_skill_intersection_sends_notification(): void
    {
        $this->makeSearch(['skills' => ['php', 'vue']]);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->once());

        $service->notifyMatchingSavedSearchesExternal('Любой заказ', ['Go', 'PHP']);
    }

    public function test_skills_without_intersection_do_not_send(): void
    {
        $this->makeSearch(['skills' => ['php', 'vue']]);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->never());

        $service->notifyMatchingSavedSearchesExternal('Любой заказ', ['go', 'rust']);
    }

    public function test_keyword_miss_but_skill_hit_still_matches(): void
    {
        $this->makeSearch(['keywords' => 'django', 'skills' => ['php']]);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->once());

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel', ['php']);
    }

    public function test_search_without_keywords_and_skills_never_matches(): void
    {
        $this->makeSearch();

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->never());

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel', ['php']);
    }

    public function test_empty_skills_list_falls_back_to_keywords_only(): void
    {
        $this->makeSearch(['keywords' => 'laravel', 'skills' => ['php']]);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->once());

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel', []);
    }

    public function test_only_null_and_external_sources_are_considered(): void
    {
        $this->makeSearch(['keywords' => 'laravel', 'source' => null]);
        $this->makeSearch(['keywords' => 'laravel', 'source' => 'external']);
        $this->makeSearch(['keywords' => 'laravel', 'source' => 'internal']);

        $service = $this->service(fn ($m) => $m->shouldReceive('send')->twice());

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel', []);
    }

    public function test_each_matching_search_gets_its_own_notification(): void
    {
        $a = $this->makeSearch(['keywords' => 'laravel']);
        $b = $this->makeSearch(['skills' => ['php']]);
        $this->makeSearch(['keywords' => 'django']);

        $service = $this->service(function ($m) use ($a, $b) {
            $m->shouldReceive('send')->once()->with($a->user_id, 'external_order_match', \Mockery::any(), ['saved_search_id' => $a->id]);
            $m->shouldReceive('send')->once()->with($b->user_id, 'external_order_match', \Mockery::any(), ['saved_search_id' => $b->id]);
        });

        $service->notifyMatchingSavedSearchesExternal('Нужен Laravel', ['php']);
    }
}