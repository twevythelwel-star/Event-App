<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Ratchet for static analysis: the PHPStan level may only go up and the baseline may only shrink.
 * CI fails on any error the baseline does not record, but regenerating the baseline would hide a
 * new one; this test makes that visible. When you fix baseline entries, lower the ceiling below
 * to the new total in the same commit. When you raise the level, raise MINIMUM_LEVEL with it.
 */
class StaticAnalysisBaselineTest extends TestCase
{
    private const MINIMUM_LEVEL = 6;

    private const BASELINE_CEILING = 506;

    private function backendPath(string $relative): string
    {
        return dirname(__DIR__, 2).'/'.$relative;
    }

    public function test_analysis_level_never_drops(): void
    {
        $config = (string) file_get_contents($this->backendPath('phpstan.neon'));

        $this->assertMatchesRegularExpression('/^\s*level:\s*(\d+|max)\s*$/m', $config);
        preg_match('/^\s*level:\s*(\d+|max)\s*$/m', $config, $match);
        $level = $match[1] === 'max' ? 10 : (int) $match[1];

        $this->assertGreaterThanOrEqual(self::MINIMUM_LEVEL, $level);
    }

    public function test_baseline_never_grows(): void
    {
        $baseline = (string) file_get_contents($this->backendPath('phpstan-baseline.neon'));
        preg_match_all('/^\s*count:\s*(\d+)\s*$/m', $baseline, $matches);
        $total = array_sum(array_map('intval', $matches[1]));

        $this->assertLessThanOrEqual(
            self::BASELINE_CEILING,
            $total,
            "phpstan-baseline.neon records {$total} errors, more than the ceiling of ".self::BASELINE_CEILING.'. Fix the new errors instead of regenerating the baseline.',
        );
    }

    public function test_errors_are_not_ignored_outside_the_baseline(): void
    {
        $config = (string) file_get_contents($this->backendPath('phpstan.neon'));
        $this->assertStringNotContainsString('ignoreErrors', $config, 'phpstan.neon must not ignore errors; fix them.');

        $suppressed = [];
        $files = Finder::create()->files()->name('*.php')
            ->in(array_map($this->backendPath(...), ['app', 'routes', 'database/factories', 'database/seeders']));
        foreach ($files as $file) {
            if (preg_match('/@phpstan-ignore|phpstan-ignore-(line|next-line)/', $file->getContents())) {
                $suppressed[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $suppressed, 'Inline PHPStan suppressions found; fix the errors instead.');
    }
}
