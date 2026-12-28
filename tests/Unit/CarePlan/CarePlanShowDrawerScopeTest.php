<?php

declare(strict_types=1);

namespace Tests\Unit\CarePlan;

use PHPUnit\Framework\TestCase;

/**
 * The tabs and the menus of the page use Alpine state declared on the `shift-content` root. A single unbalanced
 * `</div>` closes that root early and pushes them out of the Alpine scope.
 */
class CarePlanShowDrawerScopeTest extends TestCase
{
    private const VIEW = 'resources/views/livewire/care-plan/care-plan-show.blade.php';

    public function test_div_tags_are_balanced(): void
    {
        $this->assertSame(0, $this->depthAtLine(null), 'Unbalanced <div> tags in '.self::VIEW);
    }

    private function depthAtLine(?int $stopAt): int
    {
        $depth = 0;

        foreach ($this->lines() as $number => $line) {
            if ($stopAt !== null && $number > $stopAt) {
                break;
            }

            $depth += $this->netDivs($line);
        }

        return $depth;
    }

    private function netDivs(string $line): int
    {
        $line = preg_replace('/\{\{--.*?--\}\}/', '', $line) ?? $line;

        return preg_match_all('/<div\b/', $line) - preg_match_all('/<\/div>/', $line);
    }

    /**
     * @return array<int, string>
     */
    private function lines(): array
    {
        $path = dirname(__DIR__, 3).'/'.self::VIEW;
        $contents = file_get_contents($path);

        $this->assertNotFalse($contents, "Unable to read ".self::VIEW);

        return explode("\n", $contents);
    }
}
