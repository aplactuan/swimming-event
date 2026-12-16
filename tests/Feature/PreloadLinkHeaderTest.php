<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

class PreloadLinkHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_link_header_lists_at_most_ten_preloaded_assets(): void
    {
        $this->app->instance(Vite::class, new class extends Vite
        {
            /**
             * @param  string|string[]  $entrypoints
             */
            public function __invoke($entrypoints, $buildDirectory = null): HtmlString
            {
                return new HtmlString('');
            }

            /**
             * @return array<string, list<string>>
             */
            public function preloadedAssets(): array
            {
                return collect(range(1, 30))
                    ->mapWithKeys(fn (int $number): array => [
                        "https://example.com/build/assets/chunk-{$number}.js" => [
                            'rel="modulepreload"',
                            'crossorigin',
                        ],
                    ])
                    ->all();
            }
        });

        $competition = Competition::factory()->create();

        $response = $this
            ->actingAs(User::factory()->create())
            ->get(route('competitions.show', $competition))
            ->assertOk();

        $linkHeader = (string) $response->headers->get('Link');

        $this->assertSame(10, substr_count($linkHeader, '<https://example.com/build/assets/'));
        $this->assertStringContainsString('chunk-10.js', $linkHeader);
        $this->assertStringNotContainsString('chunk-11.js', $linkHeader);
    }
}
