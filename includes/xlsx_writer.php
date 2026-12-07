<?php
/**
 * Small dependency-free XLSX writer.
 *
 * Produces a real Office Open XML workbook (one workbook, multiple sheets,
 * inline strings, basic styling, merged cells, frozen panes and auto-filters).
 * It uses ZipArchive when available and falls back to PharData (which ships
 * with PHP) so the portal can generate .xlsx files even when ext/zip is off.
 */
declare(strict_types=1);

final class CatucXlsxWriter
{
    /** @var array<int,array{name:string,cells:array<int,array<int,array{v:mixed,s:int,t:string}>>,merges:array<int,string>,widths:array<int,float>,heights:array<int,float>,freezeRows:int,freezeCols:int,autoFilter:?string,landscape:bool}> */
    private array $sheets = [];
    private array $fonts = [];
    private array $fills = [];
    private array $borders = [];
    private array $xfs = [];
    private array $numFmts = [];
    private array $styleIndex = [];
    private array $usedSheetNames = [];

    public function __construct()
    {
        // Default font (index 0)
        $this->fonts[] = '<font><sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/><family val="2"/></font>';
        // Excel requires fills 0 and 1 to exist.
        $this->fills[] = '<fill><patternFill patternType="none"/></fill>';
        $this->fills[] = '<fill><patternFill patternType="gray125"/></fill>';
        $this->borders[] = '<border><left/><right/><top/><bottom/><diagonal/></border>';
        $this->xfs[] = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>';
    }

    public static function colLetter(int $col): string
    {
        $letters = '';
        while ($col > 0) {
            $mod = ($col - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $col = intdiv($col - 1, 26);
        }
        return $letters !== '' ? $letters : 'A';
    }

    public function addSheet(string $name): int
    {
        $name = $this->uniqueSheetName($name);
        $this->sheets[] = [
            'name' => $name,
            'cells' => [],
            'merges' => [],
            'widths' => [],
            'heights' => [],
            'freezeRows' => 0,
            'freezeCols' => 0,
            'autoFilter' => null,
            'landscape' => false,
        ];
        return count($this->sheets) - 1;
    }

    public function setCell(int $sheet, string $ref, mixed $value, array $style = []): void
    {
        $this->assertSheet($sheet);
        if (!preg_match('/^([A-Z]+)(\d+)$/', strtoupper($ref), $m)) {
            throw new InvalidArgumentException("Invalid cell reference: $ref");
        }
        $col = $this->colNumber($m[1]);
        $row = (int)$m[2];
        $styleId = $this->styleId($style);

        if ($value === null) {
            $type = 's';
            $value = '';
        } elseif (is_bool($value)) {
            $type = 'b';
            $value = $value ? 1 : 0;
        } elseif (is_int($value) || is_float($value)) {
            $type = 'n';
        } else {
            $type = 's';
            $value = (string)$value;
        }

        $this->sheets[$sheet]['cells'][$row][$col] = ['v' => $value, 's' => $styleId, 't' => $type];
    }

    public function setRow(int $sheet, int $row, array $cells, array $defaultStyle = []): void
    {
        $col = 1;
        foreach ($cells as $cell) {
            if (is_array($cell) && array_key_exists('value', $cell)) {
                $value = $cell['value'];
                $style = $cell['style'] ?? $defaultStyle;
            } else {
                $value = $cell;
                $style = $defaultStyle;
            }
            $this->setCell($sheet, self::colLetter($col) . $row, $value, $style);
            $col++;
        }
    }

    public function merge(int $sheet, string $range): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['merges'][] = strtoupper($range);
    }

    public function setColWidth(int $sheet, int $col, float $width): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['widths'][$col] = $width;
    }

    public function setColWidths(int $sheet, array $widths): void
    {
        foreach ($widths as $col => $width) {
            $this->setColWidth($sheet, (int)$col, (float)$width);
        }
    }

    public function setRowHeight(int $sheet, int $row, float $height): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['heights'][$row] = $height;
    }

    public function freezePanes(int $sheet, int $rows, int $cols = 0): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['freezeRows'] = max(0, $rows);
        $this->sheets[$sheet]['freezeCols'] = max(0, $cols);
    }

    public function autoFilter(int $sheet, string $range): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['autoFilter'] = strtoupper($range);
    }

    public function landscape(int $sheet): void
    {
        $this->assertSheet($sheet);
        $this->sheets[$sheet]['landscape'] = true;
    }

    public function save(string $path): void
    {
        $files = $this->buildPackage();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create directory: $dir");
        }

        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create the XLSX archive.');
            }
            foreach ($files as $name => $data) {
                $zip->addFromString($name, $data);
            }
            $zip->close();
            return;
        }

        // Fallback: PharData can create ZIP archives without ext/zip.
        $tmp = $path . '.zip';
        @unlink($tmp);
        $phar = new PharData($tmp, 0, null, Phar::ZIP);
        foreach ($files as $name => $data) {
            $phar->addFromString($name, $data);
        }
        unset($phar);
        if (!@rename($tmp, $path)) {
            if (!@copy($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('Unable to write the XLSX file.');
            }
            @unlink($tmp);
        }
    }

    public function toString(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'catuc_xlsx_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create a temporary file.');
        }
        $file = $tmp . '.xlsx';
        @unlink($tmp);
        try {
            $this->save($file);
            $data = file_get_contents($file);
            if ($data === false) {
                throw new RuntimeException('Unable to read the generated XLSX file.');
            }
            return $data;
        } finally {
            @unlink($file);
        }
    }

    public function sheetCount(): int
    {
        return count($this->sheets);
    }

    private function assertSheet(int $sheet): void
    {
        if (!isset($this->sheets[$sheet])) {
            throw new OutOfBoundsException("Unknown sheet index: $sheet");
        }
    }

    private function colNumber(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n;
    }

    private function uniqueSheetName(string $name): string
    {
        $name = preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $name) ?? 'Sheet';
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? 'Sheet');
        if ($name === '') {
            $name = 'Sheet';
        }
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 31, 'UTF-8');
        } else {
            $name = substr($name, 0, 31);
        }
        $base = $name;
        $i = 2;
        while (isset($this->usedSheetNames[strtolower($name)])) {
            $suffix = ' (' . $i . ')';
            $name = function_exists('mb_substr')
                ? mb_substr($base, 0, 31 - strlen($suffix), 'UTF-8') . $suffix
                : substr($base, 0, 31 - strlen($suffix)) . $suffix;
            $i++;
        }
        $this->usedSheetNames[strtolower($name)] = true;
        return $name;
    }

    private function styleId(array $style): int
    {
        $style = $this->normalizeStyle($style);
        if ($style === []) {
            return 0;
        }
        $key = json_encode($style);
        if (isset($this->styleIndex[$key])) {
            return $this->styleIndex[$key];
        }

        $fontId = 0;
        if (isset($style['bold']) || isset($style['italic']) || isset($style['underline']) || isset($style['size']) || isset($style['color']) || isset($style['name'])) {
            $font = '<font>';
            if (!empty($style['bold'])) $font .= '<b/>';
            if (!empty($style['italic'])) $font .= '<i/>';
            if (!empty($style['underline'])) $font .= '<u/>';
            $font .= '<sz val="' . ($style['size'] ?? 11) . '"/>';
            $font .= '<color rgb="' . ($style['color'] ?? 'FF1F2937') . '"/>';
            $font .= '<name val="' . $this->xml($style['name'] ?? 'Calibri') . '"/><family val="2"/>';
            $font .= '</font>';
            $fKey = 'f:' . $font;
            if (!isset($this->styleIndex[$fKey])) {
                $this->fonts[] = $font;
                $this->styleIndex[$fKey] = count($this->fonts) - 1;
            }
            $fontId = $this->styleIndex[$fKey];
        }

        $fillId = 0;
        if (!empty($style['fill'])) {
            $fill = '<fill><patternFill patternType="solid"><fgColor rgb="' . $style['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>';
            $fKey = 'fl:' . $fill;
            if (!isset($this->styleIndex[$fKey])) {
                $this->fills[] = $fill;
                $this->styleIndex[$fKey] = count($this->fills) - 1;
            }
            $fillId = $this->styleIndex[$fKey];
        }

        $borderId = 0;
        if (!empty($style['border'])) {
            $borderColor = $style['border_color'] ?? 'FFCBD5E1';
            $border = '<border><left style="thin"><color rgb="' . $borderColor . '"/></left>'
                . '<right style="thin"><color rgb="' . $borderColor . '"/></right>'
                . '<top style="thin"><color rgb="' . $borderColor . '"/></top>'
                . '<bottom style="thin"><color rgb="' . $borderColor . '"/></bottom><diagonal/></border>';
            $fKey = 'b:' . $border;
            if (!isset($this->styleIndex[$fKey])) {
                $this->borders[] = $border;
                $this->styleIndex[$fKey] = count($this->borders) - 1;
            }
            $borderId = $this->styleIndex[$fKey];
        }

        $numFmtId = 0;
        if (!empty($style['numFmt'])) {
            $fmt = (string)$style['numFmt'];
            $builtIn = ['0' => 1, '0.00' => 2, '#,##0' => 3];
            if (isset($builtIn[$fmt])) {
                $numFmtId = $builtIn[$fmt];
            } else {
                $fKey = 'n:' . $fmt;
                if (!isset($this->styleIndex[$fKey])) {
                    $id = 164 + count($this->numFmts);
                    $this->numFmts[$id] = '<numFmt numFmtId="' . $id . '" formatCode="' . $this->xml($fmt) . '"/>';
                    $this->styleIndex[$fKey] = $id;
                }
                $numFmtId = $this->styleIndex[$fKey];
            }
        }

        $xf = '<xf numFmtId="' . $numFmtId . '" fontId="' . $fontId . '" fillId="' . $fillId . '" borderId="' . $borderId . '" xfId="0"';
        if ($fontId > 0) $xf .= ' applyFont="1"';
        if ($fillId > 0) $xf .= ' applyFill="1"';
        if ($borderId > 0) $xf .= ' applyBorder="1"';
        if ($numFmtId > 0) $xf .= ' applyNumberFormat="1"';

        $align = [];
        if (!empty($style['align'])) $align[] = 'horizontal="' . $this->xml($style['align']) . '"';
        if (!empty($style['valign'])) $align[] = 'vertical="' . $this->xml($style['valign']) . '"';
        if (!empty($style['wrap'])) $align[] = 'wrapText="1"';
        if (!empty($style['rotation'])) $align[] = 'textRotation="' . (int)$style['rotation'] . '"';
        if ($align) {
            $xf .= ' applyAlignment="1"><alignment ' . implode(' ', $align) . '/></xf>';
        } else {
            $xf .= '/>';
        }

        $this->xfs[] = $xf;
        $id = count($this->xfs) - 1;
        $this->styleIndex[$key] = $id;
        return $id;
    }

    private function normalizeStyle(array $style): array
    {
        $out = [];
        if (!empty($style['bold'])) $out['bold'] = true;
        if (!empty($style['italic'])) $out['italic'] = true;
        if (!empty($style['underline'])) $out['underline'] = true;
        if (isset($style['size'])) $out['size'] = (float)$style['size'];
        if (!empty($style['color'])) $out['color'] = $this->argb($style['color']);
        if (!empty($style['name'])) $out['name'] = (string)$style['name'];
        if (!empty($style['fill'])) $out['fill'] = $this->argb($style['fill']);
        if (!empty($style['border'])) {
            $out['border'] = true;
            if (!empty($style['border_color'])) $out['border_color'] = $this->argb($style['border_color']);
        }
        if (!empty($style['align'])) $out['align'] = (string)$style['align'];
        if (!empty($style['valign'])) $out['valign'] = (string)$style['valign'];
        if (!empty($style['wrap'])) $out['wrap'] = true;
        if (!empty($style['rotation'])) $out['rotation'] = (int)$style['rotation'];
        if (!empty($style['numFmt'])) $out['numFmt'] = (string)$style['numFmt'];
        return $out;
    }

    private function argb(string $color): string
    {
        $color = strtoupper(ltrim($color, '#'));
        if (strlen($color) === 6) {
            return 'FF' . $color;
        }
        if (strlen($color) === 8) {
            return $color;
        }
        return 'FF1F2937';
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function buildPackage(): array
    {
        if (!$this->sheets) {
            throw new RuntimeException('A workbook needs at least one worksheet.');
        }

        $files = [];
        $sheetOverrides = '';
        $sheetTags = '';
        $sheetRels = '';
        for ($i = 0; $i < count($this->sheets); $i++) {
            $n = $i + 1;
            $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetTags .= '<sheet name="' . $this->xml($this->sheets[$i]['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $sheetRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $files['xl/worksheets/sheet' . $n . '.xml'] = $this->sheetXml($i);
        }
        $stylesRelId = count($this->sheets) + 1;
        $sheetRels .= '<Relationship Id="rId' . $stylesRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . $sheetOverrides
            . '</Types>';

        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<fileVersion appName="xl" lastEdited="7" lowestEdited="7" rupBuild="23426"/>'
            . '<workbookPr defaultThemeVersion="164011"/>'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="15000"/></bookViews>'
            . '<sheets>' . $sheetTags . '</sheets>'
            . '<calcPr calcId="191029"/>'
            . '</workbook>';

        $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $sheetRels
            . '</Relationships>';

        $files['xl/styles.xml'] = $this->stylesXml();

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $files['docProps/core.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
            . 'xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:creator>CATUC Portal</dc:creator><cp:lastModifiedBy>CATUC Portal</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';

        $files['docProps/app.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" '
            . 'xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>CATUC Portal</Application><DocSecurity>0</DocSecurity><ScaleCrop>false</ScaleCrop>'
            . '<Company>Catholic University of Cameroon (CATUC)</Company><LinksUpToDate>false</LinksUpToDate>'
            . '<SharedDoc>false</SharedDoc><HyperlinksChanged>false</HyperlinksChanged><AppVersion>16.0300</AppVersion>'
            . '</Properties>';

        return $files;
    }

    private function sheetXml(int $idx): string
    {
        $sheet = $this->sheets[$idx];
        $maxRow = 1;
        $maxCol = 1;
        foreach ($sheet['cells'] as $row => $cols) {
            if ($row > $maxRow) $maxRow = $row;
            foreach ($cols as $col => $cell) {
                if ($col > $maxCol) $maxCol = $col;
            }
        }

        $colsXml = '';
        if ($sheet['widths']) {
            ksort($sheet['widths']);
            $colsXml = '<cols>';
            foreach ($sheet['widths'] as $col => $width) {
                $colsXml .= '<col min="' . $col . '" max="' . $col . '" width="' . $width . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $rowsXml = '';
        if ($sheet['cells']) {
            ksort($sheet['cells']);
            foreach ($sheet['cells'] as $row => $cols) {
                ksort($cols);
                $attrs = ' r="' . $row . '"';
                if (isset($sheet['heights'][$row])) {
                    $attrs .= ' ht="' . $sheet['heights'][$row] . '" customHeight="1"';
                }
                $rowsXml .= '<row' . $attrs . '>';
                foreach ($cols as $col => $cell) {
                    $ref = self::colLetter($col) . $row;
                    $s = $cell['s'] > 0 ? ' s="' . $cell['s'] . '"' : '';
                    if ($cell['t'] === 'n') {
                        $rowsXml .= '<c r="' . $ref . '"' . $s . '><v>' . $this->number($cell['v']) . '</v></c>';
                    } elseif ($cell['t'] === 'b') {
                        $rowsXml .= '<c r="' . $ref . '"' . $s . ' t="b"><v>' . (int)$cell['v'] . '</v></c>';
                    } elseif ($cell['v'] === '') {
                        $rowsXml .= '<c r="' . $ref . '"' . $s . '/>';
                    } else {
                        $rowsXml .= '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">'
                            . $this->xml((string)$cell['v']) . '</t></is></c>';
                    }
                }
                $rowsXml .= '</row>';
            }
        }

        $views = '<sheetViews><sheetView workbookViewId="0"' . ($idx === 0 ? ' tabSelected="1"' : '') . '>';
        if ($sheet['freezeRows'] > 0 || $sheet['freezeCols'] > 0) {
            $topLeft = self::colLetter($sheet['freezeCols'] + 1) . ($sheet['freezeRows'] + 1);
            $paneAttrs = ' topLeftCell="' . $topLeft . '" activePane="bottomRight" state="frozen"';
            if ($sheet['freezeCols'] > 0) $paneAttrs = ' xSplit="' . $sheet['freezeCols'] . '"' . $paneAttrs;
            if ($sheet['freezeRows'] > 0) $paneAttrs = ' ySplit="' . $sheet['freezeRows'] . '"' . $paneAttrs;
            $views .= '<pane' . $paneAttrs . '/><selection pane="bottomRight" activeCell="' . $topLeft . '" sqref="' . $topLeft . '"/>';
        }
        $views .= '</sheetView></sheetViews>';

        $mergesXml = '';
        if ($sheet['merges']) {
            $mergesXml = '<mergeCells count="' . count($sheet['merges']) . '">';
            foreach ($sheet['merges'] as $range) {
                $mergesXml .= '<mergeCell ref="' . $range . '"/>';
            }
            $mergesXml .= '</mergeCells>';
        }

        $filterXml = $sheet['autoFilter'] ? '<autoFilter ref="' . $sheet['autoFilter'] . '"/>' : '';
        $pageSetup = $sheet['landscape']
            ? '<printOptions horizontalCentered="1"/>'
              . '<pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/>'
              . '<pageSetup orientation="landscape" paperSize="9" fitToWidth="1" fitToHeight="0"/>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="A1:' . self::colLetter($maxCol) . $maxRow . '"/>'
            . $views
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . $filterXml
            . $mergesXml
            . $pageSetup
            . '</worksheet>';
    }

    private function number(mixed $value): string
    {
        if (is_float($value)) {
            $out = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
            return $out === '' || $out === '-' ? '0' : $out;
        }
        return (string)$value;
    }

    private function stylesXml(): string
    {
        $numFmts = '';
        if ($this->numFmts) {
            ksort($this->numFmts);
            $numFmts = '<numFmts count="' . count($this->numFmts) . '">' . implode('', $this->numFmts) . '</numFmts>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $numFmts
            . '<fonts count="' . count($this->fonts) . '">' . implode('', $this->fonts) . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . implode('', $this->fills) . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . implode('', $this->borders) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . implode('', $this->xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/>'
            . '<tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/>'
            . '</styleSheet>';
    }
}
