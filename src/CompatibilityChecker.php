<?php

declare(strict_types=1);

namespace DrupalPhpCompatChecker;

use Composer\Semver\Semver;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class CompatibilityChecker
{
    /**
     * @var array<string, array{regex:string,severity:string,message:string}>
     */
    private array $rules = [
        'removed_create_function' => [
            'regex' => '/\bcreate_function\s*\(/',
            'severity' => 'error',
            'message' => 'create_function() was removed and is not compatible with modern PHP.',
        ],
        'removed_call_user_method' => [
            'regex' => '/\bcall_user_method(?:_array)?\s*\(/',
            'severity' => 'error',
            'message' => 'call_user_method*() was removed from PHP.',
        ],
        'removed_each' => [
            'regex' => '/\beach\s*\(/',
            'severity' => 'error',
            'message' => 'each() was removed from PHP.',
        ],
        'deprecated_utf8_helpers' => [
            'regex' => '/\butf8_(?:encode|decode)\s*\(/',
            'severity' => 'warning',
            'message' => 'utf8_encode()/utf8_decode() are deprecated and risky for forward compatibility.',
        ],
        'deprecated_implicit_nullable' => [
            'regex' => '/function\s+[a-zA-Z_]\w*\s*\([^)]*\b'
                . '(?:int|float|string|bool|array|object|callable|iterable|self|parent|static|'
                . '[A-Z_\\\\][A-Za-z0-9_\\\\]*)\s+\$[A-Za-z_]\w*\s*=\s*null[^)]*\)/s',
            'severity' => 'warning',
            'message' => 'Implicitly nullable typed parameters are deprecated in PHP 8.4; use ?Type.',
        ],
    ];

    /**
     * @return list<array{severity:string,rule:string,file:string,line:int|null,message:string}>
     */
    public function scanProject(string $projectPath, array $patches = []): array
    {
        $issues = [];
        $projectPath = realpath($projectPath) ?: $projectPath;

        $issues = array_merge($issues, $this->checkComposerConstraint($projectPath));
        $issues = array_merge($issues, $this->checkDrupalInfoFiles($projectPath));

        foreach ($this->findCodeFiles($projectPath) as $file) {
            $issues = array_merge($issues, $this->scanContentForRules($file, (string) file_get_contents($file)));
        }

        foreach ($patches as $patchPath) {
            $issues = array_merge($issues, $this->scanPatchFile($patchPath));
        }

        return $issues;
    }

    /**
     * @return list<string>
     */
    private function findCodeFiles(string $projectPath): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($projectPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if (str_contains($path, '/vendor/')) {
                continue;
            }
            if (preg_match('/\.(php|module|inc|install|profile|theme)$/', $path) === 1) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * @return list<array{severity:string,rule:string,file:string,line:int|null,message:string}>
     */
    private function checkComposerConstraint(string $projectPath): array
    {
        $composerFile = $projectPath . '/composer.json';
        if (!is_file($composerFile)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($composerFile), true);
        if (!is_array($decoded)) {
            return [[
                'severity' => 'warning',
                'rule' => 'invalid_composer_json',
                'file' => $composerFile,
                'line' => null,
                'message' => 'Unable to parse composer.json.',
            ]];
        }

        $phpConstraint = $decoded['require']['php'] ?? null;
        if (!is_string($phpConstraint)) {
            return [[
                'severity' => 'warning',
                'rule' => 'missing_php_constraint',
                'file' => $composerFile,
                'line' => null,
                'message' => 'composer.json is missing require.php.',
            ]];
        }

        $supports84 = Semver::satisfies('8.4.0', $phpConstraint);
        $supports85 = Semver::satisfies('8.5.0', $phpConstraint);
        if ($supports84 && $supports85) {
            return [];
        }

        return [[
            'severity' => 'warning',
            'rule' => 'php_constraint_gap',
            'file' => $composerFile,
            'line' => null,
            'message' => sprintf(
                "PHP constraint '%s' does not clearly include both PHP 8.4 and 8.5.",
                $phpConstraint
            ),
        ]];
    }

    /**
     * @return list<array{severity:string,rule:string,file:string,line:int|null,message:string}>
     */
    private function checkDrupalInfoFiles(string $projectPath): array
    {
        $issues = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($projectPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if (!str_ends_with($path, '.info.yml')) {
                continue;
            }
            $content = (string) file_get_contents($path);
            if (preg_match('/^\s*core_version_requirement\s*:\s*(.+)\s*$/m', $content, $matches) !== 1) {
                $issues[] = [
                    'severity' => 'warning',
                    'rule' => 'missing_core_version_requirement',
                    'file' => $path,
                    'line' => null,
                    'message' => 'Missing core_version_requirement in .info.yml.',
                ];
                continue;
            }

            $requirement = trim($matches[1], " \t\n\r\0\x0B\"'");
            if (!str_contains($requirement, '10') || !str_contains($requirement, '11')) {
                $issues[] = [
                    'severity' => 'warning',
                    'rule' => 'core_version_gap',
                    'file' => $path,
                    'line' => null,
                    'message' => sprintf(
                        "core_version_requirement '%s' should cover both Drupal 10 and 11.",
                        $requirement
                    ),
                ];
            }
        }

        return $issues;
    }

    /**
     * @return list<array{severity:string,rule:string,file:string,line:int|null,message:string}>
     */
    private function scanContentForRules(string $filePath, string $content): array
    {
        $issues = [];
        foreach ($this->rules as $rule => $data) {
            if (preg_match_all($data['regex'], $content, $matches, PREG_OFFSET_CAPTURE) !== false) {
                foreach ($matches[0] as $match) {
                    $line = substr_count(substr($content, 0, $match[1]), "\n") + 1;
                    $issues[] = [
                        'severity' => $data['severity'],
                        'rule' => $rule,
                        'file' => $filePath,
                        'line' => $line,
                        'message' => $data['message'],
                    ];
                }
            }
        }

        return $issues;
    }

    /**
     * @return list<array{severity:string,rule:string,file:string,line:int|null,message:string}>
     */
    private function scanPatchFile(string $patchPath): array
    {
        if (!is_file($patchPath)) {
            return [[
                'severity' => 'warning',
                'rule' => 'missing_patch',
                'file' => $patchPath,
                'line' => null,
                'message' => 'Patch file not found.',
            ]];
        }

        $issues = [];
        $lines = preg_split('/\R/', (string) file_get_contents($patchPath));
        if (!is_array($lines)) {
            return $issues;
        }

        foreach ($lines as $index => $line) {
            if (!str_starts_with($line, '+') || str_starts_with($line, '+++')) {
                continue;
            }
            foreach ($this->rules as $rule => $data) {
                if (preg_match($data['regex'], $line) === 1) {
                    $issues[] = [
                        'severity' => $data['severity'],
                        'rule' => $rule,
                        'file' => $patchPath,
                        'line' => $index + 1,
                        'message' => 'Patch adds risky pattern: ' . $data['message'],
                    ];
                }
            }
        }

        return $issues;
    }
}
