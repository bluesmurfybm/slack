<?php
/**
 * SiteQuote 견적서 xlsx — 사내 견적서 스킬(bluesoft-quote)의 builder/build_quote.py 를 PHP 로 옮긴 것.
 *
 * 발행에 파이썬·openpyxl 이 필요 없게 하려고 옮겼다. 양식은 build_quote.py 와 칸 하나하나 같게 만든다
 * (값 · 수식 · 글꼴 · 채우기 · 테두리 · 정렬 · 숫자 서식 · 병합 · 열 너비 · 행 높이 · 인쇄 설정 · 직인 그림).
 * SiteQuote 가 쓰는 갈래만 옮겼다 — 공급자 표가 있는 '견적서'(합본) · '견적상세내역' · '원가산출_공공'.
 * 스킬에서 양식을 바꾸면 builder/build_quote.py 를 새로 복사하고 이 파일도 같이 고친다(함수 이름을 파이썬과 맞춰 두었다).
 *
 * 쓰기는 ZipArchive 로 xlsx 부품을 직접 만든다 — sitehub 의 내역서(hwpx) · 청구서(xlsx)와 같은 방식.
 */

const BQX_NUM = '_-* #,##0_-;\-* #,##0_-;_-* \-_-;_-@';
const BQX_HDR_FILL = 'FFDAEEF3';
const BQX_NOTE_FILL = 'FFF2F2F2';
const BQX_BAR_FILL = 'FFBFBFBF';
const BQX_SUB_FILL = 'FFF2F2F2';
const BQX_THIN = ['thin', 'FF000000'];
const BQX_HAIR = ['hair', 'FF808080'];

const BQX_COLW = [[1, 1, 0.855], [2, 6, 2.285], [7, 7, 3.570], [8, 16, 2.285], [17, 17, 8.140],
                  [18, 18, 2.285], [19, 19, 2.711], [20, 20, 0.711], [21, 21, 2.285], [22, 22, 1.141],
                  [23, 23, 1.711], [24, 26, 2.000], [27, 28, 2.285], [29, 32, 1.855], [33, 37, 2.285],
                  [38, 38, 3.426], [39, 40, 14.426]];
const BQX_CAP_ITEM = 71;
const BQX_SUP_TOP = 7;
const BQX_SUP_H = 23.0;
const BQX_HEAD_ROW = 14;
const BQX_SUPPLIER = [
  'biz_no' => '317-81-06202',
  'name' => '(주)블루소프트',
  'ceo' => '김호영',
  'address' => "충북 청주시 청원구 상당로 314\n(내덕동, 청주첨단문화산업단지 344호)",
  'biz_type' => '서비스업 / 소프트웨어 개발',
  'contact' => 'T 043-219-1777    F 043-219-1258    E blue@bluesoft.co.kr',
];
const BQX_TERMS = "  ■ 이 견적서는 작성일로부터 30일간 유효합니다.\n\n"
                . "  ■ 이 견적서는 계약서를 별도로 작성하지 않는 한 계약서와 동일한 \n"
                . "      효력을 지닙니다(단, 서명 날인이 없는 것은 무효로 합니다).\n\n"
                . "  ■ 내용 변경으로 인한 가격상승은 제작의뢰시에 추가로 부담합니다.\n\n"
                . "  ■ 기타 자세한 문의는 blue@bluesoft.co.kr로 문의바랍니다.";

/* ── 서식 조각 (파이썬의 F · A · box) ─────────────────────────────────────────────── */

final class BqxStyle {
  public static string $font = 'Pretendard Medium';
  public static function F(float $sz = 10, bool $b = false, string $color = 'FF000000'): array {
    return ['name' => self::$font, 'sz' => $sz, 'b' => $b, 'color' => $color];
  }
  public static function A(string $h = 'left', string $v = 'center', bool $wrap = false): array {
    return ['h' => $h, 'v' => $v, 'wrap' => $wrap];
  }
  public static function box(?array $l = null, ?array $r = null, ?array $t = null, ?array $b = null): array {
    return ['l' => $l, 'r' => $r, 't' => $t, 'b' => $b];
  }
}

/* ── 시트 한 장 — openpyxl 의 Worksheet 가 하는 만큼만 ───────────────────────────── */

final class BqxSheet {
  public string $title;
  /** @var array<int, array<int, array>> [행][열] => ['v' => 값, 'font' =>, 'fill' =>, 'border' =>, 'align' =>, 'fmt' =>] */
  public array $cells = [];
  public array $merges = [];        // ['B5:G6', …]
  public array $colW = [];          // 열 번호 => 너비
  public array $colHidden = [];     // 열 번호 => true
  public array $rowH = [];          // 행 번호 => 높이(pt)
  public array $images = [];        // ['path', col0, colOffPx, row0, rowOffPx, wPx, hPx]
  public array $page = ['orientation' => null, 'paperSize' => null, 'fitToWidth' => null, 'fitToHeight' => null, 'fitToPage' => false,
                        'hCentered' => false, 'margins' => [0.75, 0.75, 1.0, 1.0, 0.5, 0.5], 'printArea' => null];

  public function __construct(string $title) { $this->title = $title; }

  public static function colNum(string $letters): int {
    $n = 0;
    foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n;
  }
  public static function colLetter(int $n): string {
    $s = '';
    while ($n > 0) { $m = ($n - 1) % 26; $s = chr(65 + $m) . $s; $n = intdiv($n - 1, 26); }
    return $s;
  }
  /** 'AC14' → [14, 29] */
  public static function ref(string $ref): array {
    if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) throw new Exception("잘못된 셀 주소: {$ref}");
    return [(int)$m[2], self::colNum($m[1])];
  }

  public function &cell(int $r, int $c): array {
    if (!isset($this->cells[$r][$c])) $this->cells[$r][$c] = ['v' => null, 'font' => null, 'fill' => null, 'border' => null, 'align' => null, 'fmt' => null];
    return $this->cells[$r][$c];
  }
  public function has(int $r, int $c): bool { return isset($this->cells[$r][$c]); }

  /** openpyxl 의 Border += — 다른 쪽의 '선이 있는' 변만 덮는다 */
  private static function addBorder(?array $base, array $over): array {
    $b = $base ?? ['l' => null, 'r' => null, 't' => null, 'b' => null];
    foreach ($over as $k => $side) if ($side !== null) $b[$k] = $side;
    return $b;
  }

  /**
   * 병합 — openpyxl 의 merge_cells 와 같은 순서:
   *  ① 왼쪽 위 칸이 오른쪽 아래 칸의 오른쪽·아래 선을 받는다 ② 나머지 칸은 새 빈 칸이 된다(서식이 지워진다)
   *  ③ 가장자리 칸이 왼쪽 위 칸의 해당 변 선을 받는다
   */
  public function merge(string $range): void {
    [$a, $b] = explode(':', $range);
    [$r1, $c1] = self::ref($a); [$r2, $c2] = self::ref($b);
    $this->merges[] = $range;
    $start = &$this->cell($r1, $c1);
    if ($this->has($r2, $c2) && ($r2 !== $r1 || $c2 !== $c1)) {
      $end = $this->cells[$r2][$c2]['border'] ?? null;
      if ($end) $start['border'] = self::addBorder($start['border'], ['r' => $end['r'], 'b' => $end['b']]);
    }
    for ($r = $r1; $r <= $r2; $r++) for ($c = $c1; $c <= $c2; $c++) {
      if ($r === $r1 && $c === $c1) continue;
      $this->cells[$r][$c] = ['v' => null, 'font' => null, 'fill' => null, 'border' => null, 'align' => null, 'fmt' => null];
    }
    $sb = $start['border'];
    unset($start);
    if (!$sb) return;
    $edges = ['t' => [[$r1, $r1], [$c1, $c2]], 'l' => [[$r1, $r2], [$c1, $c1]], 'r' => [[$r1, $r2], [$c2, $c2]], 'b' => [[$r2, $r2], [$c1, $c2]]];
    foreach (['t', 'l', 'r', 'b'] as $side) {
      if (empty($sb[$side])) continue;
      [[$ra, $rb], [$ca, $cb]] = $edges[$side];
      for ($r = $ra; $r <= $rb; $r++) for ($c = $ca; $c <= $cb; $c++) {
        $cell = &$this->cell($r, $c);
        $cell['border'] = self::addBorder($cell['border'], [$side => $sb[$side]]);
        unset($cell);
      }
    }
  }

  /** 파이썬 put(): 병합 범위나 한 칸에 값과 서식. 글꼴·정렬·숫자 서식은 첫 칸에, 채우기·테두리는 범위의 모든 칸에 */
  public function put(string $ref, $value = null, ?array $font = null, ?array $align = null, ?string $fill = null, ?array $border = null, ?string $fmt = null): void {
    if (str_contains($ref, ':')) {
      $this->merge($ref);
      [$a, $b] = explode(':', $ref);
      [$r1, $c1] = self::ref($a); [$r2, $c2] = self::ref($b);
    } else {
      [$r1, $c1] = self::ref($ref); [$r2, $c2] = [$r1, $c1];
    }
    $first = &$this->cell($r1, $c1);
    if ($value !== null) $first['v'] = $value;
    if ($font) $first['font'] = $font;
    if ($align) $first['align'] = $align;
    if ($fmt) $first['fmt'] = $fmt;
    unset($first);
    if ($fill === null && $border === null) return;
    for ($r = $r1; $r <= $r2; $r++) for ($c = $c1; $c <= $c2; $c++) {
      $cell = &$this->cell($r, $c);
      if ($fill) $cell['fill'] = $fill;
      if ($border) $cell['border'] = $border;
      unset($cell);
    }
  }

  /** ws.cell(row, column, value=…) 와 각 속성 지정을 한 번에 */
  public function set(int $r, int $c, array $attrs): void {
    $cell = &$this->cell($r, $c);
    foreach ($attrs as $k => $v) $cell[$k] = $v;
  }
}

/* ── 워크북 쓰기 ─────────────────────────────────────────────────────────────────── */

final class BqxBook {
  /** @var BqxSheet[] */
  public array $sheets = [];
  public array $props = ['creator' => '', 'title' => '', 'company' => ''];
  private array $fonts = [], $fills = [], $borders = [], $numFmts = [], $xfs = [], $sst = [], $sstIndex = [];

  public function add(string $title): BqxSheet { return $this->sheets[] = new BqxSheet($title); }

  private static function x(string $s): string {
    // XML 1.0 에서 못 쓰는 제어 문자는 뺀다 (탭·줄바꿈은 둔다)
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s), ENT_QUOTES | ENT_XML1, 'UTF-8');
  }
  private static function num($v): string {
    if (is_int($v)) return (string)$v;
    $f = (float)$v;
    if (floor($f) == $f && abs($f) < 1e15) return (string)(int)$f;
    return rtrim(rtrim(sprintf('%.15F', $f), '0'), '.') === '' ? '0' : json_encode($f);
  }
  private function idx(array &$pool, string $key): int {
    if (!isset($pool[$key])) $pool[$key] = count($pool);
    return $pool[$key];
  }

  private function fontXml(?array $f): string {
    if (!$f) return '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>';
    return '<font>' . ($f['b'] ? '<b val="1"/>' : '') . '<sz val="' . self::num($f['sz']) . '"/><color rgb="' . $f['color'] . '"/><name val="' . self::x($f['name']) . '"/></font>';
  }
  private function fillXml(?string $rgb): string {
    return $rgb ? '<fill><patternFill patternType="solid"><fgColor rgb="' . $rgb . '"/><bgColor rgb="' . $rgb . '"/></patternFill></fill>' : '<fill><patternFill/></fill>';
  }
  private function borderXml(?array $b): string {
    $side = function (string $tag, ?array $s) {
      return $s ? "<{$tag} style=\"{$s[0]}\"><color rgb=\"{$s[1]}\"/></{$tag}>" : "<{$tag}/>";
    };
    $b = $b ?? ['l' => null, 'r' => null, 't' => null, 'b' => null];
    return '<border>' . $side('left', $b['l']) . $side('right', $b['r']) . $side('top', $b['t']) . $side('bottom', $b['b']) . '<diagonal/></border>';
  }
  private const BUILTIN_FMT = ['General' => 0, '0' => 1, '0.00' => 2, '#,##0' => 3, '#,##0.00' => 4, '0%' => 9, '0.00%' => 10, '@' => 49];

  private function xf(array $cell): int {
    $font = $this->idx($this->fonts, $this->fontXml($cell['font']));
    $fill = $this->idx($this->fills, $this->fillXml($cell['fill']));
    $border = $this->idx($this->borders, $this->borderXml($cell['border']));
    $fmt = $cell['fmt'] ?? 'General';
    $fmtId = self::BUILTIN_FMT[$fmt] ?? (164 + $this->idx($this->numFmts, $fmt));
    $al = $cell['align'];
    $alXml = $al ? '<alignment horizontal="' . $al['h'] . '" vertical="' . $al['v'] . '"' . ($al['wrap'] ? ' wrapText="1"' : '') . '/>' : '';
    $key = "<xf numFmtId=\"{$fmtId}\" fontId=\"{$font}\" fillId=\"{$fill}\" borderId=\"{$border}\" xfId=\"0\""
         . ($fmtId ? ' applyNumberFormat="1"' : '') . ($font ? ' applyFont="1"' : '') . ($fill > 1 ? ' applyFill="1"' : '') . ($border ? ' applyBorder="1"' : '')
         . ($alXml ? ' applyAlignment="1">' . $alXml . '</xf>' : '/>');
    return $this->idx($this->xfs, $key);
  }

  /** 문자열 · 서식 있는 글(rich) → 공유 문자열 번호 */
  private function sst($v): int {
    if (is_array($v)) {   // ['rich' => [[text, bold, sz, font], …]]
      $xml = '';
      foreach ($v['rich'] as [$t, $b, $sz, $fn]) {
        $xml .= '<r><rPr><rFont val="' . self::x($fn) . '"/>' . ($b ? '<b val="1"/>' : '<b val="0"/>') . '<sz val="' . self::num($sz) . '"/></rPr><t xml:space="preserve">' . self::x($t) . '</t></r>';
      }
    } else {
      $s = (string)$v;
      $xml = '<t' . (preg_match('/^\s|\s$|\n/u', $s) ? ' xml:space="preserve"' : '') . '>' . self::x($s) . '</t>';
    }
    if (!isset($this->sstIndex[$xml])) { $this->sstIndex[$xml] = count($this->sst); $this->sst[] = $xml; }
    return $this->sstIndex[$xml];
  }

  private function sheetXml(BqxSheet $ws, int $i, bool $hasDrawing): string {
    ksort($ws->cells);
    $maxR = 1; $maxC = 1;
    foreach ($ws->cells as $r => $row) { $maxR = max($maxR, $r); $maxC = max($maxC, $row ? max(array_keys($row)) : 1); }
    foreach (array_keys($ws->rowH) as $r) $maxR = max($maxR, $r);
    $p = $ws->page;
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
       . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
       . '<sheetPr><outlinePr summaryBelow="1" summaryRight="1"/>' . ($p['fitToPage'] ? '<pageSetUpPr fitToPage="1"/>' : '<pageSetUpPr/>') . '</sheetPr>'
       . '<dimension ref="A1:' . BqxSheet::colLetter($maxC) . $maxR . '"/>'
       . '<sheetViews><sheetView showGridLines="0"' . ($i === 0 ? ' tabSelected="1"' : '') . ' workbookViewId="0"><selection activeCell="A1" sqref="A1"/></sheetView></sheetViews>'
       . '<sheetFormatPr baseColWidth="8" defaultRowHeight="15"/>';
    if ($ws->colW || $ws->colHidden) {
      $cols = array_unique(array_merge(array_keys($ws->colW), array_keys($ws->colHidden)));
      sort($cols);
      $x .= '<cols>';
      foreach ($cols as $c) {
        $w = $ws->colW[$c] ?? null;
        $x .= '<col min="' . $c . '" max="' . $c . '"' . ($w !== null ? ' width="' . self::num($w) . '" customWidth="1"' : '') . (!empty($ws->colHidden[$c]) ? ' hidden="1"' : '') . '/>';
      }
      $x .= '</cols>';
    }
    $x .= '<sheetData>';
    $rows = array_unique(array_merge(array_keys($ws->cells), array_keys($ws->rowH)));
    sort($rows);
    foreach ($rows as $r) {
      $x .= '<row r="' . $r . '"' . (isset($ws->rowH[$r]) ? ' ht="' . self::num($ws->rowH[$r]) . '" customHeight="1"' : '') . '>';
      $row = $ws->cells[$r] ?? [];
      ksort($row);
      foreach ($row as $c => $cell) {
        $ref = BqxSheet::colLetter($c) . $r;
        $s = $this->xf($cell);
        $v = $cell['v'];
        $sAttr = $s ? ' s="' . $s . '"' : '';
        if ($v === null || $v === '') { $x .= "<c r=\"{$ref}\"{$sAttr}/>"; continue; }   // 빈 글자는 openpyxl 처럼 값 없이
        if (is_string($v) && str_starts_with($v, '=')) { $x .= "<c r=\"{$ref}\"{$sAttr}><f>" . self::x(substr($v, 1)) . '</f><v></v></c>'; continue; }
        if (is_int($v) || is_float($v)) { $x .= "<c r=\"{$ref}\"{$sAttr} t=\"n\"><v>" . self::num($v) . '</v></c>'; continue; }
        $x .= "<c r=\"{$ref}\"{$sAttr} t=\"s\"><v>" . $this->sst($v) . '</v></c>';
      }
      $x .= '</row>';
    }
    $x .= '</sheetData>';
    if ($ws->merges) {
      $x .= '<mergeCells count="' . count($ws->merges) . '">';
      foreach ($ws->merges as $m) $x .= '<mergeCell ref="' . $m . '"/>';
      $x .= '</mergeCells>';
    }
    if ($p['hCentered']) $x .= '<printOptions horizontalCentered="1"/>';
    [$ml, $mr, $mt, $mb, $mh, $mf] = $p['margins'];
    $x .= '<pageMargins left="' . self::num($ml) . '" right="' . self::num($mr) . '" top="' . self::num($mt) . '" bottom="' . self::num($mb) . '" header="' . self::num($mh) . '" footer="' . self::num($mf) . '"/>';
    $ps = '';
    foreach (['orientation', 'paperSize', 'fitToHeight', 'fitToWidth'] as $k) if ($p[$k] !== null) $ps .= " {$k}=\"{$p[$k]}\"";
    if ($ps !== '') $x .= "<pageSetup{$ps}/>";
    if ($hasDrawing) $x .= '<drawing r:id="rId1"/>';
    return $x . '</worksheet>';
  }

  private function drawingXml(BqxSheet $ws, int &$picId): string {
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
       . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">';
    foreach ($ws->images as $n => [$path, $col, $colOff, $row, $rowOff, $w, $h]) {
      $e = fn($px) => (int)round($px * 9525);
      $picId++;
      $x .= '<xdr:oneCellAnchor><xdr:from><xdr:col>' . $col . '</xdr:col><xdr:colOff>' . $e($colOff) . '</xdr:colOff><xdr:row>' . $row . '</xdr:row><xdr:rowOff>' . $e($rowOff) . '</xdr:rowOff></xdr:from>'
          . '<xdr:ext cx="' . $e($w) . '" cy="' . $e($h) . '"/>'
          . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="' . $picId . '" name="Image ' . $picId . '"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
          . '<xdr:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="rId' . ($n + 1) . '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
          . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $e($w) . '" cy="' . $e($h) . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
    }
    return $x . '</xdr:wsDr>';
  }

  public function save(string $out): void {
    // 기본 서식(0번)을 먼저 잡아 둔다 — 서식 없는 칸이 쓰는 Calibri 11 · 채우기 없음 · 회색 125 · 테두리 없음
    $this->idx($this->fonts, $this->fontXml(null));
    $this->idx($this->fills, $this->fillXml(null));
    $this->idx($this->fills, '<fill><patternFill patternType="gray125"/></fill>');
    $this->idx($this->borders, $this->borderXml(null));
    $this->idx($this->xfs, '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>');

    $sheetXml = []; $drawings = []; $media = []; $picId = 0;
    foreach ($this->sheets as $i => $ws) {
      $sheetXml[$i] = $this->sheetXml($ws, $i, (bool)$ws->images);
      if ($ws->images) {
        $drawings[$i] = $this->drawingXml($ws, $picId);
        foreach ($ws->images as $n => $img) $media[$i][$n] = $img[0];
      }
    }

    $zip = new ZipArchive();
    if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new Exception('견적서 파일을 쓸 수 없습니다: ' . basename($out));
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Default Extension="png" ContentType="image/png"/><Default Extension="jpeg" ContentType="image/jpeg"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
    foreach ($this->sheets as $i => $ws) {
      $ct .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
      if (isset($drawings[$i])) $ct .= '<Override PartName="/xl/drawings/drawing' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
    }
    $zip->addFromString('[Content_Types].xml', $ct . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
      . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
      . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
      . '</Relationships>');
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
      . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
      . '<dc:title>' . self::x($this->props['title']) . '</dc:title><dc:creator>' . self::x($this->props['creator']) . '</dc:creator><cp:lastModifiedBy>' . self::x($this->props['creator']) . '</cp:lastModifiedBy>'
      . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified></cp:coreProperties>');
    $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
      . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Microsoft Excel</Application><Company>' . self::x($this->props['company']) . '</Company></Properties>');

    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<workbookPr/><bookViews><workbookView activeTab="0"/></bookViews><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $names = '';
    foreach ($this->sheets as $i => $ws) {
      $wb .= '<sheet name="' . self::x($ws->title) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
      $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
      if ($ws->page['printArea']) {
        [$a, $b] = explode(':', $ws->page['printArea']);
        $abs = fn($ref) => preg_replace('/^([A-Z]+)(\d+)$/', '\$$1\$$2', $ref);
        $names .= '<definedName name="_xlnm.Print_Area" localSheetId="' . $i . '">' . self::x("'" . str_replace("'", "''", $ws->title) . "'!" . $abs($a) . ':' . $abs($b)) . '</definedName>';
      }
    }
    $n = count($this->sheets);
    $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
           . '<Relationship Id="rId' . ($n + 2) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>';
    // 수식에 값을 넣지 않으므로(openpyxl 과 같다) 엑셀이 열 때 모두 다시 계산하게 한다
    $zip->addFromString('xl/workbook.xml', $wb . '</sheets>' . ($names !== '' ? "<definedNames>{$names}</definedNames>" : '') . '<calcPr calcId="124519" fullCalcOnLoad="1"/></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);

    foreach ($this->sheets as $i => $ws) {
      $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $sheetXml[$i]);
      if (!isset($drawings[$i])) continue;
      $zip->addFromString('xl/worksheets/_rels/sheet' . ($i + 1) . '.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . ($i + 1) . '.xml"/></Relationships>');
      $zip->addFromString('xl/drawings/drawing' . ($i + 1) . '.xml', $drawings[$i]);
      $dr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
      foreach ($media[$i] as $k => $path) {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpeg';
        $name = 'image' . ($i + 1) . '_' . ($k + 1) . '.' . $ext;
        $zip->addFile($path, 'xl/media/' . $name);
        $dr .= '<Relationship Id="rId' . ($k + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/' . $name . '"/>';
      }
      $zip->addFromString('xl/drawings/_rels/drawing' . ($i + 1) . '.xml.rels', $dr . '</Relationships>');
    }

    $st = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    if ($this->numFmts) {
      $st .= '<numFmts count="' . count($this->numFmts) . '">';
      foreach ($this->numFmts as $code => $k) $st .= '<numFmt numFmtId="' . (164 + $k) . '" formatCode="' . self::x($code) . '"/>';
      $st .= '</numFmts>';
    }
    $st .= '<fonts count="' . count($this->fonts) . '">' . implode('', array_keys($this->fonts)) . '</fonts>'
         . '<fills count="' . count($this->fills) . '">' . implode('', array_keys($this->fills)) . '</fills>'
         . '<borders count="' . count($this->borders) . '">' . implode('', array_keys($this->borders)) . '</borders>'
         . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
         . '<cellXfs count="' . count($this->xfs) . '">' . implode('', array_keys($this->xfs)) . '</cellXfs>'
         . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $zip->addFromString('xl/styles.xml', $st);
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
      . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" uniqueCount="' . count($this->sst) . '">'
      . implode('', array_map(fn($s) => "<si>{$s}</si>", $this->sst)) . '</sst>');
    if (!$zip->close()) throw new Exception('견적서 파일을 저장하지 못했습니다.');
  }
}

/* ── 견적서 만들기 (build_quote.py 의 build 이하) ─────────────────────────────────── */

/** 파이썬 f"{x:.0%}" — 짝수 반올림 */
function bqx_pct0(float $x): string { return (int)round($x * 100, 0, PHP_ROUND_HALF_EVEN) . '%'; }
/** 수식 안에 들어가는 파이썬 float 표기 (0.15 → "0.15", 1.0 → "1.0") */
function bqx_pyfloat($x): string {
  if (is_int($x)) return (string)$x;
  $f = (float)$x;
  if (floor($f) == $f && abs($f) < 1e16) return sprintf('%.1f', $f);
  $s = json_encode($f);          // 가장 짧게 되돌아오는 표기 (serialize_precision -1)
  return str_contains($s, 'e') ? (string)$f : $s;
}

function bqx_disp_len(string $t): int {
  $n = 0;
  foreach (preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch) $n += mb_ord($ch) > 0x1100 ? 2 : 1;
  return $n;
}
function bqx_txt_h(string $text, int $cap, float $base = 15.0, float $line = 13.0, float $pad = 6): float {
  $lines = 0;
  foreach (explode("\n", $text) as $para) $lines += max(1, intdiv(bqx_disp_len($para) + $cap - 1, $cap));
  return max($base, $lines * $line + $pad);
}

/** 줄이 '**' 로 시작하면 그 줄 전체를 굵게 — 굵은 줄이 없으면 그냥 글 */
function bqx_rich(string $desc, float $sz = 10): array {
  $plain = []; $runs = []; $anyBold = false;
  foreach (explode("\n", $desc) as $line) {
    $bold = str_starts_with(ltrim($line), '**');
    $text = $bold ? preg_replace('/\*\*/', '', $line, 1) : $line;
    $plain[] = $text;
    $runs[] = [$text . "\n", $bold, $sz, BqxStyle::$font];
    $anyBold = $anyBold || $bold;
  }
  $p = implode("\n", $plain);
  if (!$anyBold) return [$p, $p];
  $runs[count($runs) - 1][0] = rtrim($runs[count($runs) - 1][0], "\n");
  return [['rich' => $runs], $p];
}

function bqx_supplier_table(BqxSheet $ws, array $sup): void {
  [$F, $A, $box] = [[BqxStyle::class, 'F'], [BqxStyle::class, 'A'], [BqxStyle::class, 'box']];
  $rows = [['등 록 번 호', $sup['biz_no'] ?? ''], ['상        호', $sup['name'] ?? ''], ['대  표  자', $sup['ceo'] ?? ''],
           ['업태 / 종목', $sup['biz_type'] ?? ''], ['주        소', $sup['address'] ?? ''], ['연   락   처', $sup['contact'] ?? '']];
  $T = BQX_SUP_TOP;
  $ws->put("U{$T}:V" . ($T + count($rows) - 1), "공\n급\n자", $F(10, true), $A('center', 'center', true), BQX_HDR_FILL, $box(BQX_THIN, BQX_THIN, BQX_THIN, BQX_THIN));
  foreach ($rows as $i => [$lab, $val]) {
    $r = $T + $i;
    $top = $i === 0 ? BQX_THIN : BQX_HAIR;
    $bot = $i === count($rows) - 1 ? BQX_THIN : BQX_HAIR;
    $ws->rowH[$r] = BQX_SUP_H;
    $ws->put("W{$r}:Z{$r}", $lab, $F(8, true), $A('center'), BQX_NOTE_FILL, $box(BQX_THIN, BQX_HAIR, $top, $bot));
    $ws->put("AA{$r}:AL{$r}", $val, $F(8), $A('left', 'center', true), null, $box(BQX_HAIR, BQX_THIN, $top, $bot));
  }
}

function bqx_total_block(BqxSheet $ws, array $s, int $lo, int $hi, int $first): array {
  [$F, $A, $box] = [[BqxStyle::class, 'F'], [BqxStyle::class, 'A'], [BqxStyle::class, 'box']];
  $disc = (float)($s['discount_rate'] ?? 0); $rnd = (int)($s['rounding'] ?? 0);
  $keys = array_merge(['sub'], $disc ? ['disc'] : [], $rnd ? ['rnd'] : [], ['tot']);
  $R = [];
  foreach ($keys as $i => $k) $R[$k] = $first + $i;
  $labels = ['sub' => '소        계', 'disc' => ($s['discount_label'] ?? '') ?: '할인 (' . bqx_pct0($disc) . ')', 'rnd' => '단수조정', 'tot' => '합        계'];
  $d = bqx_pyfloat($disc);
  $money = function (string $col) use ($lo, $hi, $disc, $rnd, $R, $keys, $d) {
    $f = ['sub' => "=SUM({$col}{$lo}:{$col}{$hi})"];
    if ($disc) $f['disc'] = "=-ROUND({$col}{$R['sub']}*{$d},0)";
    if ($rnd) $f['rnd'] = "=-MOD({$col}{$R['sub']}" . ($disc ? "+{$col}{$R['disc']}" : '') . ",{$rnd})";
    $f['tot'] = '=' . implode('+', array_map(fn($k) => $col . $R[$k], array_slice($keys, 0, -1)));
    return $f;
  };
  $wf = $money('W'); $af = $money('AC');
  $vf = ['sub' => "=SUM(AI{$lo}:AI{$hi})", 'tot' => "=ROUND(AC{$R['tot']}*10%,0)"];
  if ($disc) $vf['disc'] = "=-ROUND(AI{$R['sub']}*{$d},0)";
  $adj = $keys[count($keys) - 2];
  if ($adj !== 'sub') {
    $others = implode('+', array_map(fn($k) => 'AI' . $R[$k], array_filter(array_slice($keys, 0, -1), fn($k) => $k !== $adj)));
    $vf[$adj] = "=ROUND(AC{$R['tot']}*10%,0)-({$others})";
  }
  foreach ($keys as $k) {
    $rr = $R[$k]; $last = $k === 'tot';
    $ws->rowH[$rr] = $last ? 24.0 : 20.0;
    $fill = $last ? BQX_HDR_FILL : ($k === 'sub' ? BQX_SUB_FILL : null);
    $bot = $last ? BQX_THIN : BQX_HAIR;
    $ws->put("B{$rr}:V{$rr}", $labels[$k], $F(10, $last || $k === 'sub'), $A('center'), $fill, $box(BQX_THIN, BQX_HAIR, BQX_HAIR, $bot));
    foreach ([["W{$rr}:AB{$rr}", $wf, BQX_HAIR, BQX_HAIR], ["AC{$rr}:AH{$rr}", $af, BQX_HAIR, BQX_HAIR], ["AI{$rr}:AL{$rr}", $vf, BQX_HAIR, BQX_THIN]] as [$ref, $fm, $l, $rg]) {
      $ws->put($ref, $fm[$k] ?? null, $F(9), $A('center'), $fill, $box($l, $rg, BQX_HAIR, $bot), BQX_NUM);
    }
  }
  return $R;
}

/**
 * 견적서 — 금액 표시는 두 방식이다. 시트 이름은 둘 다 '견적서'(다른 시트의 수식이 이 이름을 가리킨다)
 *   합본(기본, build_quote.py 의 mode='merged'): 금액을 세로로 합쳐 합계 한 번만 찍고 hide_in_quote 구분은 감춘다
 *   split_amount(mode='detail'): 구분마다 금액을 찍는다. 감추면 줄 금액의 합이 소계와 어긋나므로 hide_in_quote 도 보인다
 */
function bqx_sheet_quote(BqxBook $wb, array $s, ?array $dref): array {
  [$F, $A, $box] = [[BqxStyle::class, 'F'], [BqxStyle::class, 'A'], [BqxStyle::class, 'box']];
  $ws = $wb->add('견적서');
  foreach (BQX_COLW as [$lo, $hi, $w]) for ($i = $lo; $i <= $hi; $i++) $ws->colW[$i] = round($w * 1.0, 3);
  $ws->colHidden[1] = true;
  foreach ([1 => 5.25, 2 => 5.25, 3 => 5.25, 4 => 5.25, 5 => 12.75, 6 => 16.5, BQX_HEAD_ROW - 1 => 9.0, BQX_HEAD_ROW => 24.0] as $r => $h) $ws->rowH[$r] = $h;
  for ($r = BQX_SUP_TOP; $r < BQX_SUP_TOP + 6; $r++) $ws->rowH[$r] = BQX_SUP_H;

  $ws->put('P1:X5', '견 적 서', $F(20, true), $A('center', 'center'));
  if (array_key_exists('supplier', $s) && $s['supplier'] !== null) bqx_supplier_table($ws, array_merge(BQX_SUPPLIER, (array)$s['supplier']));
  $ws->put('B6:H6', $s['quote_no'], $F(9, true), $A('left'), null, $box(null, null, null, BQX_THIN));

  $rows = [['업체명', $s['client'] . '  (귀하)', 'I{a}:S{b}', null, null], ['건   명', $s['project'], 'I{a}:S{b}', null, null], ['금   액', null, 'I{a}:P{b}', 'Q{a}:S{b}', '(VAT포함)']];
  $amountRef = null;
  foreach ($rows as $i => [$label, $val, $vref, $xref, $xval]) {
    $a = BQX_SUP_TOP + $i * 2; $b = $a + 1;
    $tb = $i > 0 ? BQX_THIN : null;
    foreach ([$a, $b] as $rr) for ($cc = 2; $cc < 20; $cc++) {
      $ws->set($rr, $cc, ['border' => $box(null, null, $rr === $a ? $tb : null, $rr === $b ? BQX_THIN : null)]);
    }
    $ws->put("B{$a}:G{$b}", $label, $F(10), $A('left'), null, $box(null, null, $tb, BQX_THIN));
    $ws->put("H{$a}:H{$b}", ':', $F(10), $A('left'), null, $box(null, null, $tb, BQX_THIN));
    $ws->put(strtr($vref, ['{a}' => $a, '{b}' => $b]), $val, $F(10, true), $A('right', 'center', true), null, $box(null, null, $tb, BQX_THIN), $i === 2 ? BQX_NUM : '@');
    if ($xref) $ws->put(strtr($xref, ['{a}' => $a, '{b}' => $b]), $xval, $F(9, true), $A('right'), null, $box(null, null, $tb, BQX_THIN));
    if ($i === 2) $amountRef = "I{$a}";
  }

  $H = BQX_HEAD_ROW;
  foreach ([["B{$H}:V{$H}", '세부내용', BQX_THIN, BQX_HAIR], ["W{$H}:AB{$H}", '공급가', BQX_HAIR, BQX_HAIR], ["AC{$H}:AH{$H}", '견적가', BQX_HAIR, BQX_HAIR], ["AI{$H}:AL{$H}", '부가세', BQX_HAIR, BQX_THIN]] as [$ref, $label, $l, $rg]) {
    $ws->put($ref, $label, $F(10, true), $A('center'), BQX_HDR_FILL, $box($l, $rg, BQX_THIN, BQX_THIN));
  }

  $split = !empty($s['split_amount']);
  $priced = array_values(array_filter($s['items'], fn($it) => ($it['amount'] ?? null) !== null));
  $src = [];
  foreach ($s['items'] as $it) {
    if (!$split && !empty($it['hide_in_quote'])) continue;
    $it['_priced'] = ($it['amount'] ?? null) !== null;
    $src[] = $it;
  }
  $seq = 0;   // 감춘 구분 때문에 생긴 번호 공백을 메운다
  foreach ($src as &$it) {
    if ($split || !$it['_priced']) continue;
    $seq++;
    $it['desc'] = preg_replace('/^(\*\*\s*)\d+\./u', '${1}' . $seq . '.', $it['desc'], 1);
  }
  unset($it);
  $fsz = (float)($s['item_font'] ?? 10); $cap = BQX_CAP_ITEM; $line = 15.0;

  $r = $H + 1; $firstItem = $r; $amountRows = [];
  foreach ($src as $it) {
    [$body, $plain] = bqx_rich((string)$it['desc'], $fsz);
    $full = !empty($it['full']);
    $ws->rowH[$r] = bqx_txt_h($plain, $full ? 105 : $cap, 18, $line, 10);
    $ws->put("B{$r}:" . ($full ? 'AL' : 'V') . $r, $body, $F($fsz), $A('left', 'center', true), null, $box(BQX_THIN, $full ? BQX_THIN : BQX_HAIR, BQX_HAIR, BQX_HAIR));
    if ($full) { $r++; continue; }
    if ($it['_priced']) {
      if ($split) {
        $n = count($amountRows);
        $amt = $dref && count($dref['subs']) === count($priced) ? "=견적상세내역!G{$dref['subs'][$n]}" : $it['amount'];
        foreach ([["W{$r}:AB{$r}", $amt, BQX_HAIR], ["AC{$r}:AH{$r}", "=ROUNDDOWN(W{$r}*1,0)", BQX_HAIR], ["AI{$r}:AL{$r}", "=ROUND(AC{$r}*10%,0)", BQX_THIN]] as [$ref, $val, $rg]) {
          $ws->put($ref, $val, $F(9), $A('center'), null, $box(BQX_HAIR, $rg, BQX_HAIR, BQX_HAIR), BQX_NUM);
        }
      }
      $amountRows[] = $r;
    } else {
      foreach ([["W{$r}:AB{$r}", BQX_HAIR], ["AC{$r}:AH{$r}", BQX_HAIR], ["AI{$r}:AL{$r}", BQX_THIN]] as [$ref, $rg]) {
        $ws->put($ref, null, $F(9), $A('center'), null, $box(BQX_HAIR, $rg, BQX_HAIR, BQX_HAIR), BQX_NUM);
      }
    }
    $r++;
  }
  if ($amountRows && !$split) {
    $lo = $amountRows[0]; $hi = $amountRows[count($amountRows) - 1];
    $total = $dref ? "=견적상세내역!G{$dref['sub']}" : array_sum(array_map(fn($b) => $b['amount'], $priced));
    foreach ([["W{$lo}:AB{$hi}", $total, BQX_HAIR], ["AC{$lo}:AH{$hi}", "=ROUNDDOWN(W{$lo},0)", BQX_HAIR], ["AI{$lo}:AL{$hi}", "=ROUND(AC{$lo}*10%,0)", BQX_THIN]] as [$ref, $val, $rg]) {
      $ws->put($ref, $val, $F(10), $A('center', 'center'), null, $box(BQX_HAIR, $rg, BQX_HAIR, BQX_HAIR), BQX_NUM);
    }
  }

  $R = bqx_total_block($ws, $s, $firstItem, $r - 1, $r);
  $sumR = $R['tot'];
  $g = $sumR + 1;
  $ws->rowH[$g] = 7.5;
  $n0 = $g + 1; $n1 = $n0 + 8;
  foreach ([15, 3, 15, 3, 15, 3.75, 15, 3.75, 15] as $i => $h) $ws->rowH[$n0 + $i] = $h;
  $ws->put("B{$n0}:S{$n1}", $s['terms'], $F(7), $A('left', 'center', true), BQX_NOTE_FILL);
  $ws->set(...[...BqxSheet::ref($amountRef), ['v' => '=AC' . ($n0 + 4)]]);

  $boxRows = [['견   적   가', "=AC{$sumR}", BQX_NUM], ['부   가   세', "=AI{$sumR}", BQX_NUM], ['총        계', "=AC{$n0}+AC" . ($n0 + 2), BQX_NUM],
              ['작   성   일', $s['date'], 'yyyy\-mm\-dd'], ['담        당', $s['manager'], 'General']];
  foreach ($boxRows as $i => [$label, $val, $fmt]) {
    $rr = $n0 + $i * 2;
    $ws->put("U{$rr}:AB{$rr}", $label, $F(11), $A('left'), null, $box(null, BQX_THIN, null, BQX_THIN));
    $ws->put("AC{$rr}:AL{$rr}", $val, $F($i !== 4 ? 10 : 9, true), $A($i < 3 ? 'center' : 'right'), null, $box(null, null, null, BQX_THIN), $fmt);
  }

  $bar = $n1 + 2;
  $ws->rowH[$bar - 1] = 10.5;
  $ws->rowH[$bar] = 5.25;
  $ws->put("B{$bar}:AL{$bar}", null, null, null, BQX_BAR_FILL);
  $hr = $bar + 1;
  $ws->rowH[$hr] = 18.75;
  $ws->put("B{$hr}:V{$hr}", '별도 비용(본 견적 미포함)', $F(11, true), $A('left', 'center', true), BQX_SUB_FILL, $box(null, BQX_HAIR, null, BQX_HAIR));
  foreach (["W{$hr}:AB{$hr}", "AC{$hr}:AH{$hr}", "AI{$hr}:AL{$hr}"] as $ref) $ws->put($ref, null, null, null, BQX_SUB_FILL, $box(null, BQX_HAIR, null, BQX_HAIR));
  $excluded = array_values($s['excluded'] ?? []);
  foreach ($excluded as $i => $ex) {
    $rr = $hr + 1 + $i;
    $ws->rowH[$rr] = 17.25;
    $ws->put("B{$rr}:V{$rr}", ' - ' . $ex, $F(9), $A('left', 'center', true), null, $box(null, BQX_HAIR, BQX_HAIR, BQX_HAIR));
    foreach (["W{$rr}:AB{$rr}", "AC{$rr}:AH{$rr}", "AI{$rr}:AL{$rr}"] as $ref) $ws->put($ref, null, null, null, null, $box(null, BQX_HAIR, BQX_HAIR, BQX_HAIR));
  }

  $ws->page = ['orientation' => 'portrait', 'paperSize' => 9, 'fitToWidth' => 1, 'fitToHeight' => 1, 'fitToPage' => true, 'hCentered' => true,
               'margins' => [0.3, 0.3, 0.35, 0.35, 0.2, 0.2], 'printArea' => 'A1:AL' . ($hr + count($excluded))];
  return [$ws, ['sum' => $R['sub'], 'tot' => $sumR, 'rows' => $amountRows]];
}

/** 견적상세내역 — 산출 근거 (구분 · 세부 항목 · 단위 · 수량 · 단가 · 금액 · 소요일수 · 비고) */
function bqx_sheet_detail(BqxBook $wb, array $s): array {
  [$F, $A, $box] = [[BqxStyle::class, 'F'], [BqxStyle::class, 'A'], [BqxStyle::class, 'box']];
  $ws = $wb->add('견적상세내역');
  foreach (['A' => 2.5, 'B' => 20, 'C' => 46, 'D' => 6, 'E' => 6, 'F' => 12, 'G' => 14, 'H' => 9, 'I' => 20] as $col => $w) $ws->colW[BqxSheet::colNum($col)] = $w;
  $ws->put('B1', '견적 상세내역 (산출 근거)', $F(14, true));
  $ws->put('B2', "{$s['project']}   |   {$s['quote_no']}   |   {$s['date']}", $F(9, false, 'FF595959'));
  $ws->put('B3', '※ 구분별 소계가 자동 합산되어 할인·단수조정을 거쳐 합계가 되고, 그 합계가 견적서의 공급가가 됩니다.', $F(8, false, 'FF808080'));
  foreach (['구분', '세부 항목', '단위', '수량', '단가', '금액', '소요일수', '비고'] as $i => $lab) {
    $ws->set(5, 2 + $i, ['v' => $lab, 'font' => $F(10, true), 'align' => $A('center'), 'fill' => BQX_HDR_FILL, 'border' => $box(BQX_THIN, BQX_THIN, BQX_THIN, BQX_THIN)]);
  }
  $r = 6; $subRows = [];
  foreach ($s['detail'] as $grp) {
    $start = $r;
    foreach ($grp['rows'] as $it) {
      $vals = [null, $it['name'], $it['unit'] ?? '식', $it['qty'] ?? 1, $it['price'] ?? 0, "=E{$r}*F{$r}", $it['days'] ?? null, $it['note'] ?? null];
      foreach ($vals as $ci => $v) {
        $ws->set($r, 2 + $ci, ['v' => $v, 'font' => $F(9), 'border' => $box($ci === 0 ? BQX_THIN : BQX_HAIR, $ci === 7 ? BQX_THIN : BQX_HAIR, BQX_HAIR, BQX_HAIR),
          'align' => in_array($ci, [2, 3, 6], true) ? $A('center') : (in_array($ci, [4, 5], true) ? $A('right') : $A('left', 'center', true))]
          + (in_array($ci, [4, 5], true) ? ['fmt' => BQX_NUM] : []));
      }
      $ws->rowH[$r] = 18;
      $r++;
    }
    $end = $r - 1;
    $ws->merge("B{$start}:B{$end}");
    $ws->put("B{$start}", $grp['group'], $F(10, true), $A('center', 'center', true));
    for ($ci = 0; $ci < 8; $ci++) {
      $ws->set($r, 2 + $ci, ['font' => $F(9, true), 'fill' => BQX_SUB_FILL, 'border' => $box($ci === 0 ? BQX_THIN : BQX_HAIR, $ci === 7 ? BQX_THIN : BQX_HAIR, BQX_HAIR, BQX_THIN)]);
    }
    $ws->set($r, 3, ['v' => '소  계', 'align' => $A('center')]);
    $ws->set($r, 7, ['v' => "=SUM(G{$start}:G{$end})", 'fmt' => BQX_NUM, 'align' => $A('right')]);
    $ws->set($r, 8, ['v' => "=SUM(H{$start}:H{$end})", 'align' => $A('center')]);
    $subRows[] = $r;
    $r++;
  }
  $disc = (float)($s['discount_rate'] ?? 0); $rnd = (int)($s['rounding'] ?? 0); $d = bqx_pyfloat($disc);
  $sub = $r;
  $lines = [['소  계 (공급가)', implode('+', array_map(fn($x) => "G{$x}", $subRows))]];
  $R = ['sub' => $sub]; $nxt = $sub + 1;
  if ($disc) { $R['disc'] = $nxt++; $lines[] = [($s['discount_label'] ?? '') ?: '할인 (' . bqx_pct0($disc) . ')', "-ROUND(G{$sub}*{$d},0)"]; }
  if ($rnd) { $R['rnd'] = $nxt++; $lines[] = ['단수조정', "-MOD(G{$sub}" . ($disc ? "+G{$R['disc']}" : '') . ",{$rnd})"]; }
  $R['tot'] = $nxt;
  $lines[] = ['합  계 (공급가)', implode('+', array_map(fn($k) => 'G' . $R[$k], array_values(array_filter(['sub', 'disc', 'rnd'], fn($k) => isset($R[$k])))))];
  $R['vat'] = $nxt + 1;
  $lines[] = ['부가세 (10%)', "ROUND(G{$R['tot']}*0.1,0)"];
  $lines[] = ['총  계 (VAT 포함)', "G{$R['tot']}+G{$R['vat']}"];
  foreach ($lines as $i => [$lab, $expr]) {
    $rr = $sub + $i;
    $strong = str_starts_with($lab, '합') || str_starts_with($lab, '총');
    for ($ci = 0; $ci < 8; $ci++) {
      $ws->set($rr, 2 + $ci, ['border' => $box($ci === 0 ? BQX_THIN : BQX_HAIR, $ci === 7 ? BQX_THIN : BQX_HAIR, BQX_HAIR, BQX_THIN), 'font' => $F(10, $strong)]
        + (str_starts_with($lab, '총') ? ['fill' => BQX_HDR_FILL] : ($strong ? ['fill' => BQX_SUB_FILL] : [])));
    }
    $ws->set($rr, 3, ['v' => $lab, 'align' => $A('center')]);
    $ws->set($rr, 7, ['v' => '=' . $expr, 'fmt' => BQX_NUM, 'align' => $A('right')]);
  }
  $r = $R['vat'] + 3;
  $ws->put("B{$r}", '※ 산출 기준', $F(9, true));
  foreach (array_values($s['basis'] ?? []) as $i => $line) $ws->put('B' . ($r + 1 + $i), ' · ' . $line, $F(8, false, 'FF595959'));
  $R['subs'] = $subRows;
  return [$ws, $R];
}

function bqx_sheet_cost_public(BqxBook $wb, array $s): BqxSheet {
  [$F, $A, $box] = [[BqxStyle::class, 'F'], [BqxStyle::class, 'A'], [BqxStyle::class, 'box']];
  $ws = $wb->add('원가산출_공공');
  $c = (array)($s['cost_public'] ?? []);
  foreach (['A' => 2.5, 'B' => 28, 'C' => 34, 'D' => 8, 'E' => 9, 'F' => 14, 'G' => 16, 'H' => 22] as $col => $w) $ws->colW[BqxSheet::colNum($col)] = $w;
  $ws->put('B1', '원 가 산 출 내 역 서', $F(14, true));
  $ws->put('B2', "{$s['project']}   |   {$s['quote_no']}   |   {$s['date']}", $F(9, false, 'FF595959'));
  $ws->put('B3', '※ SW사업 대가산정 가이드(직접인건비 + 제경비 + 기술료 + 직접경비) 기준', $F(8, false, 'FF808080'));
  foreach ([['제경비율', $c['overhead_rate'] ?? 1.10, '0%'], ['기술료율', $c['tech_fee_rate'] ?? 0.20, '0%'], ['월 근무일수', $c['workdays_per_month'] ?? 20.9, '0.0']] as $i => [$lab, $val, $fmt]) {
    $ws->put('G' . (2 + $i), $lab, $F(9, true), $A('right'));
    $ws->put('H' . (2 + $i), $val, $F(9, true), $A('center'), null, $box(null, null, null, BQX_HAIR), $fmt);
  }
  $ws->put('G5', '목표 공급가', $F(9, true), $A('right'));
  $ws->put('G6', '목표 직접인건비', $F(9, true, 'FF1F4E79'), $A('right'));
  $header = function (int $r, array $cols) use ($ws, $F, $A, $box) {
    foreach ($cols as $i => $lab) $ws->set($r, 2 + $i, ['v' => $lab, 'font' => $F(10, true), 'align' => $A('center'), 'fill' => BQX_HDR_FILL, 'border' => $box(BQX_THIN, BQX_THIN, BQX_THIN, BQX_THIN)]);
  };
  $hair4 = $box(BQX_HAIR, BQX_HAIR, BQX_HAIR, BQX_HAIR);
  $thin4 = $box(BQX_THIN, BQX_THIN, BQX_THIN, BQX_THIN);

  $r = 8;
  $ws->put("B{$r}", '1. 직접인건비', $F(11, true)); $r++;
  $header($r, ['등급 / 직무', '산출 근거', '투입인원', '투입 M/M', '월 노임단가', '금액', '비고']); $r++;
  $labStart = $r;
  foreach ($c['labor'] ?? [] as $it) {
    $vals = [$it['grade'], $it['basis'] ?? '', $it['persons'] ?? 1, $it['mm'] ?? 0, $it['monthly'] ?? 0, "=D{$r}*E{$r}*F{$r}", $it['note'] ?? ''];
    foreach ($vals as $ci => $v) {
      $ws->set($r, 2 + $ci, ['v' => $v, 'font' => $F(9), 'border' => $hair4,
        'align' => in_array($ci, [2, 3], true) ? $A('center') : (in_array($ci, [4, 5], true) ? $A('right') : $A('left', 'center', true))]
        + (in_array($ci, [4, 5], true) ? ['fmt' => BQX_NUM] : ($ci === 3 ? ['fmt' => '0.00'] : [])));
    }
    $ws->rowH[$r] = 19;
    $r++;
  }
  $labEnd = $r - 1; $labSum = $r;
  for ($ci = 0; $ci < 7; $ci++) $ws->set($r, 2 + $ci, ['font' => $F(10, true), 'fill' => BQX_SUB_FILL, 'border' => $thin4]);
  $ws->set($r, 2, ['v' => '직접인건비 소계', 'align' => $A('center')]);
  $ws->set($r, 5, ['v' => "=SUM(E{$labStart}:E{$labEnd})", 'fmt' => '0.00', 'align' => $A('center')]);
  $ws->set($r, 7, ['v' => "=SUM(G{$labStart}:G{$labEnd})", 'fmt' => BQX_NUM, 'align' => $A('right')]);
  $r += 2;

  $ws->put("B{$r}", '2. 제경비 · 기술료', $F(11, true)); $r++;
  $header($r, ['구분', '산출 근거', '', '', '요율', '금액', '비고']); $r++;
  $oh = $r; $tf = $r + 1;
  foreach ([['제경비', '직접인건비 × 제경비율', "=ROUND(G{$labSum}*\$H\$2,0)", '=$H$2'], ['기술료', '(직접인건비+제경비) × 기술료율', "=ROUND((G{$labSum}+G{$oh})*\$H\$3,0)", '=$H$3']] as [$lab, $basis, $expr, $rate]) {
    for ($ci = 0; $ci < 7; $ci++) $ws->set($r, 2 + $ci, ['font' => $F(9), 'border' => $hair4]);
    $ws->set($r, 2, ['v' => $lab, 'align' => $A('center')]);
    $ws->set($r, 3, ['v' => $basis, 'align' => $A('left')]);
    $ws->set($r, 6, ['v' => $rate, 'fmt' => '0%', 'align' => $A('center')]);
    $ws->set($r, 7, ['v' => $expr, 'fmt' => BQX_NUM, 'align' => $A('right')]);
    $r++;
  }
  $r++;

  $ws->put("B{$r}", '3. 직접경비', $F(11, true)); $r++;
  $header($r, ['항목', '산출 근거', '수량', '단위', '단가', '금액', '비고']); $r++;
  $dirStart = $r;
  foreach ($c['direct'] ?? [] as $it) {
    $vals = [$it['name'], $it['basis'] ?? '', $it['qty'] ?? 1, $it['unit'] ?? '식', $it['price'] ?? 0, "=D{$r}*F{$r}", $it['note'] ?? ''];
    foreach ($vals as $ci => $v) {
      $ws->set($r, 2 + $ci, ['v' => $v, 'font' => $F(9), 'border' => $hair4,
        'align' => in_array($ci, [2, 3], true) ? $A('center') : (in_array($ci, [4, 5], true) ? $A('right') : $A('left', 'center', true))]
        + (in_array($ci, [4, 5], true) ? ['fmt' => BQX_NUM] : []));
    }
    $r++;
  }
  $dirEnd = $r - 1; $dirSum = $r;
  for ($ci = 0; $ci < 7; $ci++) $ws->set($r, 2 + $ci, ['font' => $F(10, true), 'fill' => BQX_SUB_FILL, 'border' => $thin4]);
  $ws->set($r, 2, ['v' => '직접경비 소계', 'align' => $A('center')]);
  $ws->set($r, 7, ['v' => "=SUM(G{$dirStart}:G{$dirEnd})", 'fmt' => BQX_NUM, 'align' => $A('right')]);
  $adj = null;
  if ($c['adjust'] ?? true) {
    $r++;
    $ws->put("B{$r}", '4. 조정', $F(11, true)); $r++;
    $header($r, ['구분', '산출 근거', '', '', '', '금액', '비고']); $r++;
    $adj = $r;
    for ($ci = 0; $ci < 7; $ci++) $ws->set($r, 2 + $ci, ['font' => $F(9), 'border' => $hair4]);
    $ws->set($r, 2, ['v' => $c['adjust_label'] ?? '협의 조정', 'align' => $A('center')]);
    $ws->set($r, 3, ['v' => '견적 공급가 − (직접인건비+제경비+기술료+직접경비)', 'align' => $A('left')]);
    $ws->set($r, 7, ['v' => "=견적서!W{$s['_quote_sum_row']}-(G{$labSum}+G{$oh}+G{$tf}+G{$dirSum})", 'fmt' => BQX_NUM, 'align' => $A('right')]);
    $ws->set($r, 8, ['v' => '0에 근접하도록 M/M 조정', 'font' => $F(8, false, 'FF808080')]);
    $r++;
  }
  $r += 2;

  $tot = $r;
  $base = "=G{$labSum}+G{$oh}+G{$tf}+G{$dirSum}" . ($adj ? "+G{$adj}" : '');
  foreach ([['합  계 (공급가)', $base], ['부가세 (10%)', "=ROUND(G{$tot}*0.1,0)"], ['총  계 (VAT 포함)', "=G{$tot}+G" . ($tot + 1)]] as $i => [$lab, $expr]) {
    $rr = $tot + $i;
    for ($ci = 0; $ci < 7; $ci++) $ws->set($rr, 2 + $ci, ['font' => $F(11, true), 'border' => $thin4] + ($i === 2 ? ['fill' => BQX_HDR_FILL] : []));
    $ws->set($rr, 2, ['v' => $lab, 'align' => $A('center')]);
    $ws->set($rr, 7, ['v' => $expr, 'fmt' => BQX_NUM, 'align' => $A('right')]);
  }
  $ws->set($tot, 8, ['v' => "=IF(ABS(G{$tot}-견적서!W{$s['_quote_sum_row']})<1,\"견적서 일치\",\"확인 필요\")", 'font' => $F(9, true), 'align' => $A('center')]);

  $ws->put('H5', "=견적서!W{$s['_quote_sum_row']}", $F(9, true), $A('center'), null, $box(null, null, null, BQX_HAIR), BQX_NUM);
  $ws->put('H6', "=ROUND((H5-G{$dirSum})/((1+H2)*(1+H3)),0)", $F(9, true, 'FF1F4E79'), $A('center'), null, $box(null, null, null, BQX_HAIR), BQX_NUM);
  $ws->put('I6', '← 직접인건비 소계를 이 값에 맞추면 조정액이 0에 수렴', $F(8, false, 'FF808080'), $A('left'));

  $r = $tot + 4;
  $ws->put("B{$r}", '※ 산출 기준', $F(9, true));
  foreach (array_values($c['basis'] ?? []) as $i => $line) $ws->put('B' . ($r + 1 + $i), ' · ' . $line, $F(8, false, 'FF595959'));
  return $ws;
}

function bqx_landscape_fit(BqxSheet $ws, int $pagesTall = 0): void {
  $ws->page['orientation'] = 'landscape';
  $ws->page['paperSize'] = 9;
  $ws->page['fitToWidth'] = 1;
  $ws->page['fitToHeight'] = $pagesTall;
  $ws->page['fitToPage'] = true;
  $ws->page['hCentered'] = true;
}

/**
 * spec(bq_spec 가 만든 배열) → xlsx. build_quote.py 의 build() 와 같은 순서로 만든다:
 * 상세내역 → 견적서 → 직인 → 대조 수식 → 원가산출_공공 → 시트 순서(견적서 · 견적상세내역 · 원가산출_공공).
 */
function bq_quote_xlsx(array $spec, string $out, string $assets): void {
  if (!class_exists('ZipArchive')) throw new Exception('PHP zip 확장이 없어 xlsx 를 만들 수 없습니다 (php.ini 의 extension=zip).');
  BqxStyle::$font = (string)($spec['font'] ?? 'Pretendard Medium');
  $spec['terms'] ??= BQX_TERMS;
  $wb = new BqxBook();

  $dref = null; $wsD = null;
  if (!empty($spec['detail'])) {
    [$wsD, $dref] = bqx_sheet_detail($wb, $spec);
    bqx_landscape_fit($wsD);
  }
  $hasSup = array_key_exists('supplier', $spec) && $spec['supplier'] !== null;
  [$wsM, $mref] = bqx_sheet_quote($wb, $spec, $dref);
  // 직인: 공급자 표를 쓰면 대표자 행에 겹쳐 찍는다 (로고 카드는 공급자 표가 없을 때만 — SiteQuote 는 늘 표를 쓴다)
  $seal = $assets . '/bluesoft_seal.png';
  if ($hasSup && is_file($seal)) $wsM->images[] = [$seal, 29, 10, BQX_SUP_TOP, 18, 34, 36];
  if (!$hasSup) {
    $logo = $assets . '/bluesoft_logo.jpg';
    if (is_file($logo)) $wsM->images[] = [$logo, 20, 11, 5, 6, 255, 114];
    if (is_file($seal)) $wsM->images[] = [$seal, 33, 16, 4, 7, 60, 63];
  }
  if ($dref) {
    $wsD->set($dref['tot'], 9, ['v' => "=IF(G{$dref['tot']}=견적서!W{$mref['tot']},\"견적서 일치\",\"확인 필요\")", 'align' => BqxStyle::A('center'), 'font' => BqxStyle::F(10, true)]);
  }
  $spec['_quote_sum_row'] = $mref['tot'];
  if (!empty($spec['cost_public'])) bqx_landscape_fit(bqx_sheet_cost_public($wb, $spec), 1);

  $order = ['견적서', '견적서-상세금액본', '견적상세내역', '원가산출_공공', '원가산출_내부', '단가표'];
  $pos = function (BqxSheet $w) use ($order) { $i = array_search($w->title, $order, true); return $i === false ? 99 : $i; };
  usort($wb->sheets, fn($a, $b) => $pos($a) <=> $pos($b));
  $author = (string)($spec['author'] ?? '블루소프트 김태주 책임');
  $wb->props = ['creator' => $author, 'title' => (string)($spec['project'] ?? ''), 'company' => '(주)블루소프트'];
  $wb->save($out);
}
