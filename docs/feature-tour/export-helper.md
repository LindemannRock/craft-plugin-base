# ExportHelper @since(5.8.0)

Centralized CSV, JSON, and Excel export for all LindemannRock plugins. Handles format availability, filename generation, date column formatting, and formula injection protection.

## Format Availability

Export formats are controlled by `config/lindemannrock-base.php`. Plugins can also override formats in their own config files.

```php
use lindemannrock\base\helpers\ExportHelper;

// Check if a format is enabled
ExportHelper::isFormatEnabled('excel');  // true (default)
ExportHelper::isFormatEnabled('csv');    // true (default)
ExportHelper::isFormatEnabled('json');   // false (default)

// Accepts aliases
ExportHelper::isFormatEnabled('xlsx');   // Same as 'excel'
ExportHelper::normalizeFormat('xlsx');   // 'excel'
ExportHelper::extensionForFormat('excel'); // 'xlsx'

// List all enabled formats
ExportHelper::getEnabledFormats();       // ['csv', 'excel']

// Full resolved config (merges plugin + base configs)
ExportHelper::getConfig('my-plugin');   // ['excel' => true, 'csv' => true, 'json' => false]

// Options for select fields (order: Excel, CSV, JSON)
ExportHelper::getFormatOptions();
// [['value' => 'xlsx', 'label' => 'Excel (.xlsx)'], ['value' => 'csv', 'label' => 'CSV (.csv)']]
```

### Merging the cascade @since(5.26.0)

`mergeFormatConfig()` resolves the effective `csv`/`json`/`excel` toggles across a precedence cascade — later layers win, and only non-`null` values for the three known formats are applied. This is what [`ExportFormatSettingsTrait`](base-settings-traits.md#exportformatsettingstrait--per-plugin-export-format-toggles) uses to combine defaults, base config, the plugin's saved settings, and the plugin config file:

```php
ExportHelper::mergeFormatConfig(
    $defaults,       // your plugin's defaults
    $baseConfig,     // config/lindemannrock-base.php exports
    $settingsValues, // saved plugin settings
    $pluginConfig,   // config/my-plugin.php exports
);
// ['csv' => true, 'json' => false, 'excel' => true]
```

### Clearing the config cache @since(5.25.0)

Resolved format config is cached statically per request. Call `ExportHelper::clearConfigCache()` after changing export settings in the same request (e.g. in a settings-save action or a test) so the next read reflects the new values.

In Twig:

```twig
{% if lrExportEnabled('excel') %}...{% endif %}
{% set formats = lrExportFormats() %}
{% set options = lrExportFormatOptions() %}
```

## Generating Filenames

Three patterns for filename generation:

```php
// Pattern 1: Settings object + parts + extension (recommended)
$settings = MyPlugin::$plugin->getSettings();
ExportHelper::filename($settings, ['logs', 'last30days'], 'xlsx');
// → "my-plugin-logs-last30days-2026-01-24-153045.xlsx"

// Pattern 2: Simple prefix + extension
ExportHelper::filename('sms-logs', 'csv');
// → "sms-logs-2026-01-24-153045.csv"

// Pattern 3: Exact name (no modification)
ExportHelper::filename('exact-name.csv');
// → "exact-name.csv"
```

Generated timestamp filenames normalize the plugin/prefix and each filename part to safe lowercase filename segments. Exact names remain unchanged for callers that already provide a complete filename.

## Exporting Data

For CSV and JSON, pass a number when you want the recipient to calculate with it. Both formats preserve the supplied finite PHP value, so a calculation such as `0.1 + 0.2` can appear as `0.30000000000000004`. Apply any business rounding before export. When every digit matters for display, pass a string such as `'12.3400'` or `'00123'`. JSON keeps those values as strings. For CSV, [import the column as text](../resources/troubleshooting.md#why-did-an-amount-change-in-a-csv-or-json-download) to keep the spelling.

All export methods return a `craft\web\Response` — return them directly from a controller action.

### CSV Export

```php
$headers = ['Name', 'Email', 'Created'];
$rows = [
    ['name' => 'Alice', 'email' => 'alice@example.com', 'dateCreated' => $date],
    ['name' => 'Bob', 'email' => 'bob@example.com', 'dateCreated' => $date],
];

$filename = ExportHelper::filename('users', 'csv');
return ExportHelper::toCsv($rows, $headers, $filename, ['dateCreated']);
```

The `$dateColumns` parameter specifies which columns contain dates. CSV/Excel formats them as `2026-01-24 15:45:32` (database format).

### JSON Export

```php
$filename = ExportHelper::filename('users', 'json');
return ExportHelper::toJson($rows, $filename, ['dateCreated']);
```

JSON formats date columns as ISO 8601: `2026-01-24T15:45:32+00:00`.

PHP encodes each `JsonSerializable` result before calling the next serializer. During the export, callbacks and nested JSON operations see `serialize_precision=-1`. Leave that setting unchanged. Changing it even briefly can round numbers before Base can detect the change. Base restores the previous setting when the export finishes or throws.

### Excel Export

```php
$filename = ExportHelper::filename('users', 'xlsx');
return ExportHelper::toExcel($rows, $headers, $filename, ['dateCreated'], [
    'sheetTitle' => 'Users',
    'freezeHeader' => true,   // Default: true
    'autoFilter' => true,     // Default: true
    'columnWidths' => ['A' => 30, 'B' => 40],  // Optional custom widths
]);
```

Excel files include styled headers, auto-sized columns, frozen header row, auto-filter, alternating row colors, and thin borders.

#### Choosing cell types @since(5.44.0)

If someone will call a phone number or match an identifier from the sheet, pass it as a PHP string and enable `literalStrings`. Pass counts and amounts as native integers or floats when people will total them.

```php
return ExportHelper::dispatchTable(
    rows: [['+971501234567', '1E3', '12.3400', 3, 19.99]],
    headers: ['Recipient', 'Message', 'Reference', 'Items', 'Price'],
    format: 'xlsx',
    filename: 'orders.xlsx',
    excelOptions: ['literalStrings' => true, 'rejectNumericFallback' => true],
);
```

The first three cells keep their spelling. The last two are numbers. Check your database results before switching an existing export. If a count arrives as `'3'`, validate and convert that field at the source. A blanket cast of every numeric-looking string would also convert the message.

Both options default to `false`. Pass them in `options` for `excelContent()` and `toExcel()`, in `excelOptions` for `dispatchTable()`, or in each sheet’s `options` for `toExcelMulti()` and `dispatchSections()`. The formats `excel`, `xlsx` and `xls` all produce XLSX.

- With the default binding, PhpSpreadsheet can interpret `'+14'` as 14, `'1E3'` as 1000 and `'#N/A'` as an error. With `literalStrings`, all three are text. Date columns still use the site timezone. Booleans stay booleans and nulls stay blank. Literal text that would be truncated at 32,767 characters stops the export. Readers may normalize line endings or show empty strings as blanks.
- With `rejectNumericFallback`, a native number that needs text storage stops the export. Use this for totals, automated imports and viewers that ignore formatting or notes. This option does not validate numeric strings or require a value in every cell.

Base checks string column labels on every sheet, even when `literalStrings` is off. That option controls data rows only. Labels keep their line endings in the file. If a label would be truncated or changed by Excel’s text encoding, the entire export stops before download and the error identifies the sheet and cell (for example, `Responses!F1`).

The same encoding check applies to literal data cells. A single sequence such as `_x0041_` and adjacent sequences such as `_x0041__x0042_` keep their spelling. If two sequences share an underscore, as in `_x0041_x0042_`, a reader can turn the second sequence into a character. Base stops the workbook and identifies the cell when that conversion would change the text.

#### When a number becomes text

Base keeps integers through 15 digits on either side of zero as numbers. A float must round-trip through 15 significant decimal digits and the workbook writer’s numeric conversion. Zero is supported with either sign. Other magnitudes must be at least PHP’s smallest normal float and at most `9.99999999999999E+307`. A long decimal in the worksheet XML can still represent exactly the same float as `19.99`.

If a number fails those checks, Base stores its exact integer digits or a decimal that recreates the original float. For example, PHP’s `0.1 + 0.2` becomes the text `0.30000000000000004`. Base applies no currency rounding. If the business rule calls for rounding, apply it before exporting.

Look for a red **⚠** before the displayed value and open the note on that column’s header. The marker belongs to the cell format. The stored value contains only the number’s spelling. Text may sort separately and be skipped by totals. A narrow column can hide part of the display, and some readers discard notes or formatting. Read the cell type when processing files in code.

Base rejects native `INF`, `-INF` and `NAN` in either mode. It also rejects fallback outside the labeled columns, where it cannot attach the note. A failure stops the entire workbook before download. Check the sheet and cell in the error, correct the source and regenerate the file.

Workbook generation temporarily uses PHP `precision=-1` and restores the previous setting on exit. Leave it unchanged in callbacks. If PHP blocks the required setting, generation fails.

### Multi-Sheet Excel @since(5.13.1)

```php
return ExportHelper::toExcelMulti([
    [
        'title' => 'Users',
        'headers' => ['Name', 'Email'],
        'rows' => $userRows,
        'options' => ['literalStrings' => true],
    ],
    [
        'title' => 'Orders',
        'headers' => ['ID', 'Amount', 'Date'],
        'rows' => $orderRows,
        'dateColumns' => ['dateCreated'],
    ],
], 'full-export.xlsx');
```

### Streaming XLSX

Use `StreamingXlsxWriter` (Base 5.44.0+) when the source can yield one row at a time and the result will be delivered as a file. The existing `ExportHelper` Excel methods still use PhpSpreadsheet. They never switch writers or retry your data source.

Create an exclusive local directory outside the web root for each attempt. Give only the worker access (mode `0700`). The example assumes that `$orders` yields one order at a time, `$privateDirectory` already exists and your application supplies `$deliver`.

```php
use lindemannrock\base\export\StreamingXlsxWriter;

$writer = new StreamingXlsxWriter($privateDirectory);
try {
    $writer->beginSheet('Orders', ['Reference', 'Quantity'], [28, 12]);
    foreach ($orders as $order) {
        $writer->row([$order['reference'], $order['quantity']]);
    }
    $writer->endSheet();
    $writer->beginSheet('Exceptions', ['Reference', 'Reason']);
    $writer->endSheet();
    $file = $writer->finish();
} finally {
    $writer->abort();
}

try {
    $deliver($file['path'], $file['bytes'], $file['sha256']);
} finally {
    if (!unlink($file['path'])) {
        throw new RuntimeException('Could not remove the delivered workbook.');
    }
}
```

**Choose the cell types at the source.** Pass references like `'00042'` as strings and quantities like `42` as integers. Supply a list of text headers and one value per column in the same order. Project associative records and format dates before submission. Text stays literal, including formula-like headers, URLs, spaces, tabs and line endings. A boolean stays a boolean. `null` writes a blank cell and `''` writes empty text. Readers can display both as blank. A consumer that already converted null to empty text has lost that distinction.

Native numbers follow the 15-digit and magnitude rules above. The streaming writer rejects a number if its actual decimal token cannot reproduce the value. It never rounds to fit or substitutes text. Invalid UTF-8, unsupported XML controls, overlapping escapes, more than 32,767 UTF-16 units or more than 253 line feeds also stop the workbook. Cell errors identify the sheet number and address without printing the value.

**Plan the layout.** The example produces two sheets in order, including a header-only Exceptions sheet. Headers are bold and shaded. Cells wrap and have thin borders. Widths are fixed integers from 1 to 255, defaulting to 18. There is no autosizing or alternating fill. Set `filter: false` or `freeze: false` to disable the header filter or frozen first row.

Sheet names lose surrounding spaces and apostrophes. Base replaces `\ / ? * [ ] :` with hyphens. Use unique names ignoring case after cleanup, up to 31 UTF-16 units (256 input bytes maximum). Avoid empty names, `History`, controls and OOXML escape sequences.

- Allow up to 16,384 columns and 1,048,576 rows per sheet, including the header. Overflow fails by default. With `rollover: true`, the next row starts at A1 on the next available `Sheet2`, `Sheet3` and so on. Continuations keep widths and omit the header, freeze and filter. A later named sheet must still have a unique name.
- Allow up to 256 physical sheets, 4 MiB for the encoded row through its final cell and 2,000,000,000 bytes of combined worksheet XML. The archive must be smaller than 2 GiB. Reserve space for the worksheet files and the ZIP at the same time.

**Check before publishing.** Call `finish()` once after closing every sheet. It verifies the archive and submitted cells, then returns a closed file, its byte count, SHA-256 and an ordered `sheets` list with `name`, `rows` (including any header) and `columns`. Compare those counts with your source. The writer cannot detect records your query omitted.

Your application owns authorization, queueing, delivery, retention and cleanup of the returned file. The example assumes synchronous delivery. Keep the file until an asynchronous transfer completes. `abort()` releases only writer-owned files and can be repeated. After worker loss, reclaim the private attempt directory only when you know the worker has stopped. See [troubleshooting](../resources/troubleshooting.md#why-did-my-streaming-workbook-stop).

### ZIP Archive @since(5.13.1)

Bundle multiple files into a ZIP download. Use the content-only helpers (`csvContent` / `excelContent`) to build the pieces, then `toZip` to package them.

```php
$csvContent = ExportHelper::csvContent($rows, $headers, ['dateCreated']);
$xlsxContent = ExportHelper::excelContent($rows, $headers, ['dateCreated']);

return ExportHelper::toZip([
    ['name' => 'users.csv', 'content' => $csvContent],
    ['name' => 'users.xlsx', 'content' => $xlsxContent],
    ['name' => 'metadata.json', 'content' => json_encode($meta)],
], 'export-bundle.zip');
```

## Content-Only Methods

Use `csvContent()` / `excelContent()` (@since 5.25.0) and `jsonContent()` / `zipContent()` (@since 5.26.0) when you need raw file bytes instead of an HTTP `Response`. Typical use cases: queued background exports that write to disk, bundling into a ZIP, attaching to an email, storing in an asset volume.

```php
// Raw CSV bytes
$csv = ExportHelper::csvContent($rows, $headers, ['dateCreated']);

// Raw JSON bytes
$json = ExportHelper::jsonContent($rows, ['dateCreated']);

// Custom delimiter / enclosure (e.g. semicolon-separated for European locales)
$csv = ExportHelper::csvContent($rows, $headers, ['dateCreated'], ';', '"');

// Raw XLSX bytes
$xlsx = ExportHelper::excelContent($rows, $headers, ['dateCreated'], [
    'sheetTitle' => 'Users',
    'freezeHeader' => true,
    'autoFilter' => true,
]);

// Write to file storage
file_put_contents('/path/to/export.xlsx', $xlsx);

// Or attach to an email
$message->attachContent($xlsx, ['fileName' => 'users.xlsx', 'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);

// Raw ZIP bytes
$zip = ExportHelper::zipContent([
    'users.csv' => $csv,
    'users.xlsx' => $xlsx,
]);
```

`csvContent()` and `excelContent()` apply the same formula-injection sanitization, header styling, and date formatting as the `Response`-returning methods — `toCsv()` and `toExcel()` are thin wrappers around them. `zipContent()` normalizes ZIP member names while preserving safe subfolders. `toJson()` and `toZip()` likewise delegate to the content-only helpers.

## Empty Data Handling

Check for empty data before exporting:

```php
// In CP controllers — redirect with flash message
if (empty($rows)) {
    Craft::$app->getSession()->setError(Craft::t('my-plugin', 'No data to export.'));
    return $this->redirect(Craft::$app->getRequest()->getReferrer());
}

// Or throw an exception (for API exports)
ExportHelper::assertNotEmpty($rows);  // Throws BadRequestHttpException
```

## Date Column Formatting

Format date columns manually when you need the formatted data without sending a download response:

```php
// For CSV/Excel: formats to local time Y-m-d H:i:s
$rows = ExportHelper::formatDateColumns($rows, ['dateCreated', 'dateUpdated']);

// For JSON/API: formats to ISO 8601 with timezone offset
$rows = ExportHelper::formatDateColumnsForApi($rows, ['dateCreated']);
```

The `toCsv`, `toJson`, and `toExcel` methods call these internally when you pass `$dateColumns`, so you only need these for custom export logic.

## Security

**CSV** applies the same formula guard to column labels and data, including each CSV in a section export. A label such as `=1+2` becomes `'=1+2`. The guard adds an apostrophe for an initial tab, carriage return or line feed, and for `=` or `@` even after leading whitespace. It also guards `+` and `-` unless they introduce digits with an optional decimal part separated by a dot or comma. For example, `+971501234567` and `-12.50` pass through, while `+A1` and `-1e3` get the prefix.

**Excel** stores column labels as text on every sheet. Labels such as `=1+2`, `001`, `+42`, `12.00` and `1E3` keep their spelling without a visible apostrophe. Data rows always protect formula-like strings. Enable `literalStrings` to keep other strings, including signed numbers and error codes, as text too.

**JSON** keeps the original labels and property names. If you match CSV columns by name during import, [check the exported header](../resources/troubleshooting.md#why-does-a-csv-column-label-start-with-an-apostrophe) before mapping it.

### Custom Writers @since(5.25.0)

If you build your own XLSX writer, bind every column label with `setCellValueExplicit($cellRef, $label, DataType::TYPE_STRING)`. For legacy data binding, use `isDangerousValue()` as shown below. A custom writer owns its own numeric checks and literal-string handling.

```php
foreach ($row as $value) {
    if (ExportHelper::isDangerousValue($value)) {
        $sheet->setCellValueExplicit($cellRef, $value, DataType::TYPE_STRING);
    } else {
        $sheet->setCellValue($cellRef, $value);
    }
}
```

`TYPE_STRING` tells PhpSpreadsheet to treat the value as a literal string regardless of leading characters — no visible quote prefix, fully formula-safe.

## Typical Controller Pattern

```php
public function actionExport(): Response
{
    $this->requirePermission('myPlugin:downloadLogs');

    $format = Craft::$app->getRequest()->getRequiredBodyParam('format');
    $dateRange = DateRangeHelper::normalize(
        Craft::$app->getRequest()->getBodyParam('dateRange')
    );

    $rows = MyPlugin::$plugin->getService()->getExportData($dateRange);

    if (empty($rows)) {
        Craft::$app->getSession()->setError(Craft::t('my-plugin', 'No data to export.'));
        return $this->redirect(Craft::$app->getRequest()->getReferrer());
    }

    $headers = ['Date', 'Event', 'Status'];
    $settings = MyPlugin::$plugin->getSettings();
    $extension = ExportHelper::extensionForFormat($format);
    $filename = ExportHelper::filename($settings, ['logs', $dateRange], $extension);

    return ExportHelper::dispatchTable(
        rows: $rows,
        headers: $headers,
        format: $format,
        filename: $filename,
        dateColumns: ['dateCreated'],
        excelOptions: ['sheetTitle' => 'Logs'],
    );
}
```

## Multi-Section Controller Pattern @since(5.26.0)

Use `dispatchSections()` when one export contains multiple logical tables. It returns a multi-sheet workbook for Excel, a ZIP of CSV files for CSV, and a structured JSON payload for JSON.

```php
public function actionExportAnalytics(): Response
{
    $format = Craft::$app->getRequest()->getRequiredBodyParam('format');
    ExportHelper::assertFormatEnabled($format, 'my-plugin');

    $sections = [
        [
            'key' => 'summary',
            'title' => 'Summary',
            'filename' => 'summary.csv',
            'headers' => ['Metric', 'Value'],
            'rows' => $summaryRows,
        ],
        [
            'key' => 'rawRows',
            'title' => 'Raw Rows',
            'filename' => 'raw-rows.csv',
            'headers' => ['Date', 'Event'],
            'rows' => $rawRows,
            'dateColumns' => ['dateCreated'],
        ],
    ];

    $settings = MyPlugin::$plugin->getSettings();
    $extension = $format === 'csv' ? 'zip' : ExportHelper::extensionForFormat($format);
    $filename = ExportHelper::filename($settings, ['analytics'], $extension);

    return ExportHelper::dispatchSections($sections, $format, $filename);
}
```

## Next Steps

- [Configuration](../get-started/configuration.md) — enabling/disabling export formats
- [Components](../template-guides/components.md) — using the export-menu component in templates
- [Twig Filters & Functions](../template-guides/twig-filters-functions.md) — export-related Twig functions
