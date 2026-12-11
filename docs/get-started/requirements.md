# Requirements

## System Requirements

| Requirement | Version |
|-------------|---------|
| [Craft CMS](https://craftcms.com/) | 5.12.6+ |
| [PHP](https://php.net/) | 8.2+ |

Craft 5.12.6 is the minimum because it fixes critical and other security vulnerabilities. It also retains Illuminate 11 support, which resolves the Carbon security-advisory conflicts encountered on Craft 5.12.3 and 5.12.4. Update older Craft installations before updating Base, and keep Craft on a current security patch release.

## Module Type

LindemannRock Base is a **Yii2 module**, not a standalone Craft plugin. It does not appear in the Craft Plugin Store or the CP plugin list. Instead, it is required as a Composer dependency by other LindemannRock plugins and registered automatically during bootstrap.

You do not need to install or enable it manually — any LindemannRock plugin that depends on it will include it in its own `composer.json` requirements.

## Dependencies

The following packages are installed automatically via Composer:

| Package | Version | Purpose |
|---------|---------|---------|
| [bacon/bacon-qr-code](https://github.com/Bacon/BaconQrCode) | 3.0+ | QR code PNG rendering through Craft's effective Imagick or GD image driver |
| [matomo/device-detector](https://github.com/matomo-org/device-detector) | 6.5+ | User-agent parsing for device detection (DeviceDetectionTrait) |
| [phpoffice/phpspreadsheet](https://github.com/PHPOffice/PhpSpreadsheet) | 3.0+ or 5.0+ | Excel (.xlsx) export support (ExportHelper) |
| [yiisoft/yii2-redis](https://github.com/yiisoft/yii2-redis) | 2.0+ | Yii Redis connection support (YiiRedisConnectionHelper) |
