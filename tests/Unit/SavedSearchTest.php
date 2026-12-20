<?php

namespace Tests\Unit;

use App\Models\SavedSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SavedSearchTest extends TestCase
{
    #[DataProvider('externalOrderMatchCases')]
    public function test_matches_external_orders(
        array $criteria,
        string $title,
        array $skills,
        bool $expected
    ): void {
        $savedSearch = new SavedSearch($criteria);

        $this->assertSame(
            $expected,
            $savedSearch->matchesExternalOrder($title, $skills)
        );
    }

    public static function externalOrderMatchCases(): array
    {
        return [
            'keyword matches regardless of case' => [
                ['keywords' => 'LARAVEL'],
                'Build with Laravel',
                [],
                true,
            ],
            'skill matches regardless of case' => [
                ['skills' => ['php']],
                'Build a website',
                ['PHP'],
                true,
            ],
            'keyword miss can match a skill' => [
                ['keywords' => 'Django', 'skills' => ['php']],
                'Build a website',
                ['PHP'],
                true,
            ],
            'no keyword or skill match' => [
                ['keywords' => 'Django', 'skills' => ['python']],
                'Build with Laravel',
                ['PHP'],
                false,
            ],
            'empty criteria do not match' => [
                [],
                'Build with Laravel',
                ['PHP'],
                false,
            ],
        ];
    }
}
