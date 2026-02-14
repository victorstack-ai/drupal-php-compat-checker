<?php

declare(strict_types=1);

namespace DrupalPhpCompatChecker\Tests;

use DrupalPhpCompatChecker\CompatibilityChecker;
use PHPUnit\Framework\TestCase;

final class CompatibilityCheckerTest extends TestCase
{
    public function testDetectsCodePatternAndConstraintGap(): void
    {
        $dir = $this->createTempProject([
            'composer.json' => json_encode([
                'require' => ['php' => '~8.3.0'],
            ], JSON_PRETTY_PRINT),
            'demo.info.yml' => "name: Demo\ncore_version_requirement: ^10 || ^11\n",
            'demo.module' => "<?php\ncreate_function('\$a', 'return \$a;');\n",
        ]);

        $checker = new CompatibilityChecker();
        $issues = $checker->scanProject($dir);
        $rules = array_column($issues, 'rule');

        self::assertContains('php_constraint_gap', $rules);
        self::assertContains('removed_create_function', $rules);
    }

    public function testDetectsMissingCoreVersionRequirement(): void
    {
        $dir = $this->createTempProject([
            'composer.json' => json_encode([
                'require' => ['php' => '^8.4'],
            ], JSON_PRETTY_PRINT),
            'demo.info.yml' => "name: Demo\n",
        ]);

        $checker = new CompatibilityChecker();
        $issues = $checker->scanProject($dir);
        $rules = array_column($issues, 'rule');

        self::assertContains('missing_core_version_requirement', $rules);
    }

    public function testScansPatchForRiskyAdditions(): void
    {
        $dir = $this->createTempProject([
            'composer.json' => json_encode([
                'require' => ['php' => '^8.4'],
            ], JSON_PRETTY_PRINT),
            'demo.info.yml' => "name: Demo\ncore_version_requirement: ^10 || ^11\n",
        ]);

        $patch = $dir . '/fix.patch';
        file_put_contents($patch, "--- a/demo.module\n+++ b/demo.module\n@@\n+<?php each(\$items);\n");

        $checker = new CompatibilityChecker();
        $issues = $checker->scanProject($dir, [$patch]);
        $rules = array_column($issues, 'rule');

        self::assertContains('removed_each', $rules);
    }

    /**
     * @param array<string, string> $files
     */
    private function createTempProject(array $files): string
    {
        $dir = sys_get_temp_dir() . '/drupal-php-compat-' . uniqid('', true);
        mkdir($dir, 0777, true);
        foreach ($files as $path => $content) {
            file_put_contents($dir . '/' . $path, $content);
        }

        return $dir;
    }
}
