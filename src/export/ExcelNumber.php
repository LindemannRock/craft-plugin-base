<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\export;

/**
 * Shared numeric eligibility before writer-specific serialization checks.
 *
 * @internal
 * @since 5.44.0
 */
final class ExcelNumber
{
    public static function token(int|float $value): ?string
    {
        if (is_int($value)) {
            return abs($value) <= 999999999999999 ? (string)$value : null;
        }

        $magnitude = abs($value);
        if (!is_finite($value) || ($magnitude > 0 && $magnitude < PHP_FLOAT_MIN)
            || $magnitude > 9.99999999999999E+307
        ) {
            return null;
        }

        // H is locale-independent. Excel accepts at most 15 significant digits.
        $token = sprintf('%.15H', $value);
        return (float)$token === $value ? $token : null;
    }
}
