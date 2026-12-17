<?php

namespace Tests\Feature;

use App\Http\Middleware\SetLocale;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * Every translation file exists in en, fr and es with the same keys and no empty value.
 * It covers the whole of lang/, so a new domain is checked without editing this test.
 */
class TranslationParityTest extends TestCase
{
    public function test_every_language_has_the_same_files_and_keys(): void
    {
        $trees = [];
        foreach (SetLocale::SUPPORTED as $locale) {
            $this->assertDirectoryExists(lang_path($locale));
            $trees[$locale] = $this->load($locale);
        }

        $this->assertNotEmpty($trees['en'], 'lang/en holds at least one file');
        $this->assertSame([], $this->problems($trees));
    }

    public function test_lang_holds_nothing_but_the_supported_languages(): void
    {
        $entries = array_map('basename', glob(lang_path('*')) ?: []);
        sort($entries);

        $expected = SetLocale::SUPPORTED;
        sort($expected);

        $this->assertSame($expected, $entries);
    }

    public function test_the_check_catches_a_missing_file_a_missing_key_and_an_empty_value(): void
    {
        $problems = $this->problems([
            'en' => ['core' => ['a' => 'A', 'b' => 'B'], 'doctor' => ['x' => 'X']],
            'fr' => ['core' => ['a' => 'A']],
            'es' => ['core' => ['a' => '', 'b' => 'B'], 'doctor' => ['x' => 'X']],
        ]);

        $this->assertSame([
            'fr: core.php lacks the key b',
            'fr: doctor.php is missing',
            'es: core.php has an empty value for a',
        ], $problems);
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $trees  locale => file => content
     * @return list<string>
     */
    private function problems(array $trees): array
    {
        // The union over the languages of the files and, per file, of the keys.
        $files = [];
        $keys = [];
        foreach ($trees as $tree) {
            foreach ($tree as $file => $content) {
                $files[$file] = $file;
                $keys[$file] = array_values(array_unique([...($keys[$file] ?? []), ...array_keys(Arr::dot($content))]));
            }
        }

        $problems = [];
        foreach ($trees as $locale => $tree) {
            foreach ($files as $file) {
                if (! isset($tree[$file])) {
                    $problems[] = "{$locale}: {$file}.php is missing";

                    continue;
                }

                $dotted = Arr::dot($tree[$file]);
                foreach ($keys[$file] as $key) {
                    if (! array_key_exists($key, $dotted)) {
                        $problems[] = "{$locale}: {$file}.php lacks the key {$key}";
                    } elseif (! is_string($dotted[$key]) || trim($dotted[$key]) === '') {
                        $problems[] = "{$locale}: {$file}.php has an empty value for {$key}";
                    }
                }
            }
        }

        return $problems;
    }

    /** @return array<string, array<string, mixed>> file name without extension => content */
    private function load(string $locale): array
    {
        $tree = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(lang_path($locale), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $name = substr($file->getPathname(), strlen(lang_path($locale)) + 1);
            $this->assertSame('php', $file->getExtension(), "lang/{$locale}/{$name} is a PHP translation file");
            $tree[substr($name, 0, -4)] = require $file->getPathname();
        }
        ksort($tree);

        return $tree;
    }
}
