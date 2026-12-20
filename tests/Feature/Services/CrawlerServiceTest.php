<?php

namespace Tests\Feature\Services;

use App\Models\CrawlerSource;
use App\Models\ExternalOrder;
use App\Services\CrawlerService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Проверяют текущее поведение CrawlerService:
 * счётчики, журнал, статусы заказов и уведомления.
 */
class CrawlerServiceTest extends TestCase
{
    use RefreshDatabase;

    private const API_URL = 'https://api.example.test/jobs';
    private const HTML_URL = 'https://jobs.example.test/list';

    private function apiSource(array $extractRules = ['data_key' => null]): CrawlerSource
    {
        return CrawlerSource::create([
            'name'          => 'Test API',
            'base_url'      => self::API_URL,
            'crawl_rules'   => [],
            'extract_rules' => $extractRules,
            'status'        => 'active',
        ]);
    }

    private function htmlSource(): CrawlerSource
    {
        return CrawlerSource::create([
            'name'          => 'Test HTML',
            'base_url'      => self::HTML_URL,
            'crawl_rules'   => ['item_selector' => 'article'],
            'extract_rules' => [],
            'status'        => 'active',
        ]);
    }

    private function fakeApi(mixed $body, int $status = 200): void
    {
        Http::fake([self::API_URL => Http::response($body, $status)]);
    }

    private function silenceNotifications(): void
    {
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyMatchingSavedSearchesExternal')->zeroOrMoreTimes();
        });
    }

    private function item(string $n): array
    {
        return [
            'title'       => "Job $n",
            'url'         => "https://example.test/job/$n",
            'description' => "<b>Desc $n</b>",
            'tags'        => ['php', 'laravel'],
        ];
    }

    // Нормальные данные

    public function test_run_api_with_three_valid_items_creates_three_orders_and_logs_counts(): void
    {
        $this->silenceNotifications();
        $this->fakeApi([$this->item('1'), $this->item('2'), $this->item('3')]);

        $log = (new CrawlerService())->runApi($this->apiSource(), null, 'manual');

        $this->assertSame(3, $log->found);
        $this->assertSame(3, $log->created);
        $this->assertSame(0, $log->updated);
        $this->assertSame(0, $log->errors);
        $this->assertSame(3, ExternalOrder::count());
        $this->assertSame('active', ExternalOrder::first()->status);
        $this->assertSame('Desc 1', ExternalOrder::first()->description); // Удаляет HTML-теги
    }

    public function test_run_api_stamps_log_finished_at_and_source_last_run(): void
    {
        $this->silenceNotifications();
        $this->fakeApi([]);
        $source = $this->apiSource();

        $user = \App\Models\User::factory()->create();

        $log = (new CrawlerService())->runApi($source, $user->id, 'scheduled');

        $this->assertNotNull($log->finished_at);
        $this->assertNotNull($source->fresh()->last_run_at);
        $this->assertSame($user->id, $log->started_by);
        $this->assertSame('scheduled', $log->trigger);
    }

    // Проверка веток runApi

    public function test_run_api_existing_url_updates_instead_of_creating(): void
    {
        $this->silenceNotifications();
        $source = $this->apiSource();
        ExternalOrder::create([
            'crawler_source_id' => $source->id,
            'title'             => 'Old title',
            'source_url'        => 'https://example.test/job/1',
            'status'            => 'archived',
            'discovered_at'     => now(),
        ]);
        $this->fakeApi([$this->item('1')]);

        $log = (new CrawlerService())->runApi($source, null, 'manual');

        $this->assertSame(1, $log->found);
        $this->assertSame(0, $log->created);
        $this->assertSame(1, $log->updated);
        $this->assertSame(1, ExternalOrder::count());
        $this->assertSame('Job 1', ExternalOrder::first()->title);
        $this->assertSame('active', ExternalOrder::first()->status);
    }

    public function test_run_api_item_without_title_is_skipped_and_not_counted(): void
    {
        $this->silenceNotifications();
        $noTitle = $this->item('1');
        $noTitle['title'] = '';
        $this->fakeApi([$noTitle, $this->item('2')]);

        $log = (new CrawlerService())->runApi($this->apiSource(), null, 'manual');

        $this->assertSame(1, $log->found);
        $this->assertSame(1, ExternalOrder::count());
    }

    public function test_run_api_item_without_url_is_skipped_and_not_counted(): void
    {
        $this->silenceNotifications();
        $noUrl = $this->item('1');
        unset($noUrl['url']);
        $this->fakeApi([$noUrl]);

        $log = (new CrawlerService())->runApi($this->apiSource(), null, 'manual');

        $this->assertSame(0, $log->found);
        $this->assertSame(0, ExternalOrder::count());
    }

    public function test_run_api_skip_first_rule_drops_the_header_item(): void
    {
        $this->silenceNotifications();
        $this->fakeApi([$this->item('header'), $this->item('1'), $this->item('2')]);
        $source = $this->apiSource(['data_key' => null, 'skip_first' => true]);

        $log = (new CrawlerService())->runApi($source, null, 'manual');

        $this->assertSame(2, $log->found);
        $this->assertNull(ExternalOrder::where('title', 'Job header')->first());
    }

    // Классы входных данных

    public function test_run_api_data_key_reaches_nested_items(): void
    {
        $this->silenceNotifications();
        $this->fakeApi(['data' => ['items' => [$this->item('1'), $this->item('2')]]]);
        $source = $this->apiSource(['data_key' => 'data.items']);

        $log = (new CrawlerService())->runApi($source, null, 'manual');

        $this->assertSame(2, $log->created);
    }

    // Минимальная конфигурация

    public function test_run_api_empty_list_finds_nothing_and_reports_no_errors(): void
    {
        $this->silenceNotifications();
        $this->fakeApi([]);

        $log = (new CrawlerService())->runApi($this->apiSource(), null, 'manual');

        $this->assertSame(0, $log->found);
        $this->assertSame(0, $log->created);
        $this->assertSame(0, $log->errors);
    }

    // Некорректные данные

    public function test_run_api_http_error_records_error_and_marks_source_as_error(): void
    {
        $this->silenceNotifications();
        $this->fakeApi('server down', 500);
        $source = $this->apiSource();

        $log = (new CrawlerService())->runApi($source, null, 'manual');

        $this->assertSame(1, $log->errors);
        $this->assertStringContainsString('HTTP 500', $log->error_details);
        $this->assertSame('error', $source->fresh()->status);
        $this->assertSame(0, ExternalOrder::count());
    }

    public function test_run_api_response_that_is_not_an_array_records_error(): void
    {
        $this->silenceNotifications();
        $this->fakeApi('"oops"');

        $log = (new CrawlerService())->runApi($this->apiSource(), null, 'manual');

        $this->assertSame(1, $log->errors);
        $this->assertStringContainsString('not an array', $log->error_details);
    }

    // Ошибка: отсутствует data_key

    public function test_run_api_rules_without_data_key_are_counted_as_error_not_crash(): void
    {
        $this->silenceNotifications();
        $this->fakeApi([$this->item('1')]);

        $log = (new CrawlerService())->runApi($this->apiSource([]), null, 'manual');

        // Отсутствующий ключ создаёт запись об ошибке и пропускает импорт.
        $this->assertSame(1, $log->errors);
        $this->assertSame(0, ExternalOrder::count());
    }

    // Счётчики сбрасываются между запусками

    public function test_second_run_on_the_same_service_starts_counters_from_zero(): void
    {
        $this->silenceNotifications();
        $service = new CrawlerService();
        $source = $this->apiSource();

        Http::fake([self::API_URL => Http::sequence()
            ->push([$this->item('1'), $this->item('2')])
            ->push([$this->item('3')])]);
        $first = $service->runApi($source, null, 'manual');

        $second = $service->runApi($source, null, 'manual');

        $this->assertSame(2, $first->found);
        $this->assertSame(1, $second->found);
        $this->assertSame(1, $second->created);
    }

    // Проверка NotificationService

    public function test_run_api_notifies_saved_searches_once_per_new_order_with_title_and_skills(): void
    {
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyMatchingSavedSearchesExternal')
                ->once()
                ->with('Job 1', ['php', 'laravel']);
        });
        $this->fakeApi([$this->item('1')]);

        (new CrawlerService())->runApi($this->apiSource(), null, 'manual');
    }

    public function test_run_api_does_not_notify_for_an_updated_order(): void
    {
        $source = $this->apiSource();
        ExternalOrder::create([
            'crawler_source_id' => $source->id,
            'title'             => 'Old',
            'source_url'        => 'https://example.test/job/1',
            'status'            => 'active',
            'discovered_at'     => now(),
        ]);
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notifyMatchingSavedSearchesExternal')->never();
        });
        $this->fakeApi([$this->item('1')]);

        (new CrawlerService())->runApi($source, null, 'manual');
    }

    // Парсинг HTML

    public function test_run_creates_orders_from_html_with_status_new(): void
    {
        $this->silenceNotifications();
        $html = '<article><h2>HTML job</h2><p>Body</p><a href="/job/9">go</a>'
              . '<span class="skills">php, vue</span></article>';
        Http::fake([self::HTML_URL => Http::response($html)]);

        $log = (new CrawlerService())->run($this->htmlSource(), null, 'manual');

        $this->assertSame(1, $log->found);
        $this->assertSame(1, $log->created);
        $order = ExternalOrder::first();
        $this->assertSame('new', $order->status);               // HTML-путь создаёт со статусом new (API — active)
        $this->assertSame('https://jobs.example.test/list/job/9', $order->source_url);
        $this->assertSame(['php', 'vue'], $order->skills);
    }

    // Граница архивирования: 48 часов

    /** @dataProvider archiveBoundaries */
    public function test_run_archives_only_orders_older_than_48_hours(int $secondsOld, string $expected): void
    {
        $this->silenceNotifications();
        Carbon::setTestNow('2026-01-10 12:00:00');
        Http::fake([self::HTML_URL => Http::response('', 404)]);
        $source = $this->htmlSource();
        $order = ExternalOrder::create([
            'crawler_source_id' => $source->id,
            'title'             => 'Aging',
            'source_url'        => 'https://example.test/job/aging',
            'status'            => 'active',
            'discovered_at'     => now(),
            'last_updated_at'   => now()->subSeconds($secondsOld),
        ]);

        $log = (new CrawlerService())->run($source, null, 'manual');

        $this->assertSame($expected, $order->fresh()->status);
        $this->assertSame($expected === 'archived' ? 1 : 0, $log->archived);
        Carbon::setTestNow();
    }

    public static function archiveBoundaries(): array
    {
        $h48 = 48 * 3600;
        return [
            'one second under 48h stays active' => [$h48 - 1, 'active'],
            'exactly 48h stays active'          => [$h48,     'active'],
            'one second over 48h is archived'   => [$h48 + 1, 'archived'],
        ];
    }
}