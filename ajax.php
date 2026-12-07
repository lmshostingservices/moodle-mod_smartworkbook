<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * AI Smart Workbook - AJAX handler.
 *
 * @package    mod_smartworkbook
 * @copyright  2026 AI Grader <support@lmshostingservices.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Required for \curl class used in convert, ai_mark, generate_model_answers actions.
require_once(__DIR__ . '/lib.php');

// DOCX block extractor  (v1.0.20)
//
// Parses a base64-encoded .docx file and returns ALL content
// blocks in document order as three types:
//
// ['type'=>'para', 'text'=>'...', 'html'=>'...']
// Paragraph — matched against API questions.
// 'text' = plain text for matching/normalisation.
// 'html' = rich HTML (bold/italic/underline/colour) for
// fidelity when the paragraph becomes a 'heading' qtype.
// NO global deduplication: repeated questions like
// "Who is involved?" appear once per stage so each
// occurrence can be matched to the correct API entry.
//
// ['type'=>'html', 'text'=>'...', 'html'=>'...']
// Coloured table-cell block rendered as a section header.
// DOCX tables whose cells have a non-white fill (coloured
// stage-header boxes, title rows, etc.) become styled HTML
// divs. Non-coloured cells are exploded into 'para' items
// so questions inside those cells are matchable.
//
// ['type'=>'image', 'src'=>'...']
// Embedded image (PNG/JPG/GIF/WebP) from table cells OR
// body-level paragraphs as a data URI.
//
// ['type'=>'video', 'url'=>'...']
// YouTube hyperlink or bare URL from table cells OR
// body-level paragraphs.
//
// The three root bugs fixed in v1.0.19:
// 1. Global $seen dedup silently removed all duplicate question
// texts — stages 2-6 "Who is involved?" etc. vanished.
// 2. Single-value $apimapvar[$key]=$q meant only the LAST API
// question with that text survived — earlier ones lost.
// 3. $used[$key]=true after first match caused safety-net to
// also skip repeated questions, so they never appeared at all.
//
// Additional improvements in v1.0.20:
// 4. Body-level paragraph rich HTML preserved ('html' key).
// 5. Images in body-level paragraphs (outside tables) extracted.
// 6. YouTube hyperlinks in body-level paragraphs detected.
// 7. Short artifact paragraphs (< 3 chars) silently dropped.
// 8. Fuzzy match: added prefix strategy + Jaccard word-overlap.
// 9. save_settings AJAX action: missing $cm/$context/$workbook init fixed.
// ============================================================.

/**
 * Normalise text for matching (lowercase, collapse whitespace).
 *
 * @param string $s
 * @return string
 */
function smartworkbook_norm(string $s): string {
    return mb_strtolower(preg_replace('/\s+/', ' ', trim($s)));
}

/**
 * Extract plain text from a single w:p element.
 *
 * @param DOMElement $p
 * @param DOMXPath $xpath
 * @return string
 */
function smartworkbook_para_text(DOMElement $p, DOMXPath $xpath): string {
    $text = '';
    foreach ($xpath->query('.//w:t', $p) as $t) {
        $text .= $t->nodeValue;
    }
    return trim($text);
}

/**
 * Extract rich HTML from a single w:p element.
 *
 * Preserves bold, italic, underline and inline font colour per run.
 * Returns a plain-escaped string for paragraphs with no formatting.
 * Safe for direct HTML output — all text is htmlspecialchars-escaped.
 *
 * @param DOMElement $p
 * @param DOMXPath   $xpath  Must already have the 'w' namespace registered.
 * @return string  HTML fragment.
 */
function smartworkbook_para_html(DOMElement $p, DOMXPath $xpath): string {
    $html = '';
    // Walk every run, including those nested inside w:hyperlink wrappers.
    foreach ($xpath->query('.//w:r', $p) as $run) {
        $text = '';
        foreach ($xpath->query('w:t', $run) as $t) {
            $text .= $t->nodeValue;
        }
        if ($text === '') {
            continue;
        }
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);

        // Inline formatting from w:rPr.
        $isbold      = $xpath->query('w:rPr/w:b', $run)->length > 0;
        $isitalic    = $xpath->query('w:rPr/w:i', $run)->length > 0;
        $isunderline = $xpath->query('w:rPr/w:u', $run)->length > 0;

        // Font colour: <w:color w:val="RRGGBB"> — skip auto / near-black.
        $colournodes = $xpath->query('w:rPr/w:color/@w:val', $run);
        $colour = $colournodes->length > 0
            ? strtoupper(trim($colournodes->item(0)->nodeValue))
            : '';
        $styles = [];
        if (
            $colour !== '' && $colour !== 'AUTO' && $colour !== '000000' &&
                preg_match('/^[0-9A-F]{6}$/', $colour)
        ) {
            $styles[] = 'color:#' . $colour;
        }

        if ($isbold) {
            $escaped = '<strong>' . $escaped . '</strong>';
        }
        if ($isitalic) {
            $escaped = '<em>'     . $escaped . '</em>';
        }
        if ($isunderline) {
            $escaped = '<u>'      . $escaped . '</u>';
        }
        if (!empty($styles)) {
            $escaped = '<span style="' . implode(';', $styles) . '">' . $escaped . '</span>';
        }
        $html .= $escaped;
    }
    return $html;
}

/**
 * Fuzzy-match a normalised DOCX key against the API multi-map.
 *
 * Tries partial / suffix / prefix matching when exact match fails:
 *   - Strip trailing punctuation (:?.!) and retry
 *   - DOCX key is a suffix of an API key  (API has stage/label prefix)
 *   - API key is a suffix of the DOCX key (DOCX has stage/label prefix)
 *   - API key matches DOCX key after stripping API trailing punctuation
 *
 * Consumes the matched entry from $apimapvar (array_shift) and returns it,
 * or returns null if nothing matches.
 *
 * @param string $key      Normalised DOCX paragraph text
 * @param array  $apimapvar Multi-map: normalised_text => [API question, ...]
 * @return array|null
 */
function smartworkbook_fuzzy_match(string $key, array &$apimapvar): ?array {
    if ($key === '') {
        return null;
    }

    // 1. Strip trailing punctuation from DOCX key and retry exact match
    $kstripped = rtrim($key, ':?.! ');
    if ($kstripped !== $key && !empty($apimapvar[$kstripped])) {
        $q = array_shift($apimapvar[$kstripped]);
        if (empty($apimapvar[$kstripped])) {
            unset($apimapvar[$kstripped]);
        }
        return $q;
    }

    $klen = strlen($key);

    foreach ($apimapvar as $akey => $qs) {
        if (empty($qs)) {
            continue;
        }
        $alen = strlen($akey);

        // 2. DOCX key is a suffix of API key  ("question 1: who pays the farmer?" → "who pays the farmer?")
        if ($alen > $klen + 2 && substr($akey, $alen - $klen) === $key) {
            $q = array_shift($apimapvar[$akey]);
            if (empty($apimapvar[$akey])) {
                unset($apimapvar[$akey]);
            }
            return $q;
        }

        // 3. API key is a suffix of DOCX key  ("stage 1: who is involved?" → "who is involved?")
        if ($klen > $alen + 2 && substr($key, $klen - $alen) === $akey) {
            $q = array_shift($apimapvar[$akey]);
            if (empty($apimapvar[$akey])) {
                unset($apimapvar[$akey]);
            }
            return $q;
        }

        // 4. API key stripped of trailing punctuation matches DOCX key
        $astripped = rtrim($akey, ':?.! ');
        if ($astripped !== $akey && $astripped === $key) {
            $q = array_shift($apimapvar[$akey]);
            if (empty($apimapvar[$akey])) {
                unset($apimapvar[$akey]);
            }
            return $q;
        }

        // 5. API key is a PREFIX of DOCX key
        // e.g. DOCX "who is involved in this process?" matches API "who is involved"
        if ($alen > 4 && $klen > $alen + 2 && substr($key, 0, $alen) === $akey) {
            $q = array_shift($apimapvar[$akey]);
            if (empty($apimapvar[$akey])) {
                unset($apimapvar[$akey]);
            }
            return $q;
        }

        // 6. DOCX key is a PREFIX of API key
        // e.g. DOCX "list the main hazards" matches API "list the main hazards and explain each"
        if ($klen > 4 && $alen > $klen + 2 && substr($akey, 0, $klen) === $key) {
            $q = array_shift($apimapvar[$akey]);
            if (empty($apimapvar[$akey])) {
                unset($apimapvar[$akey]);
            }
            return $q;
        }
    }

    // 7. Jaccard word-overlap >= 0.70 (last resort; requires ≥ 5 words each side).
    // Catches paraphrased questions where neither string is a sub/superstring of
    // the other but they share most content words.
    $docxwords = array_values(array_filter(preg_split('/\s+/', $key)));
    if (count($docxwords) >= 5) {
        $bestscore = 0.0;
        $bestmatch = null;
        $bestakey  = '';
        foreach ($apimapvar as $akey => $qs) {
            if (empty($qs)) {
                continue;
            }
            $apiwords = array_values(array_filter(preg_split('/\s+/', $akey)));
            if (count($apiwords) < 5) {
                continue;
            }
            $intersection = count(array_intersect($docxwords, $apiwords));
            $unioncount  = count(array_unique(array_merge($docxwords, $apiwords)));
            if ($unioncount === 0) {
                continue;
            }
            $score = $intersection / $unioncount;
            if ($score >= 0.70 && $score > $bestscore) {
                $bestscore = $score;
                $bestmatch = $qs[0];
                $bestakey  = $akey;
            }
        }
        if ($bestmatch !== null) {
            array_shift($apimapvar[$bestakey]);
            if (empty($apimapvar[$bestakey])) {
                unset($apimapvar[$bestakey]);
            }
            return $bestmatch;
        }
    }

    return null;
}

/**
 * Remove an API question from every key of the multi-map once it has been placed.
 *
 * Each question is filed under its question text and, when different, its label, so taking it under one key
 * must also drop it from the other, or it is placed a second time (by a later block or the safety net).
 *
 * @param array $apimap Multi-map: normalised_text => [API question, ...]
 * @param array $q The placed question (carries its position in '__swidx')
 */
function smartworkbook_consume(array &$apimap, array $q): void {
    if (!isset($q['__swidx'])) {
        return;
    }
    foreach ($apimap as $akey => $qs) {
        $apimap[$akey] = array_values(array_filter($qs, function ($other) use ($q) {
            return ($other['__swidx'] ?? null) !== $q['__swidx'];
        }));
        if (empty($apimap[$akey])) {
            unset($apimap[$akey]);
        }
    }
}

/**
 * Extract embedded images from a single table cell.
 * Handles both DrawingML (a:blip) and VML (v:imagedata).
 *
 * @param DOMElement $tc       The <w:tc> element.
 * @param DOMXPath   $xpath    Configured XPath.
 * @param array      $imgmap  rId => data-URI string.
 * @return array  List of ['rid'=>string,'src'=>string].
 */
function smartworkbook_cell_images(DOMElement $tc, DOMXPath $xpath, array $imgmap): array {
    $cellimages = [];
    foreach ($xpath->query('.//*[local-name()="blip"]', $tc) as $blip) {
        $rid = '';
        foreach ($blip->attributes as $battr) {
            if ($battr->localName === 'embed' || $battr->localName === 'link') {
                $rid = $battr->value;
                break;
            }
        }
        if ($rid && isset($imgmap[$rid]) && !in_array($rid, array_column($cellimages, 'rid'))) {
            $cellimages[] = ['rid' => $rid, 'src' => $imgmap[$rid]];
        }
    }
    foreach ($xpath->query('.//*[local-name()="imagedata"]', $tc) as $vml) {
        $rid = '';
        foreach ($vml->attributes as $vattr) {
            if ($vattr->localName === 'id') {
                $rid = $vattr->value;
                break;
            }
        }
        if ($rid && isset($imgmap[$rid]) && !in_array($rid, array_column($cellimages, 'rid'))) {
            $cellimages[] = ['rid' => $rid, 'src' => $imgmap[$rid]];
        }
    }
    return $cellimages;
}

/**
 * Extract embedded images from a single body-level paragraph element.
 * Handles both DrawingML (a:blip) and VML (v:imagedata).
 * Mirrors smartworkbook_cell_images() but operates on a w:p element
 * instead of a w:tc, enabling image extraction from body paragraphs
 * that live outside tables.
 *
 * @param DOMElement $p       The <w:p> element.
 * @param DOMXPath   $xpath   Configured XPath with namespaces registered.
 * @param array      $imgmap rId => data-URI string.
 * @return array  List of ['rid'=>string,'src'=>string].
 */
function smartworkbook_para_images(DOMElement $p, DOMXPath $xpath, array $imgmap): array {
    $images = [];
    foreach ($xpath->query('.//*[local-name()="blip"]', $p) as $blip) {
        $rid = '';
        foreach ($blip->attributes as $battr) {
            if ($battr->localName === 'embed' || $battr->localName === 'link') {
                $rid = $battr->value;
                break;
            }
        }
        if ($rid && isset($imgmap[$rid]) && !in_array($rid, array_column($images, 'rid'))) {
            $images[] = ['rid' => $rid, 'src' => $imgmap[$rid]];
        }
    }
    foreach ($xpath->query('.//*[local-name()="imagedata"]', $p) as $vml) {
        $rid = '';
        foreach ($vml->attributes as $vattr) {
            if ($vattr->localName === 'id') {
                $rid = $vattr->value;
                break;
            }
        }
        if ($rid && isset($imgmap[$rid]) && !in_array($rid, array_column($images, 'rid'))) {
            $images[] = ['rid' => $rid, 'src' => $imgmap[$rid]];
        }
    }
    return $images;
}

/**
 * Decide whether a <w:tbl> is a "data table" that should be rendered as a
 * full HTML <table> (preserving layout, merges, padding, widths) rather than
 * walked cell-by-cell as a transparent layout container.
 *
 * A table is flagged as a data table when it meets ANY one of:
 *   • Any cell has w:gridSpan > 1   (horizontal cell merge)
 *   • Any cell has w:vMerge         (vertical  cell merge)
 *   • Any row has 3 or more cells   (multi-column content/comparison table)
 *   • The table or any cell has explicit border declarations
 *
 * Two-column TEACHER/STUDENT wrapper tables (2 cells/row, no merges, no
 * borders) are NOT flagged and fall through to recursive cell-by-cell walk.
 *
 * @param DOMElement $tbl
 * @param DOMXPath $xpath
 * @return bool
 */
function smartworkbook_is_data_table(DOMElement $tbl, DOMXPath $xpath): bool {
    // STRUCTURAL SIGNAL REFERENCE
    // Confirmed by XML inspection of real Food Tech Year 9/10 RTO workbooks:
    //
    // CONTENT CARDS  (recipe cards, intro/title cards, topic header cards):
    // First row → exactly 1 <w:tc> element, coloured fill.
    // The full-width coloured row spans all columns as a title header.
    // These must render as HTML to preserve their visual card layout.
    // e.g. Recipe Table 2: Row 1 = 1 cell, fill=DAECD0 (green).
    //
    // Q&A LAYOUT WRAPPERS  (TEACHER/STUDENT stage tables, question tables):
    // First row → 2 <w:tc> elements: coloured label cell | white response cell.
    // These must be WALKED to emit section badges and question para blocks.
    // e.g. Stage tables: Row 1 = Cell1(DAECD0) | Cell2(white, questions).
    //
    // The first-row cell-count is the single most reliable separator between
    // these two table classes in Australian RTO workbook DOCX files.

    // Rule 0: Content-card detection
    // First row has exactly 1 <w:tc> AND it is coloured → full-width header
    // card → render as HTML (preserves recipe card / intro card layout).
    $whitefills = ['FFFFFF', 'F2F2F2', 'F3F3F3', 'EEEEEE', 'EDEDED',
                    'E7E6E6', 'D9D9D9', 'BFBFBF', 'AUTO', ''];
    $firstrow = null;
    foreach ($xpath->query('w:tr', $tbl) as $r) {
        $firstrow = $r;
        break;
    }
    if ($firstrow !== null) {
        $firstcells = $xpath->query('w:tc', $firstrow);
        if ($firstcells->length === 1) {
            $fn = $xpath->query('w:tcPr/w:shd/@w:fill', $firstcells->item(0));
            $fv = ($fn && $fn->length > 0) ? strtoupper(trim($fn->item(0)->nodeValue)) : '';
            if (
                $fv !== '' && !in_array($fv, $whitefills, true) &&
                preg_match('/^[0-9A-F]{6}$/', $fv)
            ) {
                return true; // Coloured full-width header → content card → HTML.
            }
        }
    }

    // Rule 1: rowspan (w:vMerge) → data table
    // Rubrics and comparison matrices use vertical cell merges; layout tables don't.
    if ($xpath->query('w:tr/w:tc/w:tcPr/w:vMerge', $tbl)->length > 0) {
        return true;
    }

    // Rule 2: 3+ physical <w:tc> elements in any row → data table
    // Genuine comparison tables (4-col rubrics, scaling worksheets) always have
    // 3+ independent cell elements per row. Layout tables have ≤ 2 even when
    // the logical column count is higher due to gridSpan.
    foreach ($xpath->query('w:tr', $tbl) as $tr) {
        if ($xpath->query('w:tc', $tr)->length >= 3) {
            return true;
        }
    }

    // Rule 3: nested <w:tbl> in any cell → layout wrapper
    // Outer TEACHER/STUDENT frame tables nest inner tables inside their white cells.
    if ($xpath->query('w:tr/w:tc/w:tbl', $tbl)->length > 0) {
        return false;
    }

    // Rule 4 (default): walk
    // 2-col stage grids, Q&A tables, student response tables, anything else
    // that doesn't match a genuine data-table or content-card signal above.
    return false;
}

/**
 * Render a <w:tbl> as an HTML <table> string with full fidelity.
 *
 * Handles:
 *   colspan   — w:gridSpan
 *   rowspan   — w:vMerge (restart / continue) — two-pass algorithm
 *   cell bg   — w:shd w:fill; auto-inverts text colour for dark fills
 *   padding   — w:tcMar top/bottom/left/right (twips ÷ 15 ≈ px)
 *   widths    — w:tblGrid gridCol + w:tcW proportional percentages
 *   alignment — w:jc on first paragraph in cell
 *   content   — para_html per paragraph; embedded images
 *   headers   — first row where ALL cells are coloured → <thead> / <th>
 *
 * @param DOMElement $tbl
 * @param DOMXPath $xpath
 * @param array $imgmap
 * @return string
 */
function smartworkbook_table_to_html(
    DOMElement $tbl,
    DOMXPath $xpath,
    array $imgmap
): string {
    // Grid column widths.
    $gridcolwidths = [];
    foreach ($xpath->query('w:tblGrid/w:gridCol/@w:w', $tbl) as $gw) {
        $gridcolwidths[] = (int)$gw->nodeValue;
    }
    $tbltotalw = array_sum($gridcolwidths);

    // Pass 1: collect raw cell data.
    $rawrows = [];
    foreach ($xpath->query('w:tr', $tbl) as $tr) {
        $cells = [];
        foreach ($xpath->query('w:tc', $tr) as $tc) {
            // Colspan.
            $gsq    = $xpath->query('w:tcPr/w:gridSpan/@w:val', $tc);
            $colspan = ($gsq->length > 0) ? max(1, (int)$gsq->item(0)->nodeValue) : 1;

            // VMerge is one of none, start or continue.
            $vmq   = $xpath->query('w:tcPr/w:vMerge', $tc);
            $vmerge = 'none';
            if ($vmq->length > 0) {
                $vmval = '';
                foreach ($vmq->item(0)->attributes as $a) {
                    if ($a->localName === 'val') {
                        $vmval = $a->value;
                        break;
                    }
                }
                $vmerge = ($vmval === 'restart') ? 'start' : 'continue';
            }

            // Cell background fill.
            $fill = '';
            $shdq = $xpath->query('w:tcPr/w:shd/@w:fill', $tc);
            if ($shdq->length > 0) {
                $fv = strtoupper(trim($shdq->item(0)->nodeValue));
                if (
                    preg_match('/^[0-9A-F]{6}$/', $fv) &&
                    !in_array($fv, ['FFFFFF', 'AUTO', 'F2F2F2', 'F3F3F3', 'EEEEEE', 'EDEDED', '000000'])
                ) {
                    $fill = $fv;
                }
            }

            // Cell padding (twips ÷ 15 ≈ px, minimum 2 px).
            $pad = ['top' => 4, 'bottom' => 4, 'left' => 8, 'right' => 8];
            foreach (['top', 'bottom', 'left', 'right'] as $side) {
                $pq = $xpath->query('w:tcPr/w:tcMar/w:' . $side . '/@w:w', $tc);
                if ($pq->length > 0) {
                    $pad[$side] = max(2, (int)round((int)$pq->item(0)->nodeValue / 15));
                }
            }

            // Text alignment from first paragraph.
            $align = 'left';
            $jcq  = $xpath->query('w:p/w:pPr/w:jc/@w:val', $tc);
            if ($jcq->length > 0) {
                $jcv = $jcq->item(0)->nodeValue;
                if ($jcv === 'center') {
                    $align = 'center';
                } else if ($jcv === 'right') {
                    $align = 'right';
                }
            }

            // Cell content.
            $parts = [];
            foreach ($xpath->query('w:p', $tc) as $p) {
                $ph = smartworkbook_para_html($p, $xpath);
                if ($ph !== '') {
                    $parts[] = $ph;
                } else {
                    $pt = smartworkbook_para_text($p, $xpath);
                    if ($pt !== '') {
                        $parts[] = htmlspecialchars($pt, ENT_QUOTES | ENT_HTML5);
                    }
                }
            }
            foreach (smartworkbook_cell_images($tc, $xpath, $imgmap) as $cimg) {
                $parts[] = '<img src="' . htmlspecialchars($cimg['src'], ENT_QUOTES | ENT_HTML5)
                         . '" style="max-width:100%;height:auto;" alt="">';
            }

            $cells[] = [
                'colspan'  => $colspan,
                'vmerge'   => $vmerge,
                'fill'     => $fill,
                'pad'      => $pad,
                'align'    => $align,
                'html'     => implode('<br>', array_filter($parts, function ($x) {
                    return $x !== '';
                })),
                'grid_col' => 0,
                'rowspan'  => 1,
                'skip'     => false,
            ];
        }
        $rawrows[] = $cells;
    }

    if (empty($rawrows)) {
        return '';
    }
    $nrows = count($rawrows);

    // Pass 2a: compute grid column positions
    // In OOXML every row (including rows with vMerge=continue) contains ALL
    // physical <w:tc> elements. grid_col is simply the cumulative sum of
    // colspan values of preceding cells in the same row.
    for ($ri = 0; $ri < $nrows; $ri++) {
        $cp = 0;
        $cnt = count($rawrows[$ri]);
        for ($ci = 0; $ci < $cnt; $ci++) {
            $rawrows[$ri][$ci]['grid_col'] = $cp;
            $cp += $rawrows[$ri][$ci]['colspan'];
        }
    }

    // Pass 2b: compute rowspan for vMerge=start cells
    // For each start cell, scan downward rows at the same grid_col.
    // Mark each found continuation cell as skip=true.
    for ($ri = 0; $ri < $nrows; $ri++) {
        $cnt = count($rawrows[$ri]);
        for ($ci = 0; $ci < $cnt; $ci++) {
            if ($rawrows[$ri][$ci]['vmerge'] !== 'start') {
                continue;
            }
            $startcol = $rawrows[$ri][$ci]['grid_col'];
            $rs = 1;
            for ($rj = $ri + 1; $rj < $nrows; $rj++) {
                $found = false;
                $cntj = count($rawrows[$rj]);
                for ($cj = 0; $cj < $cntj; $cj++) {
                    if (
                        $rawrows[$rj][$cj]['grid_col'] === $startcol &&
                        $rawrows[$rj][$cj]['vmerge'] === 'continue'
                    ) {
                        $rawrows[$rj][$cj]['skip'] = true;
                        $rs++;
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    break;
                }
            }
            $rawrows[$ri][$ci]['rowspan'] = $rs;
        }
    }

    // Detect header row.
    $firstrowheader = false;
    if (!empty($rawrows[0])) {
        $allcol = true;
        foreach ($rawrows[0] as $c) {
            if (empty($c['fill'])) {
                $allcol = false;
                break;
            }
        }
        $firstrowheader = $allcol;
    }

    // Render HTML.
    $html  = '<div class="sw-docx-table-wrap">';
    $html .= '<table class="sw-docx-table">';

    for ($ri = 0; $ri < $nrows; $ri++) {
        if ($ri === 0 && $firstrowheader) {
            $html .= '<thead>';
        } else if ($ri === 1 && $firstrowheader) {
            $html .= '<tbody>';
        } else if ($ri === 0) {
            $html .= '<tbody>';
        }

        $html .= '<tr>';

        foreach ($rawrows[$ri] as $cell) {
            if ($cell['skip']) {
                continue;
            }

            $tag = ($ri === 0 && $firstrowheader) ? 'th' : 'td';
            $cs  = $cell['colspan'] > 1 ? ' colspan="' . $cell['colspan'] . '"' : '';
            $rsv = $cell['rowspan'];
            $rs  = $rsv > 1 ? ' rowspan="' . $rsv . '"' : '';

            // Build inline style.
            $p = $cell['pad'];
            $style  = 'padding:' . $p['top'] . 'px ' . $p['right'] . 'px ' . $p['bottom'] . 'px ' . $p['left'] . 'px;';
            $style .= 'text-align:' . $cell['align'] . ';';
            $style .= 'vertical-align:top;';
            $style .= 'border:1px solid #d1d5db;';

            if (!empty($cell['fill'])) {
                $style .= 'background-color:#' . $cell['fill'] . ';';
                // Compute relative luminance — invert text colour for dark fills.
                $r = hexdec(substr($cell['fill'], 0, 2));
                $g = hexdec(substr($cell['fill'], 2, 2));
                $b = hexdec(substr($cell['fill'], 4, 2));
                if ((0.299 * $r + 0.587 * $g + 0.114 * $b) < 128) {
                    $style .= 'color:#ffffff;';
                }
            }

            // Column width as percentage (span cols across gridSpan).
            if ($tbltotalw > 0 && !empty($gridcolwidths)) {
                $w = 0;
                for ($s = 0; $s < $cell['colspan']; $s++) {
                    $gc = $cell['grid_col'] + $s;
                    if (isset($gridcolwidths[$gc])) {
                        $w += $gridcolwidths[$gc];
                    }
                }
                if ($w > 0) {
                    $style .= 'width:' . round($w / $tbltotalw * 100, 1) . '%;';
                }
            }

            $html .= '<' . $tag . $cs . $rs . ' style="' . htmlspecialchars($style, ENT_QUOTES | ENT_HTML5) . '">';
            $html .= $cell['html'];
            $html .= '</' . $tag . '>';
        }

        $html .= '</tr>';
        if ($ri === 0 && $firstrowheader) {
            $html .= '</thead>';
        }
        if ($ri === $nrows - 1) {
            $html .= '</tbody>';
        }
    }

    $html .= '</table></div>';
    return $html;
}

/**
 * Recursively walk a single <w:tbl> element, appending content blocks.
 *
 * ROOT CAUSE FIX: The original parser used a flat w:tbl/w:tr/w:tc/w:p fallback
 * when a cell had no direct <w:p> children. That stripped ALL coloured-cell
 * detection from nested tables and silently discarded content beyond 1 nesting
 * level. This function replaces that flat query with a proper recursive descent:
 *
 *   white outer cell (no direct <w:p>) + nested <w:tbl> children
 *     → recurse into each nested table with full coloured-cell detection
 *
 * This correctly handles:
 *   • Coloured section-header cells at ANY nesting depth
 *   • Multi-level nesting (outer → inner → inner-inner)
 *   • Two-column TEACHER/STUDENT layouts where content lives inside inner tables
 *
 * @param DOMElement $tbl      The <w:tbl> to process.
 * @param DOMXPath   $xpath    Configured XPath with 'w' namespace.
 * @param array      $blocks  Output array to append blocks into.
 * @param array      $imgmap  rId → data-URI.
 * @param array      $relmap  rId → relationship info.
 * @param int        $depth    Current recursion depth (safety cap 8).
 */
function smartworkbook_walk_table(
    DOMElement $tbl,
    DOMXPath $xpath,
    array &$blocks,
    array $imgmap,
    array $relmap,
    int $depth = 0
): void {
    if ($depth > 8) {
        return; // Safety cap against infinite recursion in malformed DOCX.
    }

    // Data table fast-path
    // If this table has 3+ columns, merged cells, or explicit borders it is
    // a content/data table (comparison table, rubric, task grid, etc.).
    // Render it as a full HTML <table> — preserving colspan, rowspan, cell
    // padding/widths/alignment/colours — and emit as a single 'html' block
    // (becomes a dochtml display row in the workbook).
    // Two-column TEACHER/STUDENT wrapper tables pass straight through here.
    if (smartworkbook_is_data_table($tbl, $xpath)) {
        $tablehtml = smartworkbook_table_to_html($tbl, $xpath, $imgmap);
        if ($tablehtml !== '') {
            $blocks[] = [
                'type' => 'html',
                'text' => '[table]',
                'html' => $tablehtml,
            ];
        }
        return;
    }

    // Sum column widths (twips) for percentage calculations.
    $tbltotalw = 0;
    foreach ($xpath->query('w:tblGrid/w:gridCol/@w:w', $tbl) as $gw) {
        $tbltotalw += (int) $gw->nodeValue;
    }

    foreach ($xpath->query('w:tr', $tbl) as $tr) {
        foreach ($xpath->query('w:tc', $tr) as $tc) {
            // Background fill detection.
            $fill = '';
            $fillnodes = $xpath->query('w:tcPr/w:shd/@w:fill', $tc);
            if ($fillnodes->length > 0) {
                $fill = strtoupper(trim($fillnodes->item(0)->nodeValue));
            }
            $iscolored = (
                $fill !== '' &&
                $fill !== 'AUTO' &&
                preg_match('/^[0-9A-F]{6}$/', $fill) &&
                !in_array($fill, ['FFFFFF', 'F2F2F2', 'F3F3F3', 'EEEEEE', 'EDEDED'])
            );

            // Column width.
            $tcwnodes    = $xpath->query('w:tcPr/w:tcW/@w:w', $tc);
            $cellwtwips = ($tcwnodes->length > 0) ? (int) $tcwnodes->item(0)->nodeValue : 0;
            $cellwpct   = ($tbltotalw > 0 && $cellwtwips > 0)
                ? round($cellwtwips / $tbltotalw * 100, 1)
                : 0;

            // Direct paragraph extraction.
            $cellparas      = [];
            $cellparashtml = [];
            foreach ($xpath->query('w:p', $tc) as $p) {
                $text = smartworkbook_para_text($p, $xpath);
                if ($text !== '') {
                    $cellparas[]      = $text;
                    $cellparashtml[] = smartworkbook_para_html($p, $xpath)
                        ?: htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);
                }
            }

            // No direct paragraphs → check for nested tables
            // KEY FIX: if this is a WHITE cell with nested w:tbl children and no
            // direct w:p, we RECURSE into each nested table (preserving coloured-cell
            // detection at every depth) instead of doing the old flat
            // w:tbl/w:tr/w:tc/w:p query which silently discarded coloured headers.
            $nestedtbls = $xpath->query('w:tbl', $tc);
            if (empty($cellparas) && $nestedtbls->length > 0) {
                if (!$iscolored) {
                    // White cell: recurse into every direct nested table.
                    foreach ($nestedtbls as $nestedtbl) {
                        smartworkbook_walk_table(
                            $nestedtbl,
                            $xpath,
                            $blocks,
                            $imgmap,
                            $relmap,
                            $depth + 1
                        );
                    }
                    // Emit any images embedded in this outer cell.
                    foreach (smartworkbook_cell_images($tc, $xpath, $imgmap) as $cimg) {
                        $blocks[] = ['type' => 'image', 'src' => $cimg['src']];
                    }
                    continue; // Cell fully handled via recursion.
                } else {
                    // Coloured cell with no direct paragraphs: recover badge title
                    // text from 1 level of nesting (rare edge case).
                    $seen = [];
                    $dp = [];
                    $dh = [];
                    foreach ($xpath->query('w:tbl/w:tr/w:tc/w:p', $tc) as $p) {
                        $text = smartworkbook_para_text($p, $xpath);
                        if ($text !== '' && !in_array($text, $seen, true)) {
                            $seen[] = $text;
                            $dp[]   = $text;
                            $dh[]   = smartworkbook_para_html($p, $xpath)
                                ?: htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);
                        }
                    }
                    $cellparas = $dp;
                    $cellparashtml = $dh;
                }
            }

            // Image extraction.
            $cellimages = smartworkbook_cell_images($tc, $xpath, $imgmap);

            if (empty($cellparas) && empty($cellimages)) {
                continue;
            }

            if ($iscolored) {
                // Coloured cell → section-header HTML block with icon badge.
                $titlehtml = $cellparashtml[0]
                    ?? htmlspecialchars($cellparas[0], ENT_QUOTES | ENT_HTML5);
                $subhtml = '';
                if (count($cellparashtml) > 1) {
                    $subhtml = '<span class="sw-section-sub"> &mdash; '
                        . implode(' &mdash; ', array_slice($cellparashtml, 1))
                        . '</span>';
                }
                $sectype = smartworkbook_section_type($cellparas[0]);
                $secsvg  = smartworkbook_section_svg($sectype);
                $badgestyle = 'background-color:#' . $fill . ';';
                $outerstyle = ($cellwpct > 0) ? ' style="width:' . $cellwpct . '%;"' : '';

                $blocks[] = [
                    'type' => 'html',
                    'text' => implode(' — ', $cellparas),
                    'html' => '<div class="sw-section-block" data-swtype="'
                        . htmlspecialchars($sectype, ENT_QUOTES | ENT_HTML5) . '"' . $outerstyle . '>'
                            . '<div class="sw-section-badge" data-swtype="'
                            . htmlspecialchars($sectype, ENT_QUOTES | ENT_HTML5) . '" style="' . $badgestyle . '">'
                            . '<span class="sw-section-icon">' . $secsvg . '</span>'
                            . '<span class="sw-section-title-text"><strong>' . $titlehtml . '</strong>' . $subhtml . '</span>'
                            . '</div>'
                            . '</div>',
                ];
            } else {
                // White/uncoloured cell: first collect YouTube hyperlinks.
                $hlyoutube = [];
                foreach ($xpath->query('.//w:hyperlink', $tc) as $hlnode) {
                    $hrid = '';
                    foreach ($hlnode->attributes as $hattr) {
                        if ($hattr->localName === 'id') {
                            $hrid = $hattr->value;
                            break;
                        }
                    }
                    if ($hrid && isset($relmap[$hrid])) {
                        $hurl = $relmap[$hrid]['target'];
                        if (preg_match('/youtube\.com|youtu\.be/', $hurl) && !in_array($hurl, $hlyoutube)) {
                            $hlyoutube[] = $hurl;
                        }
                    }
                }
                foreach ($hlyoutube as $yurl) {
                    $blocks[] = ['type' => 'video', 'url' => $yurl];
                }
                foreach ($cellparas as $text) {
                    if (
                        empty($hlyoutube) && preg_match(
                            '/(https?:\/\/(?:www\.)?(?:youtube\.com\/(?:watch\?(?:[^&\s]*&)*v=|embed\/)|' .
                                'youtu\.be\/)[A-Za-z0-9_\-]{11}[^\s]*)/',
                            $text,
                            $ym
                        )
                    ) {
                        $blocks[] = ['type' => 'video', 'url' => trim($ym[1])];
                    } else {
                        $blocks[] = ['type' => 'para', 'text' => $text];
                    }
                }
                foreach ($cellimages as $cimg) {
                    $blocks[] = ['type' => 'image', 'src' => $cimg['src']];
                }
            }
        }
    }
}

/**
 * Extract document content blocks from a base64-encoded DOCX file.
 *
 * Walks w:body direct children in document order:
 *   w:p  → plain text 'para' item (no global deduplication)
 *   w:tbl → per-row, per-cell:
 *       coloured cell (fill != FFFFFF/AUTO) → 'html' section-header block
 *       white/uncoloured cell               → individual 'para' items
 *
 * Returns null on any failure so callers can fall back gracefully.
 *
 * @param string $base64  Raw base64 string (no data-URI prefix).
 * @return array|null
 */
function smartworkbook_docx_blocks(string $base64): ?array {
    if (!class_exists('ZipArchive')) {
        return null;
    }

    $bytes = base64_decode($base64, true);
    if ($bytes === false || strlen($bytes) < 4) {
        return null;
    }

    // Per-request temp dir is removed automatically at shutdown (no /tmp leak).
    $tmp = make_request_directory() . '/upload.docx';
    if (file_put_contents($tmp, $bytes) === false) {
        return null;
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        return null;
    }
    // Guard against zip bombs: refuse an unreasonably large document.xml.
    $docstat = $zip->statName('word/document.xml');
    if (!$docstat || $docstat['size'] > 50 * 1024 * 1024) {
        $zip->close();
        @unlink($tmp);
        return null;
    }
    $xml = $zip->getFromName('word/document.xml');

    // Parse relationships file to map rId → media path / URL.
    $relmap = [];
    $relsxml = $zip->getFromName('word/_rels/document.xml.rels');
    if ($relsxml) {
        $relsdom = new DOMDocument();
        if (@$relsdom->loadXML($relsxml, LIBXML_NONET)) {
            foreach ($relsdom->getElementsByTagName('Relationship') as $relnode) {
                $rid    = $relnode->getAttribute('Id');
                $rtype  = $relnode->getAttribute('Type');
                $rtgt   = $relnode->getAttribute('Target');
                $relmap[$rid] = ['type' => $rtype, 'target' => $rtgt];
            }
        }
    }

    // Pre-extract web-compatible images (PNG/JPG/GIF/WebP).
    // Skip EMF/WMF (Windows metafiles — not renderable in browsers).
    $imgmap = []; // RId => data URI string.
    foreach ($relmap as $rid => $info) {
        if (strpos($info['type'], '/image') === false) {
            continue;
        }
        $ext = strtolower(pathinfo($info['target'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'])) {
            continue;
        }
        $ipath = 'word/' . ltrim(str_replace('../', '', $info['target']), '/');
        $ibytes = $zip->getFromName($ipath);
        if ($ibytes === false || strlen($ibytes) > 4 * 1024 * 1024) {
            continue;
        } // skip >4 MB
        $imime = ($ext === 'jpg' || $ext === 'jpeg') ? 'image/jpeg' : 'image/' . $ext;
        $imgmap[$rid] = 'data:' . $imime . ';base64,' . base64_encode($ibytes);
    }

    $zip->close();
    @unlink($tmp);

    if (!$xml) {
        return null;
    }

    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml, LIBXML_NONET)) {
        return null;
    }

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

    // Locate w:body.
    $bodylist = $xpath->query('/w:document/w:body');
    if (!$bodylist || $bodylist->length === 0) {
        $bodylist = $xpath->query('//w:body');
    }
    if (!$bodylist || $bodylist->length === 0) {
        return null;
    }
    $body = $bodylist->item(0);

    $blocks = [];

    foreach ($body->childNodes as $node) {
        if (!($node instanceof DOMElement)) {
            continue;
        }
        $local = $node->localName;

        if ($local === 'p') {
            // Body-level paragraph — images and YouTube first, then matchable text.

            // 1. Extract embedded images (DrawingML + VML) directly in this paragraph.
            foreach (smartworkbook_para_images($node, $xpath, $imgmap) as $pimg) {
                $blocks[] = ['type' => 'image', 'src' => $pimg['src']];
            }

            // 2. Detect YouTube hyperlinks inside w:hyperlink elements.
            $ytfound = false;
            foreach ($xpath->query('.//w:hyperlink', $node) as $hlnode) {
                $hrid = '';
                foreach ($hlnode->attributes as $hattr) {
                    if ($hattr->localName === 'id') {
                        $hrid = $hattr->value;
                        break;
                    }
                }
                if ($hrid && isset($relmap[$hrid])) {
                    $hurl = $relmap[$hrid]['target'];
                    if (preg_match('/youtube\.com|youtu\.be/', $hurl)) {
                        $blocks[] = ['type' => 'video', 'url' => $hurl];
                        $ytfound = true;
                    }
                }
            }

            if (!$ytfound) {
                $text = smartworkbook_para_text($node, $xpath);

                // 3. Skip very short artifacts (single bullets, lone numbers,
                // numbering glyphs like "1." or "•") that would otherwise
                // become orphan 'heading' rows after the fuzzy match fails.
                if (strlen($text) < 3) {
                    // Discard whitespace-only or punctuation-only paragraphs.
                    $text = '';
                } else if (
                    preg_match(
                        '/(https?:\/\/(?:www\.)?(?:youtube\.com\/(?:watch\?(?:[^&\s]*&)*v=|embed\/)|' .
                            'youtu\.be\/)[A-Za-z0-9_\-]{11}[^\s]*)/',
                        $text,
                        $ym
                    )
                ) {
                    // 4. Bare YouTube URL written as plain text (no hyperlink element).
                    $blocks[] = ['type' => 'video', 'url' => trim($ym[1])];
                } else if ($text !== '') {
                    // 5. Normal matchable paragraph.
                    // Capture rich HTML alongside plain text so that unmatched
                    // paragraphs that become 'heading' qtypes retain their
                    // Word formatting (bold labels, italic notes, coloured text).
                    $html = smartworkbook_para_html($node, $xpath);
                    $blocks[] = ['type' => 'para', 'text' => $text, 'html' => $html ?: ''];
                }
            }
        } else if ($local === 'tbl') {
            // Delegate to the recursive table walker.
            // This replaces the old flat one-level-deep approach and correctly
            // handles coloured section-header cells at ANY nesting depth, as well
            // as multi-level nesting (e.g. two-column TEACHER/STUDENT outer table
            // whose white cells each contain inner tables with their own coloured headers).
            smartworkbook_walk_table($node, $xpath, $blocks, $imgmap, $relmap, 0);
        }
    }

    return $blocks ?: null;
}

// Each action calls require_login($cm->course, false, $cm, false, true) right after
// loading its course module, so hidden/restricted activities, suspended enrolments and
// course visibility are enforced (under AJAX_SCRIPT failures are returned as JSON).
if (!isloggedin() || isguestuser()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated. Please reload the page.']);
    exit;
}

require_sesskey();

$action = required_param('action', PARAM_ALPHANUMEXT);

header('Content-Type: application/json');

switch ($action) {
    // Student: auto-save a single answer.
    case 'save_response':
        $cmid       = required_param('cmid', PARAM_INT);
        $questionid = required_param('questionid', PARAM_INT);
        // Free-form rich text/HTML, escaped or format_text()d on output.
        $answer     = optional_param('answer', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:submit', $context);

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        if ($workbook->status !== 'published') {
            echo json_encode(['success' => false, 'error' => 'not_published']);
            break;
        }

        // Reject saves on already-submitted workbooks.
        $submission = $DB->get_record('smartworkbook_submission', [
            'workbookid' => $workbook->id, 'userid' => $USER->id]);
        if ($submission && in_array($submission->status, ['submitted', 'ai_marked', 'grades_released'])) {
            echo json_encode(['success' => false, 'error' => 'already_submitted']);
            break;
        }

        $q = $DB->get_record('smartworkbook_question', ['id' => $questionid, 'workbookid' => $workbook->id], '*', MUST_EXIST);

        // In re-answer mode only the questions the teacher flagged may be changed.
        if (
            $submission && $submission->status === 'reanswer'
                && !$DB->record_exists(
                    'smartworkbook_mark',
                    ['submissionid' => $submission->id, 'questionid' => $questionid, 'status' => 'reanswer']
                )
        ) {
            echo json_encode(['success' => false, 'error' => 'question_locked']);
            break;
        }

        $now = time();
        $existing = $DB->get_record('smartworkbook_response', ['questionid' => $questionid, 'userid' => $USER->id]);
        if (!$existing) {
            try {
                $DB->insert_record('smartworkbook_response', (object)[
                    'workbookid'   => $workbook->id,
                    'questionid'   => $questionid,
                    'userid'       => $USER->id,
                    'responsetext' => $answer,
                    'timecreated'  => $now,
                    'timemodified' => $now,
                ]);
            } catch (dml_write_exception $e) {
                // Concurrent autosave inserted the same (questionid, userid) first: update it instead.
                $existing = $DB->get_record(
                    'smartworkbook_response',
                    ['questionid' => $questionid, 'userid' => $USER->id],
                    '*',
                    MUST_EXIST
                );
            }
        }
        if ($existing) {
            $existing->responsetext  = $answer;
            $existing->timemodified  = $now;
            $DB->update_record('smartworkbook_response', $existing);
        }

        echo json_encode(['success' => true]);
        break;

    // Student: submit workbook.
    case 'submit':
        $cmid = required_param('cmid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:submit', $context);

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        if ($workbook->status !== 'published') {
            echo json_encode(['success' => false, 'error' => get_string('error_notpublished', 'smartworkbook')]);
            break;
        }

        $existing = $DB->get_record('smartworkbook_submission', [
            'workbookid' => $workbook->id, 'userid' => $USER->id]);
        if ($existing && in_array($existing->status, ['submitted', 'ai_marked', 'grades_released'])) {
            echo json_encode(['success' => false, 'error' => get_string('error_alreadysubmitted', 'smartworkbook')]);
            break;
        }

        $now = time();
        if ($existing) {
            // When resubmitting from re-answer mode, clear marks for the flagged questions
            // so they are re-sent to AI marking on the next ai_mark call.
            if ($existing->status === 'reanswer') {
                $DB->delete_records_select(
                    'smartworkbook_mark',
                    'submissionid = ? AND status = ?',
                    [$existing->id, 'reanswer']
                );
            }
            $existing->status        = 'submitted';
            $existing->timesubmitted = $now;
            $existing->timemodified  = $now;
            $DB->update_record('smartworkbook_submission', $existing);
        } else {
            $rec = (object)[
                'workbookid'    => $workbook->id,
                'userid'        => $USER->id,
                'status'        => 'submitted',
                'timecreated'   => $now,
                'timemodified'  => $now,
                'timesubmitted' => $now,
            ];
            try {
                $DB->insert_record('smartworkbook_submission', $rec);
            } catch (dml_write_exception $e) {
                // A draft was created concurrently (e.g. by save_meta): promote it.
                $draft = $DB->get_record(
                    'smartworkbook_submission',
                    ['workbookid' => $workbook->id, 'userid' => $USER->id],
                    '*',
                    MUST_EXIST
                );
                if (in_array($draft->status, ['submitted', 'ai_marked', 'grades_released'])) {
                    echo json_encode(['success' => false, 'error' => get_string('error_alreadysubmitted', 'smartworkbook')]);
                    break;
                }
                $draft->status = 'submitted';
                $draft->timesubmitted = $now;
                $draft->timemodified = $now;
                $DB->update_record('smartworkbook_submission', $draft);
            }
        }

        echo json_encode(['success' => true]);
        break;

    // Teacher: get all submissions.
    case 'get_submissions':
        $cmid = required_param('cmid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);

        $subs = $DB->get_records_sql(
            'SELECT s.*, u.firstname, u.lastname, u.email
               FROM {smartworkbook_submission} s
               JOIN {user} u ON u.id = s.userid
              WHERE s.workbookid = ?
           ORDER BY u.lastname ASC, u.firstname ASC',
            [$workbook->id]
        );

        $result = [];
        foreach ($subs as $s) {
            $result[] = [
                'id'        => (int)$s->id,
                'userid'    => (int)$s->userid,
                'name'      => $s->firstname . ' ' . $s->lastname,
                'email'     => $s->email,
                'status'    => $s->status,
                'grade'     => $s->grade,
                'totalmarks' => $s->total_marks,
                'maxmarks'   => $s->max_marks,
                'timesubmitted' => $s->timesubmitted,
                'timegraded'    => $s->timegraded,
            ];
        }

        echo json_encode(['success' => true, 'submissions' => $result]);
        break;

    // Teacher: get questions for a workbook.
    case 'get_questions':
        $cmid = required_param('cmid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook  = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $questions = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id], 'sortorder ASC');

        $result = [];
        foreach ($questions as $q) {
            $result[] = [
                'id'           => (int)$q->id,
                'sortorder'    => (int)$q->sortorder,
                'qtype'        => $q->qtype,
                'label'        => $q->label,
                'questiontext' => $q->questiontext,
                'marks'        => (float)$q->marks,
                'model_answer' => $q->model_answer,
                'rubric_notes' => $q->rubric_notes,
            ];
        }

        echo json_encode(['success' => true, 'questions' => $result, 'status' => $workbook->status]);
        break;

    case 'add_question':
        $cmid = required_param('cmid', PARAM_INT);
        $cm   = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $maxorder = $DB->get_field('smartworkbook_question', 'MAX(sortorder)', ['workbookid' => $workbook->id]);
        $nextorder = ($maxorder === false || $maxorder === null) ? 0 : (int)$maxorder + 1;

        $newid = $DB->insert_record('smartworkbook_question', (object)[
            'workbookid'   => $workbook->id,
            'sortorder'    => $nextorder,
            'qtype'        => 'text',
            'label'        => '',
            'questiontext' => '',
            'marks'        => 1.0,
            'model_answer' => '',
            'rubric_notes' => '',
            'timecreated'  => time(),
        ]);

        echo json_encode(['success' => true, 'id' => (int)$newid]);
        break;

    // Teacher: upload file for AI conversion.
    case 'convert':
        $cmid        = required_param('cmid', PARAM_INT);
        $filename    = required_param('filename', PARAM_FILE);
        // Base64-encoded binary payload, decoded and validated before use.
        $filecontent = required_param('filecontent', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        \core\session\manager::write_close();

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);

        // Re-converting replaces every question. Refuse once students have started
        // answering, otherwise their responses/marks would point at deleted questions.
        // (Checked before calling the API so no credits are spent.)
        if (
            $DB->record_exists('smartworkbook_submission', ['workbookid' => $workbook->id])
                || $DB->record_exists('smartworkbook_response', ['workbookid' => $workbook->id])
        ) {
            echo json_encode(['success' => false, 'error' => get_string('error_hasstudentdata', 'smartworkbook')]);
            break;
        }

        // Bring your own AI: Word workbooks are read and converted here with the site's own AI.
        $ownai = \mod_smartworkbook\byok::handles('convert', $filename);
        [$siteid, $apikey] = smartworkbook_get_api_credentials();
        if (!$ownai && (empty($siteid) || empty($apikey))) {
            $nokey = \mod_smartworkbook\byok::active() ? 'byok_pdfcredits' : 'error_nocredentials';
            echo json_encode(['success' => false, 'error' => get_string($nokey, 'smartworkbook')]);
            break;
        }

        $request = [
            'site_id'                  => $siteid,
            'api_key'                  => $apikey,
            'filename'                 => $filename,
            'filecontent'              => $filecontent,
            'extract_instructions'     => true,
            'include_metadata_fields'  => true,
        ];
        if ($ownai) {
            $data = \mod_smartworkbook\byok::run('convert', $request);
        } else {
            $curl = new \curl();
            $curl->setopt(['CURLOPT_TIMEOUT' => 120]);
            $response = $curl->post('https://lms-labs.com/api/smartworkbook/convert', json_encode($request), [
                'CURLOPT_HTTPHEADER' => ['Content-Type: application/json'],
            ]);
            $data = json_decode($response, true);
        }
        // Client Portal (when installed) bills the client: the service's figure, else the published price.
        if (!$ownai && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
            \local_clientportal\api::record_lmslabs_call(
                (int)$USER->id,
                (int)$context->id,
                'mod_smartworkbook',
                $data,
                0,
                'Workbook conversion'
            );
        }

        if (empty($data['success']) || empty($data['questions']) || !is_array($data['questions'])) {
            $err = (is_array($data) && isset($data['error'])) ? clean_param($data['error'], PARAM_TEXT)
                : get_string('error_conversion', 'smartworkbook');
            echo json_encode(['success' => false, 'error' => $err]);
            break;
        }

        $docxblocks = ($filename && substr(strtolower($filename), -5) === '.docx')
            ? smartworkbook_docx_blocks($filecontent)
            : null;

        // All-or-nothing: a failure part-way must not leave a half-built workbook.
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('smartworkbook_question', ['workbookid' => $workbook->id]);
        $i = 0;

        if ($docxblocks !== null) {
            $apimapvar = [];
            foreach ($data['questions'] as $qidx => $q) {
                if (!is_array($q)) {
                    continue;
                }
                $q['__swidx'] = $qidx;
                $data['questions'][$qidx] = $q;
                $key = smartworkbook_norm($q['questiontext'] ?? '');
                if ($key !== '') {
                    $apimapvar[$key][] = $q;
                }
                $lkey = smartworkbook_norm($q['label'] ?? '');
                if ($lkey !== '' && $lkey !== $key) {
                    $apimapvar[$lkey][] = $q;
                }
            }

            foreach ($docxblocks as $block) {
                if ($block['type'] === 'html') {
                    // Tables were previously always stored as raw dochtml, which meant
                    // the API questions extracted from those tables ended up buried at
                    // the end via the safety-net loop — leaving the workbook looking
                    // like a raw HTML dump of the Word doc.
                    //
                    // Fix: strip the table HTML to plain text, normalise it, then check
                    // whether any API question text is a substring of that plain text.
                    // If matches are found, insert the interactive question records in
                    // their original document order instead of a dochtml block.
                    // Only fall back to dochtml for pure display tables that contain
                    // no answerable questions.
                    $blockplain = smartworkbook_norm(
                        html_entity_decode(strip_tags($block['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    );
                    $foundkeys = [];
                    foreach ($apimapvar as $akey => $qs) {
                        // Require at least 8 normalised chars to avoid false positives
                        // on very short strings like "yes" or "no".
                        if (mb_strlen($akey) >= 8 && mb_strpos($blockplain, $akey) !== false) {
                            $foundkeys[$akey] = true;
                        }
                    }

                    if (!empty($foundkeys)) {
                        // Insert matched questions in their original API document order.
                        foreach ($data['questions'] as $bq) {
                            $qkey = smartworkbook_norm($bq['questiontext'] ?? '');
                            $lkey = smartworkbook_norm($bq['label'] ?? '');
                            $mk   = null;
                            if (!empty($foundkeys[$qkey]) && !empty($apimapvar[$qkey])) {
                                $mk = $qkey;
                            } else if (!empty($lkey) && !empty($foundkeys[$lkey]) && !empty($apimapvar[$lkey])) {
                                $mk = $lkey;
                            }
                            if ($mk !== null) {
                                $mq = array_shift($apimapvar[$mk]);
                                if (empty($apimapvar[$mk])) {
                                    unset($apimapvar[$mk]);
                                }
                                unset($foundkeys[$mk]);
                                smartworkbook_consume($apimapvar, $mq);
                                $DB->insert_record('smartworkbook_question', (object)[
                                    'workbookid'   => $workbook->id,
                                    'sortorder'    => $i++,
                                    'qtype'        => $mq['qtype'] ?? 'text',
                                    'label'        => $mq['label'] ?? '',
                                    'questiontext' => $mq['questiontext'] ?? '',
                                    'marks'        => (float)($mq['marks'] ?? 1),
                                    'model_answer' => $mq['model_answer'] ?? '',
                                    'rubric_notes' => $mq['rubric_notes'] ?? '',
                                    'timecreated'  => time(),
                                ]);
                            }
                        }
                    } else {
                        // No API questions matched this table — reconstruct it as an
                        // interactive structured table (qtype='table', sw_table JSON in
                        // model_answer) so blank cells become editable inputs.
                        //
                        // History of the triple bug this replaces:
                        // • v1.0.69 used qtype='dochtml' → no editing, raw HTML blob
                        // • v1.0.68 used qtype='structured_table' → wrong qtype (view.php
                        // checks 'table'), JSON in questiontext (view.php reads
                        // model_answer), missing sw_table key → all three mismatched.
                        //
                        // Correct format: qtype='table', sw_table JSON in model_answer,
                        // sw_table:true key present. Blank/underscore cells get e:true.

                        $strippedplain = trim(preg_replace(
                            '/\s+/',
                            ' ',
                            html_entity_decode(strip_tags($block['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                        ));

                        // Parse rows and cells from the block HTML.
                        preg_match_all('/<tr[^>]*>([\s\S]*?)<\/tr>/i', $block['html'], $rowm);
                        $rowshtml = $rowm[1] ?? [];

                        // Check if first row uses <th> elements.
                        $firstrowhasth = !empty($rowshtml[0])
                            && (bool)preg_match('/<th[^>]*>/i', $rowshtml[0]);

                        $headers   = [];
                        $datarows = [];

                        foreach ($rowshtml as $rivar => $rh) {
                            preg_match_all('/<(?:td|th)[^>]*>([\s\S]*?)<\/(?:td|th)>/i', $rh, $cmvar);
                            $cellsvar = array_map(function ($c) {
                                return trim(html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                            }, $cmvar[1] ?? []);

                            // Drop rows that are entirely empty.
                            if (
                                empty(array_filter($cellsvar, function ($c) {
                                    return $c !== '';
                                }))
                            ) {
                                continue;
                            }

                            $allnonempty = !in_array('', $cellsvar, true);

                            if ($rivar === 0 && ($firstrowhasth || ($allnonempty && count($cellsvar) >= 2))) {
                                // First non-empty row with headers or all-filled multi-col → headers.
                                $headers = $cellsvar;
                            } else {
                                // Build cell definitions: empty / underscores → editable.
                                $rowdata = [];
                                foreach ($cellsvar as $ct) {
                                    $editable = ($ct === ''
                                        || strpos($ct, '___') !== false
                                        || (bool)preg_match('/^[_\s.]{3,}$/', $ct));
                                    $rowdata[] = ['v' => $editable ? '' : $ct, 'e' => (bool)$editable];
                                }
                                $datarows[] = $rowdata;
                            }
                        }

                        // If all rows were consumed as headers, demote them to data.
                        if (empty($datarows) && !empty($headers)) {
                            $datarows[] = array_map(
                                function ($c) {
                                    return ['v' => $c, 'e' => false];
                                },
                                $headers
                            );
                            $headers = [];
                        }

                        if (mb_strlen($strippedplain) < 80 && empty($datarows)) {
                            // Very short title/label table with no data rows → heading.
                            $DB->insert_record('smartworkbook_question', (object)[
                                'workbookid'   => $workbook->id,
                                'sortorder'    => $i++,
                                'qtype'        => 'heading',
                                'label'        => '',
                                'questiontext' => $strippedplain,
                                'marks'        => 0,
                                'model_answer' => '',
                                'rubric_notes' => '',
                                'timecreated'  => time(),
                            ]);
                        } else {
                            // Multi-cell table → proper sw_table record.
                            // CORRECT field mapping (see triple-bug history above):
                            // qtype        = 'table'
                            // model_answer = sw_table JSON  (NOT questiontext)
                            // questiontext = ''.
                            $DB->insert_record('smartworkbook_question', (object)[
                                'workbookid'   => $workbook->id,
                                'sortorder'    => $i++,
                                'qtype'        => 'table',
                                'label'        => '',
                                'questiontext' => '',
                                'marks'        => 0,
                                'model_answer' => json_encode([
                                    'sw_table'  => true,
                                    'headers'   => $headers,
                                    'rows'      => $datarows,
                                    'header_bg' => '#334155',
                                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'rubric_notes' => '',
                                'timecreated'  => time(),
                            ]);
                        }
                    }
                    continue;
                }

                if ($block['type'] === 'image') {
                    $DB->insert_record('smartworkbook_question', (object)[
                        'workbookid'   => $workbook->id,
                        'sortorder'    => $i++,
                        'qtype'        => 'image',
                        'label'        => '',
                        'questiontext' => $block['src'],
                        'marks'        => 0,
                        'model_answer' => '',
                        'rubric_notes' => '',
                        'timecreated'  => time(),
                    ]);
                    continue;
                }

                if ($block['type'] === 'video') {
                    $DB->insert_record('smartworkbook_question', (object)[
                        'workbookid'   => $workbook->id,
                        'sortorder'    => $i++,
                        'qtype'        => 'video',
                        'label'        => '',
                        'questiontext' => $block['url'],
                        'marks'        => 0,
                        'model_answer' => '',
                        'rubric_notes' => '',
                        'timecreated'  => time(),
                    ]);
                    continue;
                }

                // Note: 'para' type — attempt API match.
                $key = smartworkbook_norm($block['text']);
                $matchedq = null;

                if (!empty($apimapvar[$key])) {
                    $matchedq = array_shift($apimapvar[$key]);
                    if (empty($apimapvar[$key])) {
                        unset($apimapvar[$key]);
                    }
                } else {
                    $matchedq = smartworkbook_fuzzy_match($key, $apimapvar);
                }
                if ($matchedq !== null) {
                    smartworkbook_consume($apimapvar, $matchedq);
                }

                if ($matchedq !== null) {
                    $rec = (object)[
                        'workbookid'   => $workbook->id,
                        'sortorder'    => $i++,
                        'qtype'        => $matchedq['qtype'] ?? 'text',
                        'label'        => $matchedq['label'] ?? '',
                        'questiontext' => $matchedq['questiontext'] ?? '',
                        'marks'        => (float)($matchedq['marks'] ?? 1),
                        'model_answer' => $matchedq['model_answer'] ?? '',
                        'rubric_notes' => $matchedq['rubric_notes'] ?? '',
                        'timecreated'  => time(),
                    ];
                } else {
                    $rec = (object)[
                        'workbookid'   => $workbook->id,
                        'sortorder'    => $i++,
                        'qtype'        => 'heading',
                        'label'        => '',
                        'questiontext' => !empty($block['html'])
                            ? $block['html']
                            : htmlspecialchars($block['text'], ENT_QUOTES | ENT_HTML5),
                        'marks'        => 0,
                        'model_answer' => '',
                        'rubric_notes' => '',
                        'timecreated'  => time(),
                    ];
                }
                $DB->insert_record('smartworkbook_question', $rec);
            }

            // Safety net: append any API questions not matched by a DOCX block, once each and in
            // document order (a question can still sit under both its text and its label).
            $remaining = [];
            foreach ($apimapvar as $remainingqs) {
                foreach ($remainingqs as $q) {
                    $remaining[$q['__swidx'] ?? count($remaining) + 1000000] = $q;
                }
            }
            ksort($remaining);
            foreach ($remaining as $q) {
                $DB->insert_record('smartworkbook_question', (object)[
                    'workbookid'   => $workbook->id,
                    'sortorder'    => $i++,
                    'qtype'        => $q['qtype'] ?? 'text',
                    'label'        => $q['label'] ?? '',
                    'questiontext' => $q['questiontext'] ?? '',
                    'marks'        => (float)($q['marks'] ?? 1),
                    'model_answer' => $q['model_answer'] ?? '',
                    'rubric_notes' => $q['rubric_notes'] ?? '',
                    'timecreated'  => time(),
                ]);
            }
        } else {
            // Fallback: API-only save (PDF uploads / DOCX parse failure).
            foreach ($data['questions'] as $q) {
                $rec = (object)[
                    'workbookid'   => $workbook->id,
                    'sortorder'    => $i++,
                    'qtype'        => $q['qtype'] ?? 'text',
                    'label'        => $q['label'] ?? '',
                    'questiontext' => $q['questiontext'] ?? '',
                    'marks'        => (float)($q['marks'] ?? 1),
                    'model_answer' => $q['model_answer'] ?? '',
                    'rubric_notes' => $q['rubric_notes'] ?? '',
                    'timecreated'  => time(),
                ];
                $DB->insert_record('smartworkbook_question', $rec);
            }
        }

        $DB->update_record('smartworkbook', (object)[
            'id'              => $workbook->id,
            'source_filename' => $filename,
            'status'          => 'ready',
            'timemodified'    => time(),
        ]);
        $transaction->allow_commit();

        echo json_encode(['success' => true, 'count' => $i]);
        break;

    // Teacher: delete a question/block.
    case 'delete_question':
        $cmid = required_param('cmid', PARAM_INT);
        $qid  = required_param('qid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        // Verify the question belongs to this workbook before deleting.
        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $q = $DB->get_record('smartworkbook_question', ['id' => $qid, 'workbookid' => $workbook->id]);
        if (!$q) {
            echo json_encode(['success' => false, 'error' => 'not_found']);
            break;
        }
        $DB->delete_records('smartworkbook_response', ['questionid' => $qid]);
        $DB->delete_records('smartworkbook_mark', ['questionid' => $qid]);
        $DB->delete_records('smartworkbook_question', ['id' => $qid]);
        echo json_encode(['success' => true]);
        break;

    // Teacher: save embedded image (paste / upload).
    case 'save_image':
        $cmid       = required_param('cmid', PARAM_INT);
        $qid        = required_param('qid', PARAM_INT);
        // Base64-encoded binary payload, decoded and validated before use.
        $imagedata = required_param('image_data', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm      = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        // Must be a base64 data URI for a web-safe image type.
        if (!preg_match('/^data:image\/(png|jpeg|gif|webp);base64,[A-Za-z0-9+\/]+=*$/', $imagedata)) {
            echo json_encode(['success' => false, 'error' => 'invalid_image_data']);
            break;
        }

        // The question must belong to this workbook (prevents cross-course overwrite).
        if (!$DB->record_exists('smartworkbook_question', ['id' => $qid, 'workbookid' => $cm->instance])) {
            echo json_encode(['success' => false, 'error' => 'not_found']);
            break;
        }

        $DB->update_record('smartworkbook_question', (object)[
            'id'           => $qid,
            'qtype'        => 'image',
            'questiontext' => $imagedata,
        ]);
        echo json_encode(['success' => true]);
        break;

    // Teacher: save YouTube video URL.
    case 'save_video':
        $cmid = required_param('cmid', PARAM_INT);
        $qid  = required_param('qid', PARAM_INT);
        $url  = required_param('url', PARAM_TEXT);

        $cm      = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        // Validate it looks like a YouTube URL.
        if (!preg_match('/(?:youtube\.com|youtu\.be)/', $url)) {
            echo json_encode(['success' => false, 'error' => 'not_youtube_url']);
            break;
        }
        $url = clean_param($url, PARAM_URL);

        // The question must belong to this workbook (prevents cross-course overwrite).
        if (!$DB->record_exists('smartworkbook_question', ['id' => $qid, 'workbookid' => $cm->instance])) {
            echo json_encode(['success' => false, 'error' => 'not_found']);
            break;
        }

        $DB->update_record('smartworkbook_question', (object)[
            'id'           => $qid,
            'qtype'        => 'video',
            'questiontext' => $url,
        ]);
        echo json_encode(['success' => true]);
        break;

    case 'save_questions':
        $cmid      = required_param('cmid', PARAM_INT);
        // JSON blob, immediately json_decode()d and validated.
        $questions = required_param('questions', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        $workbook  = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $questions = json_decode($questions, true);

        if (!is_array($questions)) {
            echo json_encode(['success' => false, 'error' => 'invalid_data']);
            break;
        }

        // Only questions that belong to this workbook may be updated (prevents
        // cross-course overwrite / stored XSS via foreign question ids).
        $ownedqids = $DB->get_records_menu('smartworkbook_question', ['workbookid' => $workbook->id], '', 'id, workbookid');

        foreach ($questions as $i => $q) {
            if (empty($q['id']) || !isset($ownedqids[(int)$q['id']])) {
                continue;
            }
            $qqtype = clean_param($q['qtype'] ?? 'text', PARAM_ALPHA);
            $qmarks = in_array($qqtype, ['heading', 'dochtml', 'image', 'video'])
                ? 0.0
                : max(0.5, (float)($q['marks'] ?? 1));
            $DB->update_record('smartworkbook_question', (object)[
                'id'           => (int)$q['id'],
                'sortorder'    => (int)$i,
                'qtype'        => $qqtype,
                'label'        => clean_param($q['label'] ?? '', PARAM_TEXT),
                // Free-form rich text/HTML, escaped or format_text()d on output.
                'questiontext' => clean_param($q['questiontext'] ?? '', PARAM_RAW), // Pipeline-ignore: PARAM_RAW see above.
                'marks'        => $qmarks,
                // Free-form rich text/HTML, escaped or format_text()d on output.
                'model_answer' => clean_param($q['model_answer'] ?? '', PARAM_RAW), // Pipeline-ignore: PARAM_RAW see above.
                // Free-form rich text/HTML, escaped or format_text()d on output.
                'rubric_notes' => clean_param($q['rubric_notes'] ?? '', PARAM_RAW), // Pipeline-ignore: PARAM_RAW see above.
            ]);
        }

        echo json_encode(['success' => true]);
        break;

    // Teacher: publish / unpublish.
    case 'set_status':
        $cmid   = required_param('cmid', PARAM_INT);
        $status = required_param('status', PARAM_ALPHA);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        $allowed = ['ready', 'published'];
        if (!in_array($status, $allowed)) {
            echo json_encode(['success' => false, 'error' => 'invalid_status']);
            break;
        }

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $DB->update_record('smartworkbook', (object)[
            'id'           => $workbook->id,
            'status'       => $status,
            'timemodified' => time(),
        ]);

        echo json_encode(['success' => true, 'status' => $status]);
        break;

    // Teacher: AI mark a single submission.
    case 'ai_mark':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        \core\session\manager::write_close();

        $workbook   = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $submission = $DB->get_record(
            'smartworkbook_submission',
            ['id' => $submissionid, 'workbookid' => $workbook->id],
            '*',
            MUST_EXIST
        );

        // Never re-mark a submission whose grade has already been released (would
        // flip it back to ai_marked while the gradebook still holds the old grade).
        if ($submission->status === 'grades_released') {
            echo json_encode(['success' => false, 'error' => get_string('error_alreadyreleased', 'smartworkbook')]);
            break;
        }

        // Bring your own AI: marking runs here with the site's own AI.
        $ownai = \mod_smartworkbook\byok::handles('mark');
        [$siteid, $apikey] = smartworkbook_get_api_credentials();
        if (!$ownai && (empty($siteid) || empty($apikey))) {
            echo json_encode(['success' => false, 'error' => get_string('error_nocredentials', 'smartworkbook')]);
            break;
        }

        // Build submission payload.
        $questions = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id], 'sortorder ASC');
        $responses = $DB->get_records('smartworkbook_response', ['workbookid' => $workbook->id, 'userid' => $submission->userid]);
        $respmap = [];
        foreach ($responses as $r) {
            $respmap[$r->questionid] = $r->responsetext;
        }

        $qapairs = [];
        foreach ($questions as $q) {
            if (in_array($q->qtype, ['heading', 'dochtml', 'image', 'video'])) {
                continue;
            }
            $qapairs[] = [
                'questionid'   => (int)$q->id,
                'questiontext' => $q->questiontext,
                'model_answer' => $q->model_answer ?? '',
                'rubric_notes' => $q->rubric_notes ?? '',
                'marks'        => (float)$q->marks,
                'student_answer' => $respmap[$q->id] ?? '',
            ];
        }

        $request = [
            'site_id'   => $siteid,
            'api_key'   => $apikey,
            'qa_pairs'  => $qapairs,
        ];
        if ($ownai) {
            $data = \mod_smartworkbook\byok::run('mark', $request);
        } else {
            $curl = new \curl();
            $curl->setopt(['CURLOPT_TIMEOUT' => 120]);
            $response = $curl->post('https://lms-labs.com/api/smartworkbook/mark-submission', json_encode($request), [
                'CURLOPT_HTTPHEADER' => ['Content-Type: application/json'],
            ]);
            $data = json_decode($response, true);
        }
        // Client Portal (when installed) bills the client: the service's figure, else the published price.
        if (!$ownai && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
            \local_clientportal\api::record_lmslabs_call(
                (int)$USER->id,
                (int)$context->id,
                'mod_smartworkbook',
                $data,
                5,
                'AI marking'
            );
        }

        if (empty($data['success']) || empty($data['marks']) || !is_array($data['marks'])) {
            $err = (is_array($data) && isset($data['error'])) ? clean_param($data['error'], PARAM_TEXT)
                : get_string('error_marking', 'smartworkbook');
            echo json_encode(['success' => false, 'error' => $err]);
            break;
        }

        // Save AI marks. Totals are recomputed afterwards from ALL mark records via
        // smartworkbook_recalc_submission_totals(), so teacher overrides are kept.
        $now = time();

        foreach ($data['marks'] as $m) {
            if (!is_array($m) || !isset($m['questionid'])) {
                continue;
            }
            $qid = (int)$m['questionid'];
            $q   = $questions[$qid] ?? null;
            if (!$q) {
                continue;
            }

            $existing = $DB->get_record('smartworkbook_mark', ['submissionid' => $submission->id, 'questionid' => $qid]);
            $markval = max(0.0, min((float)($m['mark'] ?? 0), (float)$q->marks));
            $aiconf  = in_array($m['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $m['confidence'] : 'medium';
            $aicomm  = is_scalar($m['comment'] ?? null) ? (string)$m['comment'] : '';

            if ($existing) {
                $existing->ai_mark        = $markval;
                $existing->ai_comment     = $aicomm;
                $existing->ai_confidence  = $aiconf;
                $existing->status         = 'ai_done';
                $existing->timemodified   = $now;
                $DB->update_record('smartworkbook_mark', $existing);
            } else {
                $DB->insert_record('smartworkbook_mark', (object)[
                    'submissionid'  => $submission->id,
                    'questionid'    => $qid,
                    'ai_mark'       => $markval,
                    'ai_comment'    => $aicomm,
                    'ai_confidence' => $aiconf,
                    'status'        => 'ai_done',
                    'timecreated'   => $now,
                    'timemodified'  => $now,
                ]);
            }
        }

        // Update submission.
        $DB->set_field('smartworkbook_submission', 'status', 'ai_marked', ['id' => $submission->id]);
        [$totalearned, $totalmax] = smartworkbook_recalc_submission_totals((int)$submission->id, (int)$workbook->id);

        echo json_encode(['success' => true, 'total_earned' => $totalearned, 'total_max' => $totalmax]);
        break;

    // Teacher: save/override a single mark.
    case 'save_mark':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);
        $questionid   = required_param('questionid', PARAM_INT);
        $mark         = required_param('mark', PARAM_FLOAT);
        // Free-form rich text/HTML, escaped or format_text()d on output.
        $comment      = optional_param('comment', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $status       = optional_param('mark_status', 'approved', PARAM_ALPHA);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $q = $DB->get_record('smartworkbook_question', ['id' => $questionid, 'workbookid' => $workbook->id], '*', MUST_EXIST);
        // The submission must belong to this workbook (prevents cross-course grade tampering).
        $DB->get_record('smartworkbook_submission', ['id' => $submissionid, 'workbookid' => $workbook->id], 'id', MUST_EXIST);

        $mark = min(max(0, (float)$mark), (float)$q->marks);
        $allowedstatuses = ['approved', 'overridden', 'reanswer'];
        if (!in_array($status, $allowedstatuses)) {
            $status = 'approved';
        }

        $now = time();
        $existing = $DB->get_record('smartworkbook_mark', ['submissionid' => $submissionid, 'questionid' => $questionid]);
        if ($existing) {
            $existing->teacher_mark    = $mark;
            $existing->teacher_comment = $comment;
            $existing->status          = $status;
            $existing->timemodified    = $now;
            $DB->update_record('smartworkbook_mark', $existing);
        } else {
            $DB->insert_record('smartworkbook_mark', (object)[
                'submissionid'   => $submissionid,
                'questionid'     => $questionid,
                'teacher_mark'   => $mark,
                'teacher_comment' => $comment,
                'status'         => $status,
                'timecreated'    => $now,
                'timemodified'   => $now,
            ]);
        }

        // Recalculate totals for the submission.
        // total_max = full workbook maximum (ALL non-heading/dochtml questions).
        // Computing it only from mark records causes it to shrink when some questions
        // have no record yet, producing an inflated percentage at release time.
        // total_earned = sum of best available marks, skipping questions awaiting re-answer.
        [$totalearned, $totalmax] = smartworkbook_recalc_submission_totals((int)$submissionid, (int)$workbook->id);

        echo json_encode(['success' => true, 'total_earned' => $totalearned, 'total_max' => $totalmax]);
        break;

    // Teacher: release grades to a student.
    case 'release_grades':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);
        // Free-form rich text/HTML, escaped or format_text()d on output.
        $feedback     = optional_param('feedback', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook   = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $submission = $DB->get_record(
            'smartworkbook_submission',
            ['id' => $submissionid, 'workbookid' => $workbook->id],
            '*',
            MUST_EXIST
        );

        $totalearned = (float)($submission->total_marks ?? 0);
        $totalmax    = (float)($submission->max_marks ?? 0);
        $grademax    = (int)($workbook->grade ?? 100);
        $gradeval    = smartworkbook_calc_grade($totalearned, $totalmax, $grademax);

        $now = time();
        $DB->update_record('smartworkbook_submission', (object)[
            'id'               => $submission->id,
            'status'           => 'grades_released',
            'grade'            => $gradeval,
            'teacher_feedback' => $feedback,
            'graderid'         => $USER->id,
            'timegraded'       => $now,
            'timemodified'     => $now,
        ]);

        // Post to Moodle gradebook.
        require_once($CFG->libdir . '/gradelib.php');
        $gradeobj = new stdClass();
        $gradeobj->userid   = $submission->userid;
        $gradeobj->rawgrade = $gradeval;
        smartworkbook_grade_item_update($workbook, $gradeobj);

        echo json_encode(['success' => true, 'grade' => $gradeval]);
        break;

    // Teacher: reset a submission to re-answer mode.
    case 'reset_submission':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook   = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $submission = $DB->get_record('smartworkbook_submission', [
            'id'         => $submissionid,
            'workbookid' => $workbook->id,
        ], '*', MUST_EXIST);

        // Only allow resetting if at least one question is flagged for re-answer.
        $flaggedcount = $DB->count_records('smartworkbook_mark', [
            'submissionid' => $submission->id,
            'status'       => 'reanswer',
        ]);

        if ($flaggedcount === 0) {
            echo json_encode(['success' => false, 'error' => 'No questions are flagged for re-answer. Use the' .
                ' marking console to flag at least one question first.']);
            break;
        }

        $DB->update_record('smartworkbook_submission', (object)[
            'id'           => $submission->id,
            'status'       => 'reanswer',
            'timemodified' => time(),
        ]);

        echo json_encode(['success' => true, 'flagged' => $flaggedcount]);
        break;

    // Teacher: get marks for marking console.
    case 'get_marks':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        $workbook   = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $submission = $DB->get_record(
            'smartworkbook_submission',
            ['id' => $submissionid, 'workbookid' => $workbook->id],
            '*',
            MUST_EXIST
        );
        $student    = $DB->get_record('user', ['id' => $submission->userid], 'id,firstname,lastname,email', MUST_EXIST);

        $questions = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id], 'sortorder ASC');
        $responses = $DB->get_records('smartworkbook_response', ['workbookid' => $workbook->id, 'userid' => $submission->userid]);
        $marksrecs = $DB->get_records('smartworkbook_mark', ['submissionid' => $submission->id]);

        $respmap  = [];
        foreach ($responses as $r) {
            $respmap[$r->questionid] = $r->responsetext;
        }
        $marksmap = [];
        foreach ($marksrecs as $m) {
            $marksmap[$m->questionid] = $m;
        }

        $resultq = [];
        foreach ($questions as $q) {
            $m = $marksmap[$q->id] ?? null;
            $resultq[] = [
                'id'            => (int)$q->id,
                'qtype'         => $q->qtype,
                'label'         => $q->label,
                'questiontext'  => $q->questiontext,
                'marks'         => (float)$q->marks,
                'model_answer'  => $q->model_answer,
                'student_answer' => $respmap[$q->id] ?? '',
                'ai_mark'       => $m ? (float)($m->ai_mark ?? 0) : null,
                'ai_comment'    => $m ? ($m->ai_comment ?? '') : null,
                'ai_confidence' => $m ? ($m->ai_confidence ?? '') : null,
                'teacher_mark'  => $m ? (float)($m->teacher_mark ?? $m->ai_mark ?? 0) : null,
                'teacher_comment' => $m ? ($m->teacher_comment ?? $m->ai_comment ?? '') : null,
                'mark_status'   => $m ? $m->status : 'pending',
            ];
        }

        // Fall back to live sums when the submission has no stored totals yet.
        $summax = 0.0;
        $sumgot = 0.0;
        foreach ($resultq as $rq) {
            if ($rq['qtype'] === 'heading') {
                continue;
            }
            $summax += $rq['marks'];
            if ($rq['teacher_mark'] !== null) {
                $sumgot += $rq['teacher_mark'];
            }
        }
        $outmax = (float)($submission->max_marks ?? 0) > 0 ? $submission->max_marks : $summax;
        $outgot = $submission->total_marks !== null && $submission->total_marks !== '' && (float)$submission->max_marks > 0
            ? $submission->total_marks : $sumgot;

        echo json_encode([
            'success'     => true,
            'student'     => ['id' => (int)$student->id, 'name' => $student->firstname . ' ' . $student->lastname],
            'submission'  => [
                'id'           => (int)$submission->id,
                'status'       => $submission->status,
                'total_marks'  => $outgot,
                'max_marks'    => $outmax,
            ],
            'questions'   => $resultq,
        ]);
        break;

    // Teacher: generate model answers.
    case 'generate_model_answers':
        $cmid = required_param('cmid', PARAM_INT);

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);

        \core\session\manager::write_close();

        $workbook  = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $questions = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id], 'sortorder ASC');

        // Bring your own AI: model answers are written here with the site's own AI.
        $ownai = \mod_smartworkbook\byok::handles('answers');
        [$siteid, $apikey] = smartworkbook_get_api_credentials();
        if (!$ownai && (empty($siteid) || empty($apikey))) {
            echo json_encode(['success' => false, 'error' => get_string('error_nocredentials', 'smartworkbook')]);
            break;
        }

        $qlist = [];
        foreach ($questions as $q) {
            if (in_array($q->qtype, ['heading', 'dochtml', 'image', 'video'])) {
                continue;
            }
            $qlist[] = [
                'id'           => (int)$q->id,
                'questiontext' => $q->questiontext,
                'marks'        => (float)$q->marks,
                'existing_answer' => $q->model_answer ?? '',
            ];
        }

        // Pre-flight: if every block is a heading/dochtml/image/video there is nothing
        // to generate answers for. Return a clear message instead of calling the API
        // with an empty list (which would cause the empty-array check below to misfire).
        if (empty($qlist)) {
            echo json_encode([
                'success' => false,
                'error'   => 'No answerable questions found in this workbook. Use "Extract Questions with AI"' .
                    ' (the Convert button) to convert your DOCX into individual text/long/yesno questions first,' .
                    ' then generate model answers.',
            ]);
            break;
        }

        $request = [
            'site_id'   => $siteid,
            'api_key'   => $apikey,
            'questions' => $qlist,
        ];
        if ($ownai) {
            $data = \mod_smartworkbook\byok::run('answers', $request);
        } else {
            $curl = new \curl();
            $curl->setopt(['CURLOPT_TIMEOUT' => 120]);
            $response = $curl->post(
                'https://lms-labs.com/api/smartworkbook/generate-model-answers',
                json_encode($request),
                ['CURLOPT_HTTPHEADER' => ['Content-Type: application/json']]
            );
            $data = json_decode($response, true);
        }
        // Client Portal (when installed) bills the client: the service's figure, else the published price.
        if (!$ownai && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
            \local_clientportal\api::record_lmslabs_call(
                (int)$USER->id,
                (int)$context->id,
                'mod_smartworkbook',
                $data,
                3,
                'Model answers'
            );
        }

        // Only treat as failure when success is explicitly false or missing.
        // Do NOT check empty($data['answers']) — an empty array is valid when all
        // questions already had existing answers and nothing needed regenerating.
        if (empty($data['success'])) {
            $err = (is_array($data) && isset($data['error'])) ? clean_param($data['error'], PARAM_TEXT)
                : 'Model answer generation failed. Please try again.';
            echo json_encode(['success' => false, 'error' => $err]);
            break;
        }

        $answers = (isset($data['answers']) && is_array($data['answers'])) ? $data['answers'] : [];
        $updated = 0;
        foreach ($answers as $ans) {
            if (!is_array($ans) || !isset($ans['id'])) {
                continue;
            }
            $qid = (int)$ans['id'];
            // Only accept ids that belong to this workbook.
            if (!isset($questions[$qid])) {
                continue;
            }
            $DB->update_record('smartworkbook_question', (object)[
                'id'           => $qid,
                // Free-form rich text/HTML, escaped or format_text()d on output.
                'model_answer' => smartworkbook_plain_model_answer(
                    clean_param((string)($ans['model_answer'] ?? ''), PARAM_RAW) // Pipeline-ignore: PARAM_RAW see above.
                ),
            ]);
            $updated++;
        }

        echo json_encode(['success' => true, 'count' => $updated]);
        break;

    // Save_meta: store group member names (and any other per-submission metadata).
    case 'save_meta':
        $cmid = required_param('cmid', PARAM_INT);
        // JSON blob, immediately json_decode()d and validated.
        $meta = required_param('meta', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm      = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:submit', $context);

        // Validate JSON.
        $metaarr = json_decode($meta, true);
        if (!is_array($metaarr)) {
            echo json_encode(['success' => false, 'error' => 'invalid_meta']);
            break;
        }

        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);

        $submission = $DB->get_record('smartworkbook_submission', [
            'workbookid' => $workbook->id,
            'userid'     => $USER->id,
        ]);

        // Store only the re-encoded, validated structure (bounded size).
        $cleanmeta = json_encode($metaarr);
        if ($cleanmeta === false || strlen($cleanmeta) > 65535) {
            echo json_encode(['success' => false, 'error' => 'invalid_meta']);
            break;
        }

        if ($submission) {
            // Only update if not fully locked (submitted/ai_marked/grades_released without reanswer).
            $locked = in_array($submission->status, ['submitted', 'ai_marked', 'grades_released'])
                      && $submission->status !== 'reanswer';
            if (!$locked) {
                $DB->update_record('smartworkbook_submission', (object)[
                    'id'           => $submission->id,
                    'meta_json'    => $cleanmeta,
                    'timemodified' => time(),
                ]);
            }
        } else {
            try {
                $DB->insert_record('smartworkbook_submission', (object)[
                    'workbookid'  => $workbook->id,
                    'userid'      => $USER->id,
                    'status'      => 'draft',
                    'meta_json'   => $cleanmeta,
                    'timecreated' => time(),
                    'timemodified' => time(),
                ]);
            } catch (dml_write_exception $e) {
                // Concurrent request created the draft first: just update its metadata.
                $DB->set_field(
                    'smartworkbook_submission',
                    'meta_json',
                    $cleanmeta,
                    ['workbookid' => $workbook->id, 'userid' => $USER->id, 'status' => 'draft']
                );
            }
        }

        echo json_encode(['success' => true]);
        break;

    case 'save_settings':
        $cmid = required_param('cmid', PARAM_INT);
        $cm   = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context  = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:manage', $context);
        $workbook = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $showstudentname = optional_param('showstudentname', 0, PARAM_INT) ? 1 : 0;
        $numgroupmembers = max(0, min(6, (int)optional_param('numgroupmembers', 0, PARAM_INT)));
        $manualgrading   = optional_param('manualgrading', 0, PARAM_INT) ? 1 : 0;
        $DB->set_field('smartworkbook', 'showstudentname', $showstudentname, ['id' => $workbook->id]);
        $DB->set_field('smartworkbook', 'numgroupmembers', $numgroupmembers, ['id' => $workbook->id]);
        // Manual_grading column added in v1.0.26 — guard with field_exists for safety.
        $ddl = $DB->get_manager();
        if ($ddl->field_exists(new xmldb_table('smartworkbook'), new xmldb_field('manual_grading'))) {
            $DB->set_field('smartworkbook', 'manual_grading', $manualgrading, ['id' => $workbook->id]);
        }
        echo json_encode(['success' => true, 'manual_grading' => $manualgrading]);
        break;

    // Teacher: manual mark submission (no AI).
    case 'manual_mark_submission':
        $cmid         = required_param('cmid', PARAM_INT);
        $submissionid = required_param('submissionid', PARAM_INT);
        // JSON blob, immediately json_decode()d and validated.
        $marksjson   = required_param('marks', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $cm = get_coursemodule_from_id('smartworkbook', $cmid, 0, false, MUST_EXIST);
        require_login($cm->course, false, $cm, false, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/smartworkbook:grade', $context);

        \core\session\manager::write_close();

        $workbook   = $DB->get_record('smartworkbook', ['id' => $cm->instance], '*', MUST_EXIST);
        $submission = $DB->get_record(
            'smartworkbook_submission',
            ['id' => $submissionid, 'workbookid' => $workbook->id],
            '*',
            MUST_EXIST
        );

        $marks = json_decode($marksjson, true);
        if (!is_array($marks)) {
            echo json_encode(['success' => false, 'error' => 'Invalid marks data']);
            break;
        }

        $questionsall = $DB->get_records('smartworkbook_question', ['workbookid' => $workbook->id]);
        $qmap = [];
        foreach ($questionsall as $qq) {
            $qmap[$qq->id] = $qq;
        }

        $now = time();

        // First pass: upsert every mark the teacher submitted.
        // Build an input map keyed by question ID for the second pass.
        $submittedmap = [];
        foreach ($marks as $m) {
            $qid = (int)($m['questionid'] ?? 0);
            if (!isset($qmap[$qid])) {
                continue;
            }
            $submittedmap[$qid] = $m;
        }

        foreach ($submittedmap as $qid => $m) {
            $comment = trim((string)($m['comment'] ?? ''));
            $qmax   = (float)$qmap[$qid]->marks;
            $awarded = min(max(0.0, (float)($m['mark'] ?? 0)), $qmax);

            $existing = $DB->get_record('smartworkbook_mark', ['submissionid' => $submission->id, 'questionid' => $qid]);
            if ($existing) {
                $existing->teacher_mark    = $awarded;
                $existing->teacher_comment = $comment;
                $existing->status          = 'approved';
                $existing->timemodified    = $now;
                $DB->update_record('smartworkbook_mark', $existing);
            } else {
                $DB->insert_record('smartworkbook_mark', (object)[
                    'submissionid'    => $submission->id,
                    'questionid'      => $qid,
                    'teacher_mark'    => $awarded,
                    'teacher_comment' => $comment,
                    'status'          => 'approved',
                    'timecreated'     => $now,
                    'timemodified'    => $now,
                ]);
            }
        }

        // Second pass: compute totals from the full question list (same logic as save_mark/ai_mark).
        // total_max = sum of ALL non-heading/dochtml questions regardless of whether they were submitted.
        // total_earned = sum of awarded marks for submitted questions (all should be present since the
        // JS checklist renders every gradeable question, but this is robust against edge-cases).
        $totalearned = 0.0;
        $totalmax    = 0.0;
        foreach ($questionsall as $qq) {
            if (in_array($qq->qtype, ['heading', 'dochtml', 'image', 'video'])) {
                continue;
            }
            $totalmax += (float)$qq->marks;
            if (!isset($submittedmap[$qq->id])) {
                continue;
            }
            $msub   = $submittedmap[$qq->id];
            $qmax   = (float)$qq->marks;
            $awarded = min(max(0.0, (float)($msub['mark'] ?? 0)), $qmax);
            $totalearned += $awarded;
        }

        $grademax = max(1, (int)($workbook->grade ?? 100));
        $gradeval = smartworkbook_calc_grade($totalearned, $totalmax, $grademax);

        $DB->update_record('smartworkbook_submission', (object)[
            'id'               => $submission->id,
            'status'           => 'grades_released',
            'total_marks'      => $totalearned,
            'max_marks'        => $totalmax,
            'grade'            => $gradeval,
            'graderid'         => $USER->id,
            'timegraded'       => $now,
            'timemodified'     => $now,
        ]);

        require_once($CFG->libdir . '/gradelib.php');
        $gradeobj           = new stdClass();
        $gradeobj->userid   = $submission->userid;
        $gradeobj->rawgrade = $gradeval;
        smartworkbook_grade_item_update($workbook, $gradeobj);

        echo json_encode([
            'success'       => true,
            'grade'         => $gradeval,
            'total_earned'  => $totalearned,
            'total_max'     => $totalmax,
        ]);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'unknown_action']);
        break;
}
