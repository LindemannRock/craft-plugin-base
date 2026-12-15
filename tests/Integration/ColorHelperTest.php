<?php
/**
 * LindemannRock Plugin Base
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Integration;

use Craft;
use craft\web\View;
use lindemannrock\base\helpers\ColorHelper;
use lindemannrock\base\testing\IntegrationTestCase;
use ReflectionClass;

/**
 * Pins the contract for {@see ColorHelper}.
 *
 * @since 5.25.0
 */
final class ColorHelperTest extends IntegrationTestCase
{
    public function testGetPaletteColorShapeAndExpectedMembership(): void
    {
        $red = ColorHelper::getPaletteColor('red');

        // Documented shape: exactly four keys — class, color, rgb, text. NO
        // 'dot' key. Dots only appear on a handful of color sets via
        // array_merge() inside initialize(), never on the bare palette entry.
        self::assertSame(['class', 'color', 'rgb', 'text'], array_keys($red));
        self::assertArrayNotHasKey('dot', $red);

        $names = ColorHelper::getPaletteColorNames();

        // Palette is the documented 20-color set. If a future PR adds or
        // removes a color this test fires so the docs can be updated
        // alongside the change.
        self::assertCount(20, $names);
        self::assertContains('emerald', $names);
        self::assertContains('fuchsia', $names);
        self::assertContains('sky', $names);
        self::assertNotContains('white', $names);
        foreach (['black' => ['#33404d', '51, 64, 77', '#000000'], 'light' => ['#e4edf6', '228, 237, 246', '#1f2933']] as $name => [$hex, $rgb, $text]) {
            self::assertContains($name, $names);
            self::assertSame(['class' => $name, 'color' => $hex, 'rgb' => $rgb, 'text' => $text], ColorHelper::getPaletteColor($name));
        }
        self::assertNotContains('brown', $names);

        // Unknown name falls back to DEFAULT_COLOR (the documented contract,
        // not throw-on-miss).
        self::assertSame(ColorHelper::DEFAULT_COLOR, ColorHelper::getPaletteColor('not-a-color'));
    }

    public function testPrimaryHexFromSvgPicksFirstNonMonochromeHex(): void
    {
        // Skips white/black (3- and 6-digit), returns the first real colour
        // upper-cased. Order matters: #FFFFFF and #000 are skipped, #1a73e8 wins.
        self::assertSame(
            '#1A73E8',
            ColorHelper::primaryHexFromSvg('<svg fill="#FFFFFF" stroke="#000"><path fill="#1a73e8"/><path fill="#820eff"/></svg>'),
        );

        // 3-digit shorthand is honoured.
        self::assertSame('#ABC', ColorHelper::primaryHexFromSvg('<svg><path fill="#fff"/><path fill="#abc"/></svg>'));

        // No usable colour → null: null, empty, monochrome-only, and no-hex.
        self::assertNull(ColorHelper::primaryHexFromSvg(null));
        self::assertNull(ColorHelper::primaryHexFromSvg(''));
        self::assertNull(ColorHelper::primaryHexFromSvg('<svg fill="#fff" stroke="#000000"/>'));
        self::assertNull(ColorHelper::primaryHexFromSvg('<svg><path d="M0 0h24"/></svg>'));
    }

    public function testRegisterColorSetRoundTrip(): void
    {
        $set = [
            'active' => ColorHelper::getPaletteColor('teal'),
            'inactive' => ColorHelper::getPaletteColor('gray'),
            'black' => ColorHelper::getPaletteColor('black'),
            'light' => ColorHelper::getPaletteColor('light'),
        ];

        try {
            self::assertFalse(ColorHelper::hasColorSet('__base_test_status'));

            ColorHelper::registerColorSet('__base_test_status', $set);

            self::assertTrue(ColorHelper::hasColorSet('__base_test_status'));
            self::assertSame($set, ColorHelper::getColorSet('__base_test_status'));
            self::assertSame($set['active'], ColorHelper::getSetColor('__base_test_status', 'active'));
            foreach (['black', 'light'] as $name) {
                $args = ['colorSet' => '__base_test_status', 'value' => $name, 'label' => $name];
                self::assertStringContainsString('class="status-label ' . $name . '"', $this->renderComponent('badge', $args));
                self::assertStringContainsString('class="status ' . $name . '"', $this->renderComponent('status-dot', $args));
            }
        } finally {
            // ColorHelper::$colorSets is a per-process static, so a registered
            // set leaks into every subsequent test in the same PHPUnit run.
            // Drop the test set via reflection so the suite stays
            // order-independent.
            $reflection = new ReflectionClass(ColorHelper::class);
            $colorSets = $reflection->getProperty('colorSets');
            $current = $colorSets->getValue();
            unset($current['__base_test_status']);
            $colorSets->setValue(null, $current);
        }
    }

    public function testGenericStatusErrorUsesRedWithoutChangingEnabledOrDisabled(): void
    {
        $status = ColorHelper::getColorSet('status');

        foreach (['active' => 'teal', 'inactive' => 'gray', 'suspended' => 'red', 'warning' => 'amber'] as $value => $color) {
            self::assertSame(ColorHelper::PALETTE[$color] + ['dot' => $value], $status[$value]);
            $args = ['colorSet' => 'status', 'value' => $value, 'label' => $value];
            $badge = $this->renderComponent('badge', $args);
            self::assertStringContainsString('class="status-label ' . $color . '"', $badge);
            self::assertStringContainsString('class="status ' . $value . '"', $badge);
            self::assertStringContainsString('class="status ' . $value . '"', $this->renderComponent('status-dot', $args));
        }
        self::assertArrayHasKey('error', $status);
        self::assertSame(
            array_merge(ColorHelper::PALETTE['red'], ['dot' => 'red']),
            $status['error'],
        );
        self::assertSame(
            array_merge(ColorHelper::PALETTE['teal'], ['dot' => 'enabled']),
            $status['enabled'],
        );
        self::assertSame(
            array_merge(ColorHelper::PALETTE['gray'], ['dot' => 'disabled']),
            $status['disabled'],
        );
    }

    public function testGenericStatusErrorRendersRedBadgeWithLabel(): void
    {
        $html = $this->renderComponent('badge', [
            'label' => 'Error',
            'value' => 'error',
            'colorSet' => 'status',
        ]);

        self::assertStringContainsString('class="status-label red"', $html);
        self::assertStringContainsString('<span class="status red"></span>', $html);
        self::assertStringContainsString('<span class="status-label-text">Error</span>', $html);
        self::assertStringNotContainsString('background: rgba(', $html);
    }

    public function testGenericStatusErrorRendersRedStatusDot(): void
    {
        $html = $this->renderComponent('status-dot', [
            'value' => 'error',
            'colorSet' => 'status',
        ]);

        self::assertStringContainsString('<span class="status red"></span>', $html);
        self::assertStringNotContainsString('style=', $html);
    }

    public function testStatusFilterResolvesErrorAsRed(): void
    {
        $html = $this->renderComponent('filter-status', [
            'filter' => [
                'param' => 'status',
                'current' => 'error',
                'label' => 'All',
                'colorSet' => 'status',
                'options' => [
                    ['value' => 'all', 'label' => 'All', 'status' => 'all'],
                    ['value' => 'error', 'label' => 'Error', 'colorKey' => 'error'],
                ],
            ],
            'urlParams' => [],
            'pageUrl' => '/items',
        ]);

        self::assertSame('#dc2626', ColorHelper::getFilterColor('status', 'error', 'error'));
        self::assertSame(2, substr_count($html, 'style="background: #dc2626;"'));
        self::assertMatchesRegularExpression('/<button[^>]*>.*Error.*<\/button>/s', $html);
        self::assertMatchesRegularExpression('/<a class="sel"[^>]*>.*Error.*<\/a>/s', $html);
    }

    public function testGroupedStatusFilterOnlyUsesLocalControlsWhenRequested(): void
    {
        $filter = [
            'param' => 'status',
            'current' => 'enabled',
            'label' => 'All',
            'groups' => [
                [
                    'inputId' => 'test-status',
                    'colorSet' => 'status',
                    'options' => [
                        ['value' => '', 'label' => 'All', 'status' => 'all'],
                        ['value' => 'enabled', 'label' => 'Enabled', 'colorKey' => 'enabled'],
                    ],
                ],
                [
                    'inputId' => 'test-type',
                    'param' => 'type',
                    'current' => 'scheduled',
                    'colorSet' => 'triggerType',
                    'options' => [
                        ['value' => '', 'label' => 'All Types', 'status' => 'all'],
                        ['value' => 'scheduled', 'label' => 'Scheduled', 'colorKey' => 'scheduled'],
                    ],
                ],
            ],
        ];
        $links = $this->renderComponent('filter-status', [
            'filter' => $filter,
            'urlParams' => ['status' => 'enabled', 'type' => 'scheduled'],
            'pageUrl' => '/items',
        ]);
        self::assertStringNotContainsString('data-lr-local-filter', $links);
        self::assertStringNotContainsString('<input', $links);
        self::assertMatchesRegularExpression('~<div class="btngroup">\s*<button ~', $links);
        self::assertSame(4, substr_count($links, 'href='));
        self::assertStringContainsString('type=scheduled', $links);

        $filter['local'] = true;
        $local = $this->renderComponent('filter-status', ['filter' => $filter]);
        self::assertStringNotContainsString('href=', $local);
        self::assertStringNotContainsString('style=', $local);
        self::assertStringContainsString('id="test-status" value="enabled"', $local);
        self::assertStringContainsString('id="test-type" value="scheduled"', $local);
        self::assertStringContainsString('data-lr-primary-input="test-status"', $local);
        self::assertMatchesRegularExpression('~<div class="btngroup">\s*<button ~', $local);
        self::assertMatchesRegularExpression('/<button[^>]*>\s*<span class="status enabled"><\/span>\s*Enabled\s*<\/button>/s', $local);
        self::assertSame(2, substr_count($local, 'class="sel"'));

        $filter['groups'][0]['current'] = '';
        $typeOnly = $this->renderComponent('filter-status', ['filter' => $filter]);
        self::assertMatchesRegularExpression('/<button[^>]*>\s*<span class="status all"><\/span>\s*All\s*<\/button>/s', $typeOnly);
        self::assertStringContainsString('id="test-type" value="scheduled"', $typeOnly);
        self::assertSame(2, substr_count($typeOnly, 'class="sel"'));
    }

    public function testMixBlendsHexColors(): void
    {
        // weight 0 = pure A, weight 1 = pure B.
        self::assertSame('#FF0000', ColorHelper::mix('#FF0000', '#0000FF', 0.0));
        self::assertSame('#0000FF', ColorHelper::mix('#FF0000', '#0000FF', 1.0));

        // Midpoint blends each channel (round half away from zero).
        self::assertSame('#800080', ColorHelper::mix('#FF0000', '#0000FF', 0.5));

        // Darken-toward-base — the documented hero use (#FACC15 → 0.6 toward #0B1220).
        self::assertSame('#6B5C1C', ColorHelper::mix('#FACC15', '#0B1220', 0.6));

        // 3-digit shorthand and a missing leading '#' are accepted.
        self::assertSame('#808080', ColorHelper::mix('#FFF', '#000', 0.5));
        self::assertSame('#FF0000', ColorHelper::mix('FF0000', '0000FF', 0.0));

        // Weight is clamped to [0, 1].
        self::assertSame('#0000FF', ColorHelper::mix('#FF0000', '#0000FF', 2.0));
        self::assertSame('#FF0000', ColorHelper::mix('#FF0000', '#0000FF', -1.0));

        // Unparseable input falls back to the parseable side; both bad → black.
        self::assertSame('#0000FF', ColorHelper::mix('nope', '#0000FF', 0.5));
        self::assertSame('#FF0000', ColorHelper::mix('#FF0000', 'nope', 0.5));
        self::assertSame('#000000', ColorHelper::mix('nope', 'nope'));
    }

    public function testLuminance(): void
    {
        self::assertSame(255, ColorHelper::luminance('#FFFFFF'));
        self::assertSame(0, ColorHelper::luminance('#000000'));
        self::assertSame(30, ColorHelper::luminance('#1E1E1E'));
        self::assertSame(102, ColorHelper::luminance('#1A73E8'));
        self::assertSame(0, ColorHelper::luminance('not-a-hex'));
    }

    public function testWithAlpha(): void
    {
        self::assertSame('#1A73E8FF', ColorHelper::withAlpha('#1A73E8', 1.0));
        self::assertSame('#1A73E880', ColorHelper::withAlpha('#1A73E8', 0.5));
        self::assertSame('#FFFFFF00', ColorHelper::withAlpha('#FFF', 0.0));   // 3-digit expands

        // Alpha clamps to [0, 1].
        self::assertSame('#000000FF', ColorHelper::withAlpha('#000000', 2.0));
        self::assertSame('#00000000', ColorHelper::withAlpha('#000000', -1.0));

        // Unparseable colour falls back to black, alpha still applied.
        self::assertSame('#00000080', ColorHelper::withAlpha('nope', 0.5));
    }

    public function testIconColorRoles(): void
    {
        // accent = most saturated, ink = least-saturated non-accent (order-independent).
        self::assertSame(
            ['accent' => '#FFD138', 'ink' => '#1E1E1E'],
            ColorHelper::iconColorRoles('<svg><path fill="#FFD138"/><g fill="#1E1E1E"/></svg>'),
        );
        self::assertSame(
            ['accent' => '#1A73E8', 'ink' => '#FFFFFF'],
            ColorHelper::iconColorRoles('<svg><rect fill="#FFFFFF"/><path fill="#1A73E8"/></svg>'),
        );

        // Single-colour icons: ink falls back to white / near-black by contrast.
        self::assertSame(
            ['accent' => '#1A73E8', 'ink' => '#FFFFFF'],
            ColorHelper::iconColorRoles('<svg><path fill="#1A73E8"/></svg>'),
        );
        self::assertSame(
            ['accent' => '#FFD138', 'ink' => '#1E1E1E'],
            ColorHelper::iconColorRoles('<svg><path fill="#FFD138"/></svg>'),
        );

        // No usable colour -> null.
        self::assertNull(ColorHelper::iconColorRoles('<svg><path d="M0 0h24"/></svg>'));
        self::assertNull(ColorHelper::iconColorRoles(null));
        self::assertNull(ColorHelper::iconColorRoles(''));
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function renderComponent(string $component, array $variables): string
    {
        return Craft::$app->getView()->renderTemplate(
            'lindemannrock-base/_components/' . $component,
            $variables,
            View::TEMPLATE_MODE_CP,
        );
    }
}
