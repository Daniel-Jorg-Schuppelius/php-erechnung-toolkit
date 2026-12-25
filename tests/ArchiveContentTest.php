<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ArchiveContentTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests;

use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\Shell;
use PHPUnit\Framework\TestCase;

/**
 * Inhalt des Archivs, aus dem Composer das Paket installiert: Schemata,
 * Konfiguration und Validator-Jar müssen darin liegen, Entwicklungsdateien
 * (allein docs/ rund 60 MB) nicht.
 */
final class ArchiveContentTest extends TestCase {
    private const ROOT = __DIR__ . '/..';

    /** Neues auf oberster Ebene fällt auf, bis entschieden ist, ob es in das Archiv gehört. */
    private const ALLOWED_TOP_LEVEL = ['LICENSE', 'README.md', 'SECURITY.md', 'composer.json', 'config', 'data', 'src', 'tools'];

    private const REQUIRED_AT_RUNTIME = [
        'config/erechnung_executables.json',
        'data/gaeb/xsd',
        'data/kosit/resources',
        'data/kosit/scenarios.xml',
        'tools/kosit/validator.jar',
    ];

    public function test_archive_contains_only_what_an_application_needs(): void {
        $topLevel = array_values(array_unique(array_map(
            static fn (string $path): string => explode('/', $path, 2)[0],
            $this->trackedFiles()
        )));
        $ignored = $this->ignored($topLevel);

        $this->assertSame([], array_values(array_diff($topLevel, $ignored, self::ALLOWED_TOP_LEVEL)));
        $this->assertSame([], array_values(array_intersect(self::ALLOWED_TOP_LEVEL, $ignored)));
    }

    public function test_runtime_files_stay_in_the_archive(): void {
        $paths = $this->trackedFiles();
        foreach (self::REQUIRED_AT_RUNTIME as $required) {
            $this->assertNotSame([], array_filter($paths, static fn (string $path): bool => $path === $required || str_starts_with($path, $required . '/')), $required);
        }

        $runtime = array_values(array_filter($paths, static fn (string $path): bool => preg_match('~^(config|data|src|tools/kosit)/~', $path) === 1));
        $this->assertSame([], $this->ignored($runtime));
    }

    /** @return list<string> */
    private function trackedFiles(): array {
        if (!file_exists(self::ROOT . '/.git')) {
            $this->markTestSkipped('Kein Git-Checkout');
        }
        $this->assertTrue(File::exists(self::ROOT . '/.gitattributes'));

        return $this->git(['ls-files', '-z']);
    }

    /**
     * @param  list<string> $paths
     * @return list<string> die davon mit export-ignore ausgenommenen
     */
    private function ignored(array $paths): array {
        $fields = $this->git(['check-attr', '-z', '--stdin', 'export-ignore'], implode("\0", $paths) . "\0");

        $ignored = [];
        foreach (array_chunk($fields, 3) as [$path, , $value]) {
            if ($value === 'set') {
                $ignored[] = $path;
            }
        }

        return $ignored;
    }

    /**
     * @param  list<string> $arguments
     * @return list<string>
     */
    private function git(array $arguments, ?string $input = null): array {
        $result = Shell::run(['git', '-C', self::ROOT, ...$arguments], input: $input);
        $this->assertTrue($result->isSuccessful(), 'git ' . $arguments[0]);

        return array_values(array_filter(explode("\0", $result->output), static fn (string $field): bool => $field !== ''));
    }
}
