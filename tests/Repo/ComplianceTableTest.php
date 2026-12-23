<?php

declare(strict_types=1);

namespace Minos\MyBB\Tests\Repo;

use PHPUnit\Framework\TestCase;

/**
 * Shared rule D1: the table of `docs/development.md` maps every shared plugin rule of the
 * pinned client's `docs/plugin-behaviour.md`, and no other. A rule that comes with a new pin
 * and has no row here fails, and so does a row for a rule that does not exist.
 */
final class ComplianceTableTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** An identifier as the rules file writes it: a letter, a number, maybe a letter. */
    private const ID = '[A-Z][0-9]{1,2}[a-z]?';

    public function testEveryRuleIsMappedOnceAndNothingElseIs(): void
    {
        $rules = $this->read('vendor/minos-moderation/client-php/docs/plugin-behaviour.md');
        preg_match_all('/\*\*(' . self::ID . ')\*\*/', $rules, $stated);
        // A pattern that finds nothing would pass: the first rules, of 2026-09-30, were 24.
        self::assertGreaterThanOrEqual(24, count($stated[1]));
        self::assertEqualsCanonicalizing($stated[1], array_keys($this->rows($this->section($rules, 'Index'))),
            'the guard: the two ways the file names its rules agree');

        self::assertEqualsCanonicalizing($stated[1], array_keys($this->table()));
    }

    public function testEveryRowNamesItsCodeOrTestOrADeviation(): void
    {
        foreach ($this->table() as $id => $cells) {
            self::assertCount(3, $cells, $id);
            self::assertMatchesRegularExpression('/`[^`]+`|nie wdrożono, reguła opcjonalna|nothing to run yet/', $cells[2], $id);
        }
    }

    /** An exemption is `odstępstwo: …` with the issue that closes or accepted it. */
    public function testEveryDeviationNamesItsIssue(): void
    {
        foreach ($this->table() as $id => $cells) {
            if (strpos($cells[2], 'odstępstwo') !== false) {
                self::assertMatchesRegularExpression('~minos-moderation/[a-z-]+#[0-9]+~', $cells[2], $id);
            }
        }
        self::assertStringContainsString('odstępstwo: …', $this->section($this->read('docs/development.md'), 'The shared rules'),
            'the guard: the word this looks for is the one the table uses');
    }

    /** Every test the table names exists: a renamed one would leave the rule without its proof. */
    public function testEveryTestARowNamesExists(): void
    {
        $code = '';
        foreach (array_merge(glob(self::ROOT . '/tests/*/*Test.php'), glob(self::ROOT . '/tests/*Test.php')) as $file) {
            $code .= file_get_contents($file);
        }
        $named = 0;
        foreach ($this->table() as $id => $cells) {
            preg_match_all('/\b(test[A-Z][A-Za-z0-9]+)`/', $cells[2], $tests);
            foreach ($tests[1] as $test) {
                self::assertStringContainsString('function ' . $test . '(', $code, $id);
                $named++;
            }
        }
        self::assertGreaterThan(0, $named);
    }

    /** @return array<string,array<int,string>> The cells of each rule's row, by its identifier. */
    private function table(): array
    {
        return $this->rows($this->section($this->read('docs/development.md'), 'The shared rules'));
    }

    /** @return array<string,array<int,string>> One row may map several rules: `` `S4a`, `S4b` ``. */
    private function rows(string $section): array
    {
        $rows = [];
        preg_match_all('/^\| (`' . self::ID . '`(?:, `' . self::ID . '`)*) \|.*$/m', $section, $found, PREG_SET_ORDER);
        foreach ($found as [$row, $first]) {
            foreach (explode(', ', str_replace('`', '', $first)) as $id) {
                self::assertArrayNotHasKey($id, $rows, 'a rule is mapped twice');
                $rows[$id] = array_map('trim', explode(' | ', trim($row, '| ')));
            }
        }
        return $rows;
    }

    private function section(string $text, string $title): string
    {
        self::assertSame(1, preg_match('/^## ' . preg_quote($title, '/') . "\n(.*?)(?=^## |\\z)/ms", $text, $found), $title);
        return $found[1];
    }

    private function read(string $path): string
    {
        self::assertFileExists(self::ROOT . '/' . $path);
        return (string)file_get_contents(self::ROOT . '/' . $path);
    }
}
