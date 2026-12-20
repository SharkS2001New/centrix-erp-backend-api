<?php

namespace App\Services\Background;

use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use RuntimeException;

class ReportExportService
{
    private const FILE_PROGRESS_CHUNK = 250;

    public function __construct(
        protected ReportBrandingService $branding,
        protected ExportInventoryQtyFormatter $inventoryQty,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  array<string, mixed>|null  $footerRow
     * @param  callable(callable(list<array<string, mixed>>): void): void  $streamSource
     * @return array{disk_path: string, filename: string, mime_type: string, row_count: int, truncated?: bool, pdf_truncated?: bool}
     */
    public function generateStreaming(
        string $format,
        string $basename,
        array $meta,
        array $columns,
        ?array $footerRow,
        int $organizationId,
        string $taskId,
        callable $streamSource,
        ?callable $onProgress = null,
    ): array {
        $format = strtolower($format);
        if ($organizationId > 0) {
            $meta = $this->branding->enrichMeta($meta, $organizationId);
        }
        $safeBase = $this->sanitizeFilename($basename ?: 'report');
        $exportRoot = trim((string) config('background.export_directory', 'private/exports'), '/');
        $directory = $exportRoot.'/'.$organizationId;
        $fullDirectory = storage_path('app/'.$directory);
        if (! is_dir($fullDirectory)) {
            mkdir($fullDirectory, 0755, true);
        }

        return match ($format) {
            'csv' => $this->streamCsv($directory, $safeBase, $taskId, $meta, $columns, $streamSource, $onProgress),
            'pdf', 'print' => $this->streamPdf($directory, $safeBase, $taskId, $meta, $columns, $footerRow, $streamSource, $onProgress),
            default => throw new RuntimeException("Unsupported export format [{$format}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $footerRow
     * @return array{disk_path: string, filename: string, mime_type: string, row_count: int}
     */
    public function generate(
        string $format,
        string $basename,
        array $meta,
        array $columns,
        array $rows,
        ?array $footerRow = null,
        int $organizationId = 0,
        string $taskId = '',
        ?callable $onProgress = null,
    ): array {
        return $this->generateStreaming(
            $format,
            $basename,
            $meta,
            $columns,
            $footerRow,
            $organizationId,
            $taskId,
            static function (callable $onBatch) use ($rows): void {
                if ($rows !== []) {
                    $onBatch($rows);
                }
            },
            $onProgress,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  callable(callable(list<array<string, mixed>>): void): void  $streamSource
     * @return array{disk_path: string, filename: string, mime_type: string, row_count: int, truncated?: bool}
     */
    protected function streamCsv(
        string $directory,
        string $basename,
        string $taskId,
        array $meta,
        array $columns,
        callable $streamSource,
        ?callable $onProgress = null,
    ): array {
        $filename = $basename.'-'.$taskId.'.csv';
        $diskPath = $directory.'/'.$filename;
        $absolute = storage_path('app/'.$diskPath);

        $writer = new CsvWriter;
        $writer->openToFile($absolute);

        foreach ($this->metaLines($meta) as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(array_map(fn (array $col) => $col['label'], $columns)));

        $rowCount = 0;
        $streamSource(function (array $batch) use ($writer, $columns, &$rowCount, $onProgress): void {
            foreach ($batch as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (array_key_exists('__section_title', $row)) {
                    $title = trim((string) ($row['__section_title'] ?? ''));
                    $writer->addRow(Row::fromValues([]));
                    $writer->addRow(Row::fromValues([$title !== '' ? $title : 'Section']));
                    continue;
                }
                $writer->addRow(Row::fromValues(
                    array_map(fn (array $col) => $this->cellValue($row, $col), $columns),
                ));
                $rowCount++;
                if ($onProgress !== null && $rowCount % self::FILE_PROGRESS_CHUNK === 0) {
                    $onProgress(90, 'Writing CSV… ('.number_format($rowCount).' rows)', $rowCount, null);
                }
            }
        });

        $writer->close();

        return [
            'disk_path' => $diskPath,
            'filename' => $basename.'.csv',
            'mime_type' => 'text/csv',
            'row_count' => $rowCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  array<string, mixed>|null  $footerRow
     * @param  callable(callable(list<array<string, mixed>>): void): void  $streamSource
     * @return array{disk_path: string, filename: string, mime_type: string, row_count: int, pdf_truncated?: bool, truncated?: bool}
     */
    protected function streamPdf(
        string $directory,
        string $basename,
        string $taskId,
        array $meta,
        array $columns,
        ?array $footerRow,
        callable $streamSource,
        ?callable $onProgress = null,
    ): array {
        $pdfMaxRows = (int) config('background.pdf_max_rows', 2500);
        $filename = $basename.'-'.$taskId.'.pdf';
        $diskPath = $directory.'/'.$filename;
        $absolute = storage_path('app/'.$diskPath);

        $pdfRows = [];
        $rowCount = 0;
        $pdfTruncated = false;
        $sourceTruncated = false;

        $streamSource(function (array $batch) use (&$pdfRows, &$rowCount, &$pdfTruncated, &$sourceTruncated, $pdfMaxRows): void {
            foreach ($batch as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rowCount++;
                if (count($pdfRows) < $pdfMaxRows) {
                    $pdfRows[] = $row;
                } else {
                    $pdfTruncated = true;
                }
            }
        });

        if ($pdfTruncated) {
            $meta = array_merge($meta, [
                'extra_lines' => array_merge(
                    $meta['extra_lines'] ?? [],
                    ['PDF limited to first '.$pdfMaxRows.' rows. Use CSV for the full export.'],
                ),
            ]);
        }

        if ($onProgress !== null) {
            $onProgress(89, 'Building PDF layout…');
        }

        @ini_set('memory_limit', '768M');

        $html = $this->buildPrintHtml($meta, $columns, $pdfRows, $footerRow, $onProgress);

        if ($onProgress !== null) {
            $onProgress(96, 'Rendering PDF…');
        }

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $tableColumns = array_values(array_filter(
            $columns,
            fn (array $column) => ! $this->isPrintAsRowColumn($column),
        ));
        $orientation = $this->resolvePrintOrientation($meta, $tableColumns, $pdfRows);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();
        file_put_contents($absolute, $dompdf->output());

        return [
            'disk_path' => $diskPath,
            'filename' => $basename.'.pdf',
            'mime_type' => 'application/pdf',
            'row_count' => min($rowCount, $pdfMaxRows),
            'pdf_truncated' => $pdfTruncated,
            'truncated' => $sourceTruncated || $pdfTruncated,
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    protected function metaLines(array $meta): array
    {
        $lines = [];
        if (! empty($meta['organization_name'])) {
            $lines[] = (string) $meta['organization_name'];
        }
        if (! empty($meta['title'])) {
            $lines[] = (string) $meta['title'];
        }
        if (! empty($meta['subtitle'])) {
            $lines[] = (string) $meta['subtitle'];
        }
        if (! empty($meta['from_date']) || ! empty($meta['to_date'])) {
            $lines[] = 'Period: '.($meta['from_date'] ?: '—').' – '.($meta['to_date'] ?: '—');
        }
        if (! empty($meta['branch_name'])) {
            $lines[] = 'Branch: '.$meta['branch_name'];
        }
        foreach ($meta['extra_lines'] ?? [] as $line) {
            if (is_string($line) && $line !== '') {
                $lines[] = $line;
            }
        }
        if (! empty($meta['printed_at'])) {
            $lines[] = 'Printed: '.$meta['printed_at'];
        }

        return $lines;
    }

    /**
     * Report title block for PDF/HTML — org name lives in the branded header when enabled.
     *
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    protected function reportDetailMetaLines(array $meta): array
    {
        $lines = $this->metaLines($meta);
        $branding = is_array($meta['branding'] ?? null) ? $meta['branding'] : null;
        $organizationNameInHeader = $branding !== null
            && ($branding['show_header'] ?? false)
            && in_array($branding['display'] ?? 'name', ['name', 'logo_and_name'], true);
        if ($organizationNameInHeader && $lines !== []) {
            array_shift($lines);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{key: string, label: string, align?: string}  $column
     */
    protected function cellValue(array $row, array $column): string
    {
        $key = (string) ($column['key'] ?? '');
        $value = $row[$key] ?? '';
        if ($value === null) {
            return '';
        }

        $formattedQty = $this->inventoryQty->format($value, $row, $key);
        if ($formattedQty !== null) {
            return $formattedQty;
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value) ?: '';
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{key: string, label: string, align?: string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $footerRow
     */
    protected function buildPrintHtml(
        array $meta,
        array $columns,
        array $rows,
        ?array $footerRow,
        ?callable $onProgress = null,
    ): string {
        $escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $branding = is_array($meta['branding'] ?? null) ? $meta['branding'] : [];
        $styles = $this->branding->documentStyles();
        $orgHeaderHtml = $this->branding->buildOrgHeaderHtml($branding);
        $watermarkHtml = $this->branding->buildWatermarkHtml($branding);
        $footerText = trim((string) ($branding['document_footer_text'] ?? ''));

        $metaHtml = '';
        foreach ($this->reportDetailMetaLines($meta) as $index => $line) {
            $metaHtml .= $index === 0
                ? '<h1>'.$escape($line).'</h1>'
                : '<p>'.$escape($line).'</p>';
        }

        $tableColumns = array_values(array_filter(
            $columns,
            fn (array $column) => ! $this->isPrintAsRowColumn($column),
        ));
        $noteColumns = array_values(array_filter(
            $columns,
            fn (array $column) => $this->isPrintAsRowColumn($column),
        ));
        $colSpan = max(1, count($tableColumns));
        $wideTable = count($tableColumns) >= 6;
        $veryWide = count($tableColumns) >= 10;
        $compactCss = $wideTable
            ? ($veryWide
                ? 'table { font-size: 7px; } th, td { padding: 2px 3px; }'
                : 'table { font-size: 8px; } th, td { padding: 3px 4px; }')
            : '';
        $wrapCss = 'table { table-layout: fixed; }'
            .' th, td { vertical-align: top; overflow-wrap: anywhere; word-break: break-word; white-space: normal; }'
            .' th.num, td.num { white-space: nowrap; overflow-wrap: normal; word-break: normal; }'
            .' th.wrap, td.wrap { white-space: normal; overflow-wrap: anywhere; word-break: break-word; }';

        $head = '';
        foreach ($tableColumns as $column) {
            $head .= '<th'.$this->printCellClassAttr($column).'>'.$escape($column['label']).'</th>';
        }

        $sections = $this->splitPrintSections($rows);
        $hasNamedSections = count($sections) > 1
            || (($sections[0]['title'] ?? null) !== null && ($sections[0]['title'] ?? '') !== '');

        $sectionsHtml = '';
        $processed = 0;
        $total = count($rows);
        foreach ($sections as $sectionIndex => $section) {
            $sectionRows = $section['rows'];
            $sectionTitle = trim((string) ($section['title'] ?? ''));
            $pageClass = $sectionIndex > 0 ? ' class="print-section print-section-break"' : ' class="print-section"';

            $sectionsHtml .= '<div'.$pageClass.'>';
            if ($sectionTitle !== '') {
                $sectionsHtml .= '<h1 class="section-title">'.$escape($sectionTitle).'</h1>';
            }

            $body = '';
            foreach ($sectionRows as $row) {
                $body .= '<tr>';
                foreach ($tableColumns as $column) {
                    $body .= '<td'.$this->printCellClassAttr($column).'>'.$escape($this->cellValue($row, $column)).'</td>';
                }
                $body .= '</tr>';

                foreach ($noteColumns as $noteColumn) {
                    $note = trim($this->cellValue($row, $noteColumn));
                    if ($note === '') {
                        continue;
                    }
                    $label = trim((string) ($noteColumn['label'] ?? 'Reason'));
                    $body .= '<tr class="note-row"><td colspan="'.$colSpan.'"><strong>'
                        .$escape($label !== '' ? $label : 'Reason')
                        .':</strong> '
                        .$escape($note)
                        .'</td></tr>';
                }

                $processed++;
                if ($onProgress !== null && $total > 0 && $processed % self::FILE_PROGRESS_CHUNK === 0) {
                    $onProgress(
                        90 + (int) floor(($processed / $total) * 5),
                        'Building PDF rows… ('.number_format($processed).' of '.number_format($total).')',
                        $processed,
                        $total,
                    );
                }
            }

            $foot = '';
            // Global footer only when this is a single untitled section.
            if (! $hasNamedSections && is_array($footerRow) && $footerRow !== []) {
                $foot .= '<tfoot><tr>';
                foreach ($tableColumns as $index => $column) {
                    $value = $footerRow[$column['key']] ?? ($index === 0 ? 'Totals' : '');
                    $foot .= '<td'.$this->printCellClassAttr($column).'>'.$escape($value).'</td>';
                }
                $foot .= '</tr></tfoot>';
            }

            $sectionsHtml .= '<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody>'.$foot.'</table>';
            $sectionsHtml .= '</div>';
        }

        // When sections carry their own titles (e.g. Print Cash Payments, Page 1),
        // drop the generic report title from the shared meta block to avoid duplication.
        if ($hasNamedSections) {
            $metaHtml = '';
            foreach ($this->reportDetailMetaLines($meta) as $index => $line) {
                if ($index === 0 && trim((string) ($meta['title'] ?? '')) !== '' && $line === (string) $meta['title']) {
                    continue;
                }
                $metaHtml .= '<p>'.$escape($line).'</p>';
            }
        }

        $title = $escape($meta['title'] ?? 'Report');

        $footerHtml = $footerText !== ''
            ? '<div class="doc-footer">'.$escape($footerText).'</div>'
            : '';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$title.'</title>
<style>
'.$styles['base'].'
'.$styles['watermark'].'
tr.note-row td { background: #f8fafc; color: #334155; font-size: 0.92em; padding-top: 4px; padding-bottom: 6px; }
.print-section-break { page-break-before: always; break-before: page; }
h1.section-title { margin: 0 0 10px; font-size: 18px; font-weight: 700; color: #0f172a; }
'.$wrapCss.'
'.$compactCss.'
</style></head><body>
'.$watermarkHtml.'
'.$orgHeaderHtml.'
<div class="meta">'.$metaHtml.'</div>
'.$sectionsHtml.'
'.$footerHtml.'
</body></html>';
    }

    /**
     * Split export rows into print sections when `__section_title` markers are present.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{title: ?string, rows: list<array<string, mixed>>}>
     */
    protected function splitPrintSections(array $rows): array
    {
        $sections = [];
        $currentTitle = null;
        $currentRows = [];
        $sawMarker = false;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (array_key_exists('__section_title', $row)) {
                $sawMarker = true;
                if ($currentRows !== [] || $currentTitle !== null) {
                    $sections[] = ['title' => $currentTitle, 'rows' => $currentRows];
                }
                $title = trim((string) ($row['__section_title'] ?? ''));
                $currentTitle = $title !== '' ? $title : null;
                $currentRows = [];
                continue;
            }
            $currentRows[] = $row;
        }

        if ($currentRows !== [] || $currentTitle !== null || $sections === []) {
            $sections[] = ['title' => $currentTitle, 'rows' => $currentRows];
        }

        if (! $sawMarker && count($sections) === 1) {
            $sections[0]['title'] = null;
        }

        return $sections;
    }

    /**
     * @param  array{key?: string, label?: string, align?: string, print_as_row?: bool, printAsRow?: bool}  $column
     */
    protected function isPrintAsRowColumn(array $column): bool
    {
        return ! empty($column['print_as_row']) || ! empty($column['printAsRow']);
    }

    /**
     * @param  array{key?: string, label?: string, align?: string, wrap?: bool}  $column
     */
    protected function printCellClassAttr(array $column): string
    {
        $classes = [];
        if (($column['align'] ?? '') === 'right') {
            $classes[] = 'num';
        }
        if (! empty($column['wrap'])) {
            $classes[] = 'wrap';
        }

        return $classes === [] ? '' : ' class="'.implode(' ', $classes).'"';
    }

    /**
     * Landscape for wide tables (6+ cols), explicit meta, or long unbroken cell text.
     *
     * @param  array<string, mixed>  $meta
     * @param  list<array{key?: string, label?: string, align?: string}>  $tableColumns
     * @param  list<array<string, mixed>>  $rows
     */
    protected function resolvePrintOrientation(array $meta, array $tableColumns, array $rows): string
    {
        $explicit = strtolower(trim((string) ($meta['orientation'] ?? '')));
        if ($explicit === 'landscape' || $explicit === 'portrait') {
            return $explicit;
        }

        if (count($tableColumns) >= 6) {
            return 'landscape';
        }

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach ($tableColumns as $column) {
                if (($column['align'] ?? '') === 'right') {
                    continue;
                }
                $value = $this->cellValue($row, $column);
                if (strlen($value) >= 28 || preg_match('/[^\s,]{24,}/', $value) === 1) {
                    return 'landscape';
                }
            }
        }

        return 'portrait';
    }

    protected function sanitizeFilename(string $value): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $value) ?? 'report');

        return trim($slug, '-') ?: 'report';
    }
}
