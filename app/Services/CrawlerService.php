<?php

namespace App\Services;

use App\Models\CrawlerSource;
use App\Models\CrawlerLog;
use App\Models\ExternalOrder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\DomCrawler\Crawler;


class CrawlerService
{
    private const API_USER_AGENT  = 'Mozilla/5.0 FreelanceMarketBot/1.0';
    private const PAGE_USER_AGENT = 'Mozilla/5.0 (compatible; FreelanceMarketBot/1.0)';

    private const API_TIMEOUT_SECONDS  = 20;
    private const PAGE_TIMEOUT_SECONDS = 15;
    private const PAGE_DELAY_MICROSECONDS = 500000;
    private const ARCHIVE_AFTER_HOURS = 48;

    private const STATUS_NEW      = 'new';
    private const STATUS_ACTIVE   = 'active';
    private const STATUS_ARCHIVED = 'archived';

    private CrawlStats $stats;

    public function run(CrawlerSource $source, ?int $startedBy, string $trigger): CrawlerLog
    {
        $this->stats = new CrawlStats(); // сбросить статистику для этого запуска

        $log = $this->startLog($source, $startedBy, $trigger);

        try {
            $this->crawl($source);  // запуск процесса краулинга и импорта данных
        } catch (\Exception $e) {
            $this->stats->addError('Критическая ошибка: ' . $e->getMessage());
            Log::error("CrawlerService [{$source->name}]: " . $e->getMessage());
            $source->update(['status' => 'error']);
        }

        $this->finishLog($log, $source);

        return $log;
    }

    public function runApi(CrawlerSource $source, ?int $startedBy, string $trigger): CrawlerLog
    {
        $this->stats = new CrawlStats();

        $log = $this->startLog($source, $startedBy, $trigger);

        try {
            $extractRules = $this->decodeRules($source->extract_rules);

            foreach ($this->fetchApiItems($source, $extractRules) as $item) {
                try {
                    $this->importApiItem($source, $item, $extractRules);
                } catch (\Exception $e) {
                    $this->stats->addError($e->getMessage());
                }
            }
        } catch (\Exception $e) {
            $this->stats->addError($e->getMessage());  // ошибку в журнал
            $source->update(['status' => 'error']);
        }

        $this->finishLog($log, $source);

        return $log;
    }

    private function startLog(CrawlerSource $source, ?int $startedBy, string $trigger): CrawlerLog
    {
        return CrawlerLog::create([  // создать запись в журнале для этого запуска
            'crawler_source_id' => $source->id,
            'started_by'        => $startedBy,
            'trigger'           => $trigger,
            'started_at'        => now(),
            'found'             => 0,
            'created'           => 0,
            'updated'           => 0,
            'archived'          => 0,
            'errors'            => 0,
        ]);
    }

    private function finishLog(CrawlerLog $log, CrawlerSource $source): void
    {
        $log->update($this->stats->toLogAttributes() + ['finished_at' => now()]);

        $source->update(['last_run_at' => now()]);
    }

    private function decodeRules($rules): array
    {
        return is_array($rules)
            ? $rules
            : (json_decode($rules, true) ?? []);
    }

    private function httpClient(string $userAgent, string $accept, int $timeout): PendingRequest
    {
        return Http::withHeaders([  // установить заголовки User-Agent и Accept
            'User-Agent' => $userAgent,
            'Accept'     => $accept,
        ])
        ->withoutVerifying()  // отключить проверку SSL-сертификатов
        ->timeout($timeout);
    }

    private function fetchApiItems(CrawlerSource $source, array $extractRules): array
    {
        $response = $this->httpClient(
            self::API_USER_AGENT,
            'application/json',
            self::API_TIMEOUT_SECONDS
        )->get($source->base_url);

        if (!$response->successful()) {  // если ответ не успешный, выбросить исключение
            throw new \Exception("HTTP {$response->status()}");
        }

        $data  = $response->json();
        $items = $extractRules['data_key'] ? data_get($data, $extractRules['data_key']) : $data;

        if (!is_array($items)) {
            throw new \Exception("Response is not an array");
        }

        if ($extractRules['skip_first'] ?? false) {
            $items = array_slice($items, 1);
        }

        return $items;
    }

    private function importApiItem(CrawlerSource $source, $item, array $extractRules): void
    {
        $title = data_get($item, $extractRules['title_key'] ?? 'title');
        $url   = data_get($item, $extractRules['url_key'] ?? 'url');

        if (empty($title) || empty($url)) {
            return;
        }

        $this->stats->found++;  // увеличить счетчик найденных заказов

        $this->saveOrder($source, [
            'title'       => $title,
            'description' => strip_tags(data_get($item, $extractRules['description_key'] ?? 'description') ?? ''),
            'source_url'  => $url,
            'budget'      => null,
            'skills'      => array_values(array_filter(
                (array) data_get($item, $extractRules['skills_key'] ?? 'tags', [])
            )),
        ], self::STATUS_ACTIVE);
    }

    private function crawl(CrawlerSource $source): void
    {
        $crawlRules   = $this->decodeRules($source->crawl_rules);
        $extractRules = $this->decodeRules($source->extract_rules);

        $pages = $this->getPages($source->base_url, $crawlRules);

        foreach ($pages as $pageUrl) {
            try {
                $html = $this->fetchPage($pageUrl);
                if (!$html) {
                    continue;
                }

                $dom      = new Crawler($html);   // создать объект Crawler для парсинга HTML
                $selector = $crawlRules['item_selector'] ?? 'article';
                $items    = $dom->filter($selector);

                $items->each(function (Crawler $item) use ($source, $extractRules) {
                    try {
                        $data = $this->extractData($item, $extractRules, $source->base_url);
                        if (empty($data['title']) || empty($data['source_url'])) {
                            return;
                        }
                        $this->stats->found++;
                        $this->saveOrder($source, $data, self::STATUS_NEW);
                    } catch (\Exception $e) {
                        $this->stats->addError('Ошибка извлечения: ' . $e->getMessage());
                    }
                });

                usleep(self::PAGE_DELAY_MICROSECONDS);

            } catch (\Exception $e) {
                $this->stats->addError("Ошибка страницы {$pageUrl}: " . $e->getMessage());
            }
        }

        $this->archiveMissing($source);
    }

    private function getPages(string $baseUrl, array $rules): array
    {
        $pages    = [$baseUrl];
        $maxPages = $rules['max_pages'] ?? 1;

        if ($maxPages <= 1) {
            return $pages;
        }

        $pattern = $rules['pagination_pattern'] ?? null;
        if (!$pattern) {
            return $pages;
        }

        for ($i = 2; $i <= $maxPages; $i++) {
            $pages[] = str_replace('{page}', (string) $i, $pattern);
        }

        return $pages;
    }

    private function fetchPage(string $url): ?string
    {
        try {
            $response = $this->httpClient(
                self::PAGE_USER_AGENT,
                'text/html,application/xhtml+xml',
                self::PAGE_TIMEOUT_SECONDS
            )->get($url);

            if ($response->successful()) {
                return $response->body();
            }
        } catch (\Exception $e) {
            Log::warning("Crawler fetch failed [{$url}]: " . $e->getMessage());
        }

        return null;
    }

    private function extractData(Crawler $item, array $rules, string $baseUrl): array
    {
        $get = function (string $selector, string $attr = 'text') use ($item): ?string {
            try {
                $node = $item->filter($selector);
                if (!$node->count()) {
                    return null;
                }
                return $attr === 'text'
                    ? trim($node->first()->text())
                    : trim($node->first()->attr($attr));
            } catch (\Exception $e) {
                return null;
            }
        };

        $sourceUrl = $get($rules['url_selector'] ?? 'a', 'href');
        if ($sourceUrl && !str_starts_with($sourceUrl, 'http')) {
            $sourceUrl = rtrim($baseUrl, '/') . '/' . ltrim($sourceUrl, '/');
        }

        $budgetRaw = $get($rules['budget_selector'] ?? '.budget');
        $budget    = $budgetRaw ? (float) preg_replace('/[^\d.]/', '', $budgetRaw) : null;

        return [
            'title'       => $get($rules['title_selector'] ?? 'h2'),
            'description' => $get($rules['description_selector'] ?? 'p'),
            'source_url'  => $sourceUrl,
            'budget'      => $budget,
            'skills'      => $this->extractSkills($get($rules['skills_selector'] ?? '.skills')),
        ];
    }

    private function extractSkills(?string $raw): array
    {
        if (!$raw) {
            return [];
        }
        return array_values(array_filter(
            array_map('trim', explode(',', $raw))
        ));
    }

    private function saveOrder(CrawlerSource $source, array $data, string $statusForNew): void
    {
        $existing = ExternalOrder::where('source_url', $data['source_url'])->first();

        if ($existing) {
            $existing->update([
                'crawler_source_id' => $source->id,
                'title'             => $data['title'],
                'description'       => $data['description'],
                'budget'            => $data['budget'],
                'skills'            => $data['skills'],
                'status'            => self::STATUS_ACTIVE,
                'last_updated_at'   => now(),
            ]);
            $this->stats->updated++;
            return;
        }

        ExternalOrder::create([
            'crawler_source_id' => $source->id,
            'title'             => $data['title'],
            'description'       => $data['description'],
            'budget'            => $data['budget'],
            'skills'            => $data['skills'],
            'source_url'        => $data['source_url'],
            'status'            => $statusForNew,
            'discovered_at'     => now(),
            'last_updated_at'   => now(),
        ]);
        $this->stats->created++;

        app(NotificationService::class)
            ->notifyMatchingSavedSearchesExternal(
                $data['title'],
                $data['skills'] ?? []
            );
    }

    private function archiveMissing(CrawlerSource $source): void
    {
        $threshold = now()->subHours(self::ARCHIVE_AFTER_HOURS);

        $count = ExternalOrder::where('crawler_source_id', $source->id)
            ->where('status', self::STATUS_ACTIVE)
            ->where('last_updated_at', '<', $threshold)
            ->update(['status' => self::STATUS_ARCHIVED]);

        $this->stats->archived += $count;
    }
}