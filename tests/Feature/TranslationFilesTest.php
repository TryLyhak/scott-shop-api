<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

// The safety net for the API's messages in English and Khmer (lang/en and lang/km):
// the same keys, no empty text, the same :placeholders, and every key the code asks for exists.
class TranslationFilesTest extends TestCase
{
    /**
     * Khmer-only keys that are allowed: the Khmer names of form fields
     * (English needs none, Laravel makes "first name" from first_name).
     */
    private const KHMER_ONLY_PREFIXES = ['validation.attributes.'];

    /** @return array<string, string> every text of one language, as "file.key" => text */
    private function texts(string $language): array
    {
        $texts = [];
        foreach (File::files(lang_path($language)) as $file) {
            $group = $file->getFilenameWithoutExtension();
            foreach (Arr::dot(require $file->getPathname()) as $key => $text) {
                if ($text !== []) { // an empty list, like 'attributes' => [] in English
                    $texts["{$group}.{$key}"] = $text;
                }
            }
        }

        return $texts;
    }

    public function test_english_and_khmer_have_the_same_files_and_keys(): void
    {
        $fileNames = fn (string $language) => collect(File::files(lang_path($language)))->map->getFilename()->sort()->values()->all();
        $this->assertSame($fileNames('en'), $fileNames('km'));

        $english = $this->texts('en');
        $khmer = $this->texts('km');

        $this->assertSame([], array_keys(array_diff_key($english, $khmer)), 'English keys with no Khmer text');
        $khmerOnly = array_filter(
            array_keys(array_diff_key($khmer, $english)),
            fn (string $key) => ! collect(self::KHMER_ONLY_PREFIXES)->contains(fn (string $prefix) => str_starts_with($key, $prefix)),
        );
        $this->assertSame([], array_values($khmerOnly), 'Khmer keys with no English text');
    }

    public function test_no_text_is_empty_and_the_placeholders_match(): void
    {
        $english = $this->texts('en');
        $khmer = $this->texts('km');

        foreach (['en' => $english, 'km' => $khmer] as $language => $texts) {
            foreach ($texts as $key => $text) {
                $this->assertIsString($text, "{$language}: {$key} is not a text");
                $this->assertNotSame('', trim($text), "{$language}: {$key} is empty");
            }
        }

        // ":max" in English must also be in Khmer, or the number goes missing
        $placeholders = function (string $text): array {
            preg_match_all('/:([a-z_]+)/', $text, $matches);
            $names = array_values(array_unique($matches[1]));
            sort($names);

            return $names;
        };
        foreach (array_intersect_key($english, $khmer) as $key => $text) {
            $this->assertSame($placeholders($text), $placeholders($khmer[$key]), "The placeholders of {$key} differ");
        }
    }

    public function test_every_key_the_code_asks_for_exists_in_both_languages(): void
    {
        $keys = collect();
        foreach ([app_path(), base_path('routes')] as $folder) {
            foreach (File::allFiles($folder) as $file) {
                preg_match_all("/(?:__|trans|trans_choice)\\(\\s*'([a-z_]+\\.[A-Za-z0-9_.]+)'/", $file->getContents(), $matches);
                $keys->push(...$matches[1]);
            }
        }

        $this->assertGreaterThan(50, $keys->unique()->count(), 'The search for keys found too few: check the pattern.');
        foreach ($keys->unique() as $key) {
            $this->assertTrue(Lang::has($key, 'en', false), "Missing English text: {$key}");
            $this->assertTrue(Lang::has($key, 'km', false), "Missing Khmer text: {$key}");
        }
    }
}
