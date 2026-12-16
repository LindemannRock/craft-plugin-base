<?php
/**
 * lindemannrock-base plugin for Craft CMS 5.x
 *
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Integration;

use Craft;
use lindemannrock\base\testing\IntegrationTestCase;

/**
 * @since 5.43.0
 */
final class TranslationLocaleResolutionTest extends IntegrationTestCase
{
    public function testBokmalResolvesWithoutChangingNynorsk(): void
    {
        $root = dirname(__DIR__, 2) . '/src/translations';
        $messages = require $root . '/no/lindemannrock-base.php';
        self::assertSame($messages, require $root . '/nb/lindemannrock-base.php');
        $key = 'Search';
        self::assertNotSame($key, $messages[$key]);

        foreach (['nb', 'nb-NO', 'no', 'no-NO'] as $language) {
            self::assertSame($messages[$key], Craft::t('lindemannrock-base', $key, [], $language), $language);
        }
        foreach (['nn', 'nn-NO'] as $language) {
            self::assertSame($key, Craft::t('lindemannrock-base', $key, [], $language), $language);
        }
    }
}
