<?php
/**
 * Downloads in several formats. A "table" is ['name' => ..., 'header' => [...], 'rows' => [[...], ...]].
 * XLSX is written by hand (a zip of a few XML files), since the image has no zip extension.
 */
declare(strict_types=1);

namespace Librarian;

final class Export
{
    public const FORMATS = [
        'csv' => ['CSV', 'text/csv'],
        'tsv' => ['TSV', 'text/tab-separated-values'],
        'xlsx' => ['Excel (.xlsx)', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'json' => ['JSON', 'application/json'],
        'md' => ['Markdown', 'text/markdown'],
        'html' => ['HTML', 'text/html'],
    ];

    /** Sends one or more tables as a download and stops. CSV, TSV and Markdown take the first table only. */
    public static function send(string $format, string $filename, array $tables): never
    {
        [, $type] = self::FORMATS[$format] ?? self::FORMATS['csv'];
        $body = match ($format) {
            'tsv' => self::delimited($tables[0], "\t"),
            'xlsx' => self::xlsx($tables),
            'json' => self::json($tables),
            'md' => self::markdown($tables[0]),
            'html' => self::html($tables),
            default => self::delimited($tables[0], ','),
        };
        $name = preg_replace('/[^\w.-]+/', '-', $filename) . '-' . date('Y-m-d') . '.' . $format;
        header('Content-Type: ' . $type . (str_starts_with($type, 'text/') || $format === 'json' ? '; charset=utf-8' : ''));
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: no-store');
        echo $body;
        exit;
    }

    /** Spreadsheet apps run cells starting with = + - @ as formulas; a leading ' keeps them text. */
    private static function safe(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) && !is_numeric($v) ? "'" . $v : $v;
    }

    private static function delimited(array $t, string $sep): string
    {
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM, so Excel reads UTF-8
        foreach (array_merge([$t['header']], $t['rows']) as $row) {
            $row = array_map(fn ($v) => self::safe((string) $v), $row);
            if ($sep === "\t") {
                fwrite($fh, implode("\t", array_map(fn ($v) => str_replace(["\t", "\r", "\n"], ' ', $v), $row)) . "\n");
            } else {
                fputcsv($fh, $row, ',', '"', '');
            }
        }
        rewind($fh);
        return stream_get_contents($fh);
    }

    private static function json(array $tables): string
    {
        $out = [];
        foreach ($tables as $t) {
            $out[$t['name']] = array_map(fn ($r) => array_combine($t['header'], array_pad(array_slice($r, 0, count($t['header'])), count($t['header']), '')), $t['rows']);
        }
        return json_encode(count($out) === 1 ? reset($out) : $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function markdown(array $t): string
    {
        $esc = fn ($v) => str_replace(['|', "\r", "\n"], ['\|', ' ', ' '], (string) $v);
        $out = '| ' . implode(' | ', array_map($esc, $t['header'])) . " |\n|" . str_repeat(' --- |', count($t['header'])) . "\n";
        foreach ($t['rows'] as $r) {
            $out .= '| ' . implode(' | ', array_map($esc, $r)) . " |\n";
        }
        return $out;
    }

    private static function html(array $tables): string
    {
        $out = '<!doctype html><meta charset="utf-8"><title>' . h($tables[0]['name']) . '</title><style>'
            . 'body{font:14px system-ui,sans-serif;margin:2rem}table{border-collapse:collapse;margin-bottom:2rem}'
            . 'th,td{border:1px solid #ccc;padding:4px 8px;text-align:left;vertical-align:top}th{background:#f3f3f3}</style>';
        foreach ($tables as $t) {
            $out .= '<h1>' . h($t['name']) . '</h1><table><thead><tr>' . implode('', array_map(fn ($c) => '<th>' . h((string) $c) . '</th>', $t['header']))
                . '</tr></thead><tbody>';
            foreach ($t['rows'] as $r) {
                $out .= '<tr>' . implode('', array_map(fn ($c) => '<td>' . nl2br(h((string) $c)) . '</td>', $r)) . '</tr>';
            }
            $out .= '</tbody></table>';
        }
        return $out;
    }

    /** One worksheet per table, bold header row, text as inline strings, plain numbers as numbers. */
    private static function xlsx(array $tables): string
    {
        $x = fn (string $v) => htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $colName = function (int $i): string {
            for ($s = ''; $i >= 0; $i = intdiv($i, 26) - 1) {
                $s = chr(65 + $i % 26) . $s;
            }
            return $s;
        };
        $files = [];
        $sheets = $rels = $types = '';
        $used = [];
        foreach (array_values($tables) as $n => $t) {
            $name = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $t['name'])) ?: 'Sheet', 0, 28);
            for ($base = $name, $k = 2; isset($used[mb_strtolower($name)]); $k++) {
                $name = $base . ' ' . $k;
            }
            $used[mb_strtolower($name)] = true;
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>';
            foreach (array_merge([$t['header']], $t['rows']) as $r => $row) {
                $xml .= '<row r="' . ($r + 1) . '">';
                foreach (array_values($row) as $c => $v) {
                    $v = (string) $v;
                    if ($v === '') {
                        continue;
                    }
                    $ref = $colName($c) . ($r + 1);
                    $style = $r === 0 ? ' s="1"' : '';
                    $xml .= $r > 0 && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $v)
                        ? '<c r="' . $ref . '"' . $style . '><v>' . $v . '</v></c>'
                        : '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
                }
                $xml .= '</row>';
            }
            $files['xl/worksheets/sheet' . ($n + 1) . '.xml'] = $xml . '</sheetData></worksheet>';
            $sheets .= '<sheet name="' . $x($name) . '" sheetId="' . ($n + 1) . '" r:id="rId' . ($n + 1) . '"/>';
            $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($n + 1) . '.xml"/>';
            $types .= '<Override PartName="/xl/worksheets/sheet' . ($n + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $count = count($tables);
        $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>';
        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>';
        $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels . '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        $files['xl/styles.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>';
        return self::zip($files);
    }

    /** A plain zip (deflated when zlib is there, stored otherwise). */
    private static function zip(array $files): string
    {
        $out = $central = '';
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $deflated = function_exists('gzdeflate') ? gzdeflate($data, 6) : false;
            [$method, $body] = $deflated !== false ? [8, $deflated] : [0, $data];
            $head = pack('vvvvvVVVvv', 20, 0x0800, $method, 0, 0x21, $crc, strlen($body), strlen($data), strlen($name), 0);
            $central .= pack('V', 0x02014b50) . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, strlen($out)) . $name;
            $out .= pack('V', 0x04034b50) . $head . $name . $body;
        }
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }
}
