<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Yaml\Yaml;

#[Group('integration')]
class TranslationsTest extends TestCase
{
    public function testForWrongFileExtension(): void
    {
        $files = glob(__DIR__ . '/../translations/*.*');
        self::assertIsArray($files);
        foreach ($files as $file) {
            self::assertStringEndsWith('.xlf', $file);
        }
    }

    public function testForEmptyStrings(): void
    {
        $files = glob(__DIR__ . '/../translations/*.xlf');
        self::assertIsArray($files);
        foreach ($files as $file) {
            $xml = simplexml_load_file($file);

            /** @var \SimpleXMLElement $body */
            $body = $xml->file->body;

            foreach ($body->children() as $transUnit) {
                self::assertNotEmpty(
                    (string) $transUnit->target,
                    \sprintf(
                        'Found empty translation in language "%s" and file "%s" for key "%s"',
                        $xml->file->attributes()['target-language'],
                        basename($file),
                        (string) $transUnit->source
                    )
                );
            }
        }
    }

    public function testReplacerWereNotTranslated(): void
    {
        $englishFiles = glob(__DIR__ . '/../translations/*.en.xlf');
        self::assertIsArray($englishFiles);
        foreach ($englishFiles as $englishFile) {
            $english = simplexml_load_file($englishFile);
            $trans = [];
            /** @var \SimpleXMLElement $body */
            $body = $english->file->body;

            foreach ($body->children() as $transUnit) {
                preg_match_all('/%[a-zA-Z]{1,}%/Uu', (string) $transUnit->target, $matches);
                if (!empty($matches[0])) {
                    // the amount of plural forms differs between languages, so every replacer is only compared once
                    $replacer = array_unique($matches[0]);
                    sort($replacer);
                    $trans[(string) $transUnit->source] = $replacer;
                }
            }

            if ($trans === []) {
                continue;
            }

            $expectedCounter = \count($trans);
            $files = glob(__DIR__ . '/../translations/' . str_replace('.en.xlf', '', basename($englishFile)) . '*.xlf');
            self::assertIsArray($files);
            foreach ($files as $file) {
                if ($englishFile === $file) {
                    continue;
                }

                $counter = 0;
                $xml = simplexml_load_file($file);
                $transLang = $trans;

                /** @var \SimpleXMLElement $body */
                $body = $xml->file->body;

                foreach ($body->children() as $transUnit) {
                    $key = (string) $transUnit->source;
                    if (isset($transLang[$key])) {
                        // some special cases, which don't work properly - base translation should be changed
                        preg_match_all('/%[a-zA-Z]{1,}%/Uu', (string) $transUnit->target, $matches);
                        $replacer = array_unique($matches[0]);
                        sort($replacer);
                        self::assertEquals($transLang[$key], $replacer, \sprintf('Invalid replacer "%s" in "%s"', $key, basename($file)));
                        $counter++;
                        unset($transLang[$key]);
                    }
                }

                $counter += \count($transLang);
                self::assertEquals($expectedCounter, $counter, \sprintf('Missing replacer in "%s", did not find translation keys: %s', basename($file), implode(', ', array_keys($transLang))));
            }
        }
    }

    /**
     * Symfony throws an exception if a translation has fewer plural forms than the language requires.
     */
    public function testPluralFormsAreComplete(): void
    {
        $translator = new IdentityTranslator();
        $numbers = [...range(0, 200), 1000, 1000000];
        $checked = 0;

        $files = glob(__DIR__ . '/../translations/*.xlf');
        self::assertIsArray($files);
        foreach ($files as $file) {
            $locale = explode('.', basename($file))[1];
            $xml = simplexml_load_file($file);
            self::assertInstanceOf(\SimpleXMLElement::class, $xml);

            /** @var \SimpleXMLElement $body */
            $body = $xml->file->body;

            foreach ($body->children() as $transUnit) {
                $target = (string) $transUnit->target;
                if (!str_contains($target, '|') || !str_contains($target, '%count%')) {
                    continue;
                }

                foreach ($numbers as $number) {
                    try {
                        $translator->trans($target, ['%count%' => $number], null, $locale);
                    } catch (\InvalidArgumentException $ex) {
                        self::fail(\sprintf('Missing plural form for number %s in "%s" for key "%s"', $number, basename($file), $transUnit->attributes()['resname']));
                    }
                }
                $checked++;
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    public function testEnabledLocalesAreLimitedToTranslatedLocales(): void
    {
        $translationConfig = Yaml::parseFile(__DIR__ . '/../config/packages/translation.yaml');
        self::assertIsArray($translationConfig);
        $framework = $translationConfig['framework'];
        self::assertIsArray($framework);
        self::assertSame('%kimai_translated_locales%', $framework['enabled_locales']);

        $services = Yaml::parseFile(__DIR__ . '/../config/services.yaml');
        self::assertIsArray($services);
        $parameters = $services['parameters'];
        self::assertIsArray($parameters);
        $enabledLocales = $parameters['kimai_translated_locales'];
        self::assertIsArray($enabledLocales);

        $localeSettings = include __DIR__ . '/../config/locales.php';
        self::assertIsArray($localeSettings);

        $translatedLocales = [];
        foreach ($localeSettings as $locale => $settings) {
            self::assertIsArray($settings);
            if ($settings['translation'] === true) {
                $translatedLocales[] = $locale;
            }
        }

        self::assertSame($translatedLocales, $enabledLocales);
    }
}
