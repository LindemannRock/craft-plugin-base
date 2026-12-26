# Troubleshooting

Common issues when using the base module and how to resolve them.

## Why are some labels still in English after I select Bokmål?

Check that your account **Language** is Norwegian Bokmål. Changing the formatting locale alone leaves the interface language unchanged. If you use custom translations, check the [Bokmål override path](translations.md) for this plugin. Shared controls use `translations/nb/lindemannrock-base.php`.

## Composer Blocks an Update on Older Craft Versions

**Symptom:** Composer reports that Base requires Craft 5.12.7 or newer, or rejects an older Craft version because of dependency security advisories.

**Cause:** Base 5.43.0 requires Craft 5.12.7, which updates Yii to 2.0.56. Sites pinned to Craft 5.12.3 or 5.12.4 can also encounter a Carbon advisory through Illuminate Support 10.

**Fix:** Update Craft to a current patched Craft 5 release, at least 5.12.7, as part of the Base update. If Composer still reports a conflict, run `composer why-not craftcms/cms 5.12.7` to identify blocking requirements. Keep Composer's security advisory blocking enabled. See [Requirements](../get-started/requirements.md).

---

## The filter button says All but some items are missing

In a grouped filter, **All** applies to the first group. Open the menu and check the selected option in each remaining group. For example, choose **All Types** to clear a type restriction. Clear any search text as well.

## Twig Functions Not Available

**Symptom:** Error like `Unknown "lrDatetime" filter` or `Unknown "lrPaletteColor" function`.

**Cause:** The base module hasn't been registered yet. Twig extensions are loaded when `Base::register()` runs, which happens inside `PluginHelper::bootstrap()`.

**Fix:** Ensure your plugin calls `PluginHelper::bootstrap()` in its `init()` method:

```php
public function init(): void
{
    parent::init();
    PluginHelper::bootstrap($this, 'myHelper');
}
```

If you're working on a module (not a plugin), call `Base::register()` directly in your module's `init()`.

---

## Helper Variable Returns Default Names

**Symptom:** `{{ myHelper.fullName }}` returns the default plugin name instead of a custom name.

**Cause:** The Settings model doesn't use `SettingsDisplayNameTrait`, or the `$pluginName` property is empty.

**Fix:** Add the trait and property to your Settings model:

```php
use lindemannrock\base\traits\SettingsDisplayNameTrait;

class Settings extends Model
{
    use SettingsDisplayNameTrait;

    public ?string $pluginName = null;
}
```

The helper falls back to the plugin's default `name` when the trait is missing or `$pluginName` is `null`.

---

## Color Set Not Found

**Symptom:** Badges or filters show no color, or `lrSetColor('mySet', 'active')` returns the default color.

**Cause:** The color set wasn't registered before templates rendered.

**Fix:** Register color sets in the `options` array of `bootstrap()`:

```php
PluginHelper::bootstrap($this, 'myHelper', [], [], [
    'colorSets' => [
        'mySet' => [
            'active' => ColorHelper::getPaletteColor('teal'),
            'inactive' => ColorHelper::getPaletteColor('red'),
        ],
    ],
]);
```

Or register them manually before any template rendering:

```php
ColorHelper::registerColorSet('mySet', [
    'active' => ColorHelper::getPaletteColor('teal'),
]);
```

---

## Date Formatting Shows Wrong Timezone

**Symptom:** Dates appear in UTC instead of the site's timezone.

**Cause:** The `$isUtc` parameter defaults to `true`, meaning the input is treated as UTC and converted to the Craft timezone. If your date is already in local time, pass `false`.

**Fix:**

```php
// Input is UTC (database value) — default behavior
DateFormatHelper::formatDatetime($utcDate);

// Input is already in local time
DateFormatHelper::formatDatetime($localDate, isUtc: false);
```

In Twig:

```twig
{{ localDate|lrDatetime('cascade', null, true, false) }}
```

---

## Analytics grouping requires MySQL timezone data

**Symptom:** An analytics query using `DateFormatHelper::localDateExpression()` or `localHourExpression()` throws an `InvalidConfigException` saying the configured named timezone requires MySQL timezone tables.

**Cause:** MySQL cannot apply a named zone such as `America/Los_Angeles` unless its timezone tables are populated. Continuing would otherwise produce `NULL` groups or group historical rows with the wrong daylight-saving offset.

**Fix:** Ask the database administrator or hosting provider to populate MySQL's timezone tables, then retry the request. You can verify the server with a constant-only query:

```sql
SELECT CONVERT_TZ('2026-01-01 00:00:00', '+00:00', 'America/Los_Angeles');
```

A non-`NULL` result confirms that MySQL recognizes the zone. A fixed timezone identifier does not need named-zone data, but use one only when the site intentionally has a constant UTC offset; it is not a safe fallback for a region that observes daylight saving time.

---

## Saved Plugin Date Formats Are Ignored During Bootstrap

**Symptom:** A plugin uses the global date/time format during startup and continues using it later in the same request, even though the plugin has saved format overrides.

**Cause:** An older Base version can cache the plugin-specific cascade while Craft is still registering plugins. At that point the global Base and plugin-file layers are available, but the plugin's database settings are not.

**Fix:** Update to LindemannRock Base 5.37+. Keep passing the plugin's explicit handle from startup and Craft-owned display contexts; removing the handle only hides the missing cascade. Current Base returns the usable startup result without caching it, then resolves and caches database settings after Craft registers the plugin.

Manual cache clearing is still useful after changing settings within the same request, but it is not required to recover from normal plugin registration.

---

## Why does a CSV column label start with an apostrophe?

If a field label is `=1+2`, [ExportHelper](../feature-tour/export-helper.md#security) writes `'=1+2` in the CSV header to prevent spreadsheets from evaluating it. The apostrophe is part of the field a CSV reader sees.

If automatic mapping misses the column, select it by position or match the exported spelling. When two labels look identical, check the sample values under each one. Keep the protection in the CSV. For a spreadsheet with literal labels and no visible prefix, choose Excel.

## Why did an amount change in a CSV or JSON download?

Open the file in a text editor first. If the digits are correct there, check how your spreadsheet imports and displays the column. Import phone numbers and identifiers as text to keep a leading plus sign or zeros.

If the file itself contains a rounded amount, check the value your plugin passes to [ExportHelper](../feature-tour/export-helper.md#exporting-data). Older exports could lose digits during conversion. Regenerate the file from the original data after updating Base. An amount already rounded by the source cannot be recovered during export.

If JSON generation fails only on a queue worker, compare its PHP `serialize_precision` setting with the web runtime. When the value differs from `-1` and PHP prevents a temporary override, Base stops the export to avoid returning rounded numbers.

## Why did Excel drop a plus sign or skip an amount in a total?

If a phone number lost its leading `+` or a message such as `1E3` became `1000`, regenerate the export from the original strings with [literalStrings enabled](../feature-tour/export-helper.md#excel-export). Changing the cell format after opening the file cannot recover the original spelling.

If an amount has a **⚠**, open the note on the column header. Base stored the number as text to preserve its value. Widen the column if necessary. Check the cell type even if your viewer hides the marker. Sorting can group text separately and `SUM` can skip it. Avoid converting the entire column to numbers, which can discard digits.

For a calculation, check that the source supplies native numbers at the intended precision. Enable `rejectNumericFallback` to stop generation if a number would become text. If the error names a cell, check that row for overflow, an undefined calculation or a value outside Excel’s precision range. Native infinities and `NAN` always stop the export.

If Excel cannot preserve the text in a cell, use the address in the error to find the source. For example, `Responses!F1` points to the sixth column label on the Responses sheet. Check the label for more than 32,767 characters or overlapping escape sequences such as `_x0041_x0042_`. Choose a shorter, distinct label or reword the overlapping sequence and export again. Every sheet checks its labels, even with `literalStrings` off.

For a data row, check the original value for the same issues. Use a JSON export if available to keep the message intact. Disabling literal mode can silently change the text.

## Why did my streaming workbook stop?

For a [streaming XLSX](../feature-tour/export-helper.md#streaming-xlsx) cell error, count the header as row 1 on each named sheet. Check the indicated source value for invalid text, overlapping escapes or a number that loses precision. Preserve identifiers as strings at the source. For calculations, correct the input or choose a format that supports the required precision.

For a staging or verification failure, check worker access to the private directory and available space for both uncompressed sheets and the archive. Discard the attempt and start a fresh one after resolving the cause. Never serve an archive from a failed attempt, even if it opens. If cleanup failed or the worker died, confirm ownership and that no worker is still using the directory before removing its files.

## Export Button Not Showing

**Symptom:** The export menu component renders nothing.

**Cause:** Either the user lacks the required permission, the `action` parameter is empty, or all export formats are disabled in config.

**Fix:** Check these in order:

1. Verify the permission (if set) is registered and granted to the user
2. Ensure `action` is not empty
3. Check `config/lindemannrock-base.php` — at least one format must be enabled:

```php
return [
    'exports' => [
        'excel' => true,  // At least one must be true
        'csv' => true,
        'json' => false,
    ],
];
```

---

## Settings Not Saving to Database

**Symptom:** Settings save without errors but revert to defaults on page reload.

**Cause:** The settings table doesn't exist, or the `tableName()` return value doesn't match the actual table.

**Fix:**

1. Verify the table exists in your database
2. Check that `tableName()` returns the correct name (without `{{%` prefix):

```php
protected static function tableName(): string
{
    return 'myplugin_settings'; // Must match actual table name
}
```

3. Ensure the table has an `id` column — `SettingsPersistenceTrait` always reads/writes row with `id = 1`

---

## JSON Fields Not Decoding

**Symptom:** A JSON setting returns a raw string instead of an array.

**Cause:** The field isn't listed in `jsonFields()`.

**Fix:** Add the field name to the `jsonFields()` method in your Settings model:

```php
protected static function jsonFields(): array
{
    return ['allowedDomains', 'excludePatterns'];
}
```

The trait JSON-encodes these fields on save and JSON-decodes them on load.

---

## SQL Expression Errors with PostgreSQL

**Symptom:** Timezone or JSON queries fail on PostgreSQL but work on MySQL.

**Cause:** Using MySQL-specific SQL instead of the DB-agnostic helpers.

**Fix:** Replace raw SQL with the helper methods:

```php
// Instead of MySQL-specific CONVERT_TZ
$dateExpr = DateFormatHelper::localDateExpression('dateCreated');

// Instead of MySQL-specific JSON_EXTRACT
$valueExpr = DbHelper::jsonExtract('metadata', 'provider');

// Instead of MySQL-specific GROUP_CONCAT
$concatExpr = DbHelper::groupConcat('tag', ', ');
```

These methods generate the correct SQL for the current database driver.

---

## Phone Input Not Detecting Country

**Symptom:** Pasting an international number doesn't auto-select the country.

**Cause:** The pasted number doesn't start with `+` or `00`, or the detected country isn't in `allowedCountries`.

**Fix:**

- The auto-detection only triggers for numbers starting with `+` or `00`
- Check that the country is included in `allowedCountries` (or use `['*']` for all countries)
- The component fires `lr:phoneCountryNotAllowed` when the detected country isn't in the allowed list — listen for this event to show a user-facing message

---

## A deferred queue job reports a proxy error

If a long-delay wrapper fails while contacting the proxy, restore the connection and retry that wrapper in Craft’s Queue Manager. Base looks up the child ID it recorded before contacting the proxy. A retry can notify the broker about the existing child, even if the broker received the first notification. Starting a new schedule creates a separate request.

See [Portable queue scheduler](../feature-tour/portable-queue-scheduler.md#retrying-a-deferred-handoff) for the recovery behavior.

---

## Integration Test Cleanup Fails

**Symptom:** PHPUnit reports an error during teardown. In older Base versions, later tests may also inherit a stubbed component or acting user, and tracked fixtures may remain.

**Cause:** A cleanup operation threw an exception or PHP error. For example, deleting a test-owned row can fail when its database connection is unavailable. Older teardown implementations stopped immediately and skipped subsequent restoration.

**Fix:** Use a Base version with failure-safe `IntegrationTestCase::tearDown()`, which attempts each remaining cleanup phase before rethrowing the first failure. Then resolve the reported cleanup error and remove only the exact test-owned resources left by the failed operation; continued teardown does not guarantee that a failed deletion succeeded.

Put plugin-specific cleanup in `cleanupExternalState()` and handle independent resources separately. If you override `tearDown()`, ensure Base's teardown is reached even when your cleanup fails. See [Testing Utilities](../feature-tour/testing.md#integrationtestcase) for the phase order and hook responsibilities.

---

## Next Steps

- [Installation](../get-started/installation.md) — setup and bootstrap instructions
- [Configuration](../get-started/configuration.md) — config file reference
- [Bootstrapping](../developers/bootstrapping.md) — detailed bootstrap flow

## A job requires manual retry after its worker stopped

An opted-in job can reject a later reservation before its body runs. Check the failed row’s error in Craft’s Queue Manager and inspect the operation for completed work or an admitted successor. Once it is safe to resume, retry the failed row to start a fresh attempt count. See [Worker reservation checks](../feature-tour/worker-reservations.md).
