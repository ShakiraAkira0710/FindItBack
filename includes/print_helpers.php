<?php
/**
 * Shared institutional print layout CSS, letterheads, action bars,
 * footer rendering, date-range parsing, and safe evidence summarizers
 * for FindItBack SSG & Administrative printable documents.
 */

if (!defined('FIB_PRINT_HELPERS_LOADED')) {
    define('FIB_PRINT_HELPERS_LOADED', true);

    /**
     * Render standardized A4-compatible institutional print & preview CSS.
     */
    function renderPrintStyles(string $orientation = 'portrait', string $extraCss = ''): string {
        $ori = $orientation === 'landscape' ? 'landscape' : 'portrait';
        $sheetMaxWidth = $ori === 'landscape' ? '1040px' : '820px';
        $baseFont = $ori === 'landscape' ? '10.8px' : '12px';

        return <<<CSS
<style>
    * {
        box-sizing: border-box;
        font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
    }
    body {
        background: #f4f6f9;
        color: #0f172a;
        margin: 0;
        padding: 24px;
    }
    .actions-bar {
        max-width: {$sheetMaxWidth};
        margin: 0 auto 14px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .actions-group {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
    }
    .btn {
        padding: 8px 15px;
        border-radius: 7px;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border: 1px solid #cbd5e1;
        line-height: 1.2;
    }
    .btn-print {
        background: #142b4d;
        border-color: #142b4d;
        color: #fff;
    }
    .btn-print:hover {
        background: #0e1e36;
    }
    .btn-close,
    .btn-back {
        background: #fff;
        color: #334155;
    }
    .btn-close:hover,
    .btn-back:hover {
        background: #f8fafc;
        border-color: #94a3b8;
    }
    .sheet {
        background: #fff;
        max-width: {$sheetMaxWidth};
        margin: 0 auto;
        padding: 36px;
        border-radius: 8px;
        box-shadow: 0 2px 12px rgba(15, 23, 42, 0.06);
        border: 1px solid #cbd5e1;
        border-top: 4px solid #142b4d;
    }
    .header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        text-align: center;
        border-bottom: 2px solid #0e1e36;
        box-shadow: 0 2px 0 #c8962e;
        padding-bottom: 14px;
        margin-bottom: 18px;
    }
    .header-seal,
    .header-seal-ssg {
        height: 58px;
        width: auto;
        object-fit: contain;
        flex-shrink: 0;
    }
    .header-text {
        flex: 1;
        min-width: 0;
    }
    .header-text h3 {
        margin: 0;
        font-size: 10.5px;
        font-weight: 700;
        color: #475569;
        letter-spacing: 1.3px;
        text-transform: uppercase;
    }
    .header-text h1 {
        margin: 3px 0 2px;
        font-size: 18px;
        font-weight: 800;
        color: #0e1e36;
    }
    .header-text h2 {
        margin: 0 0 3px;
        font-size: 12.5px;
        font-weight: 700;
        color: #142b4d;
    }
    .header-text p {
        margin: 0;
        font-size: 11px;
        color: #64748b;
    }
    .doc-heading {
        text-align: center;
        margin-bottom: 16px;
    }
    .doc-heading h2 {
        margin: 0;
        font-size: 15.5px;
        font-weight: 800;
        color: #0e1e36;
        letter-spacing: 0.4px;
        text-transform: uppercase;
    }
    .doc-heading p {
        margin: 3px 0 0;
        font-size: 11px;
        color: #475569;
    }
    .meta-bar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 18px;
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-left: 4px solid #c8962e;
        border-radius: 6px;
        padding: 10px 14px;
        margin-bottom: 16px;
        font-size: 11.5px;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .meta-bar strong {
        color: #0e1e36;
    }
    .section-title {
        font-size: 11.5px;
        font-weight: 800;
        color: #0e1e36;
        text-transform: uppercase;
        letter-spacing: 0.7px;
        border-left: 3px solid #c8962e;
        padding-left: 8px;
        margin: 18px 0 8px;
    }
    .table-wrap {
        width: 100%;
    }
    table.slip-table {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 14px;
        font-size: {$baseFont};
    }
    table.slip-table th,
    table.slip-table td {
        padding: 8px 11px;
        border: 1px solid #cbd5e1;
        text-align: left;
        vertical-align: top;
        overflow-wrap: anywhere;
    }
    table.slip-table th {
        background: #f1f5f9;
        width: 23%;
        color: #334155;
        font-weight: 700;
        font-size: 11px;
    }
    table.slip-table td {
        color: #0f172a;
    }
    table.report-table {
        width: 100%;
        border-collapse: collapse;
        font-size: {$baseFont};
        table-layout: auto;
    }
    table.report-table thead {
        display: table-header-group;
    }
    table.report-table tfoot {
        display: table-footer-group;
    }
    table.report-table tr {
        break-inside: avoid;
        page-break-inside: avoid;
    }
    table.report-table th,
    table.report-table td {
        border: 1px solid #cbd5e1;
        padding: 7px 9px;
        text-align: left;
        vertical-align: top;
        overflow-wrap: anywhere;
    }
    table.report-table th {
        background: #0e1e36;
        color: #fff;
        font-weight: 700;
        font-size: 10px;
        text-transform: uppercase;
        letter-spacing: 0.35px;
    }
    table.report-table tbody tr:nth-child(even) td {
        background: #f8fafc;
    }
    .badge {
        display: inline-block;
        font-size: 9.5px;
        font-weight: 700;
        padding: 2px 6px;
        border-radius: 4px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        color: #1e293b;
        text-transform: uppercase;
        white-space: nowrap;
    }
    .badge-navy {
        background: #eff4fa;
        border-color: #bfd0e6;
        color: #0e1e36;
    }
    .badge-gold {
        background: #fef9ec;
        border-color: #e6c67c;
        color: #854d0e;
    }
    .badge-green {
        background: #ecfdf5;
        border-color: #a7f3d0;
        color: #065f46;
    }
    .badge-red {
        background: #fef2f2;
        border-color: #fecaca;
        color: #991b1b;
    }
    .statement {
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-left: 4px solid #142b4d;
        padding: 12px 14px;
        border-radius: 6px;
        font-size: 11px;
        line-height: 1.55;
        color: #1e293b;
        margin: 18px 0;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .statement-notice {
        background: #fffbeb;
        border-color: #f59e0b;
        color: #78350f;
    }
    .signatures {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 36px;
        margin-top: 28px;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .sig-footer {
        margin-top: 26px;
        display: flex;
        justify-content: flex-end;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .sig-box {
        width: 280px;
        max-width: 100%;
        text-align: center;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    .signatures .sig-box {
        width: auto;
    }
    .sig-line {
        border-top: 1px solid #0f172a;
        margin-top: 42px;
        padding-top: 5px;
        font-size: 11.5px;
        font-weight: 700;
        color: #0f172a;
    }
    .sig-role {
        font-size: 10.5px;
        color: #475569;
        line-height: 1.4;
    }
    .doc-footer {
        margin-top: 22px;
        padding-top: 10px;
        border-top: 1px solid #cbd5e1;
        display: flex;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 10px;
        color: #64748b;
        break-inside: avoid;
        page-break-inside: avoid;
    }
    @media screen and (max-width: 720px) {
        body { padding: 10px; }
        .sheet { padding: 16px; }
        .header { flex-wrap: wrap; justify-content: center; gap: 10px; }
        .header-seal, .header-seal-ssg { height: 46px; }
        .header-text { flex-basis: 100%; order: 3; }
        .meta-bar { flex-direction: column; align-items: flex-start; gap: 5px; }
        .table-wrap { overflow-x: auto; }
        table.slip-table, table.slip-table tbody, table.slip-table tr, table.slip-table th, table.slip-table td {
            display: block;
            width: 100%;
        }
        table.slip-table tr {
            border: 1px solid #cbd5e1;
            border-bottom: none;
            margin-bottom: 10px;
        }
        table.slip-table th, table.slip-table td {
            border: none;
            border-bottom: 1px solid #cbd5e1;
            padding: 8px 10px;
        }
        .signatures { grid-template-columns: 1fr; gap: 16px; }
    }
    @page {
        size: A4 {$ori};
        margin: 12mm;
        @bottom-left {
            content: "CTU-Daanbantayan FindItBack Registry";
            font-size: 8pt;
            color: #64748b;
        }
        @bottom-right {
            content: "Page " counter(page) " of " counter(pages);
            font-size: 8pt;
            color: #64748b;
        }
    }
    @media print {
        body {
            background: #fff;
            padding: 0;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .actions-bar {
            display: none !important;
        }
        .sheet {
            box-shadow: none;
            border: none;
            border-radius: 0;
            padding: 0;
            max-width: 100%;
        }
    }
    {$extraCss}
</style>
CSS;
    }

    /**
     * Render standardized Print + Close Window + Back navigation actions bar.
     */
    function renderPrintActionsBar(?string $backUrl, string $backLabel, string $printBtnLabel): string {
        $backHtml = '';
        if ($backUrl !== null && $backUrl !== '') {
            $backHtml = '<a href="' . htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') . '" class="btn btn-back">'
                . renderIcon('arrow-left', '', 13) . ' ' . htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8') . '</a>';
        }
        $escPrint = htmlspecialchars($printBtnLabel, ENT_QUOTES, 'UTF-8');

        return '<div class="actions-bar">'
            . '<div class="actions-group">' . $backHtml . '</div>'
            . '<div class="actions-group">'
            . '<button type="button" class="btn btn-print" onclick="window.print()">' . renderIcon('printer', '', 14) . ' ' . $escPrint . '</button>'
            . '<button type="button" class="btn btn-close" onclick="window.close()">' . renderIcon('clear', '', 12) . ' Close Window</button>'
            . '</div>'
            . '</div>';
    }

    /**
     * Render official CTU–Daanbantayan Campus + SSG Seal institutional letterhead.
     */
    function renderPrintLetterhead(string $docSubtitle, string $custodyOfficeName): string {
        $base = defined('BASE_URL') ? BASE_URL : '/';
        return '<div class="header">'
            . '<img src="' . htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . 'assets/images/ctu-logo.jpg" alt="CTU Seal" class="header-seal">'
            . '<div class="header-text">'
            . '<h3>Republic of the Philippines</h3>'
            . '<h1>CEBU TECHNOLOGICAL UNIVERSITY</h1>'
            . '<h2>DAANBANTAYAN CAMPUS &middot; ' . htmlspecialchars($docSubtitle, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p>Agujo, Daanbantayan, Cebu &middot; ' . htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') . ' &middot; FindItBack Registry</p>'
            . '</div>'
            . '<img src="' . htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . 'assets/images/ssg-logo.jpg" alt="Supreme Student Government (SSG) Seal" class="header-seal-ssg">'
            . '</div>';
    }

    /**
     * Render standardized document reference footer.
     */
    function renderPrintFooter(string $docRef, string $classification = 'Official SSG Custody Registry Record'): string {
        return '<div class="doc-footer">'
            . '<span>Generated electronically via FindItBack System</span>'
            . '<span>Document Ref: ' . htmlspecialchars($docRef, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<span>' . htmlspecialchars($classification, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</div>';
    }

    /**
     * Parse optional YYYY-MM-DD date filters safely.
     *
     * @return array{from:string, to:string}
     */
    function parsePrintDateRange(?string $rawFrom, ?string $rawTo): array {
        $clean = static function (?string $d): string {
            $d = trim((string)$d);
            if ($d === '') {
                return '';
            }
            $dt = DateTime::createFromFormat('Y-m-d', $d);
            return ($dt && $dt->format('Y-m-d') === $d) ? $d : '';
        };
        $from = $clean($rawFrom);
        $to = $clean($rawTo);
        if ($from !== '' && $to !== '' && $from > $to) {
            return ['from' => $to, 'to' => $from];
        }
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Condense text cleanly for narrow multi-column printable reports.
     */
    function condensePrintText(?string $text, int $maxLen = 140, string $fallback = '—'): string {
        $clean = trim((string)preg_replace('/\s+/', ' ', (string)$text));
        if ($clean === '') {
            return $fallback;
        }
        if (mb_strlen($clean) <= $maxLen) {
            return $clean;
        }
        return mb_substr($clean, 0, $maxLen - 1) . '…';
    }

    /**
     * Summarize submitted ownership evidence & verification methods without
     * exposing private uploaded file paths, links, or sensitive tokens.
     *
     * @return array{method:string, summary_lines:string[]}
     */
    function summarizeClaimEvidenceForPrint(array $claim, array $infoRequests = []): array {
        $methods = ['Written Ownership Statement'];
        $lines = [];

        $attCount = (!empty($claim['attachment']) ? 1 : 0) + (!empty($claim['secondary_attachment']) ? 1 : 0);
        if ($attCount > 0) {
            $methods[] = 'Supporting File Attachment Review';
            $lines[] = "Private proof files attached on record: {$attCount} file(s) (confidential attachments omitted from printed copy).";
        } elseif (!empty($claim['photo_unavailable'])) {
            $methods[] = 'Non-Photo Identifying Description';
            $lines[] = 'Claimant indicated no photograph available; alternative descriptive evidence submitted.';
        }

        if (trim((string)($claim['evidence'] ?? '')) !== '') {
            $methods[] = 'Supplemental Text Evidence';
            $lines[] = 'Supplemental Evidence Note: ' . condensePrintText($claim['evidence'], 260);
        }

        if (function_exists('parseAlternativeEvidence') && !empty($claim['alternative_evidence'])) {
            $alt = parseAlternativeEvidence($claim['alternative_evidence']);
            $altParts = [];
            foreach ([
                'brand_model'          => 'Brand/Model',
                'color_size'           => 'Color/Size',
                'unique_marks'         => 'Unique Marks',
                'contents_accessories' => 'Contents',
                'purchase_info'        => 'Acquisition Note',
                'verification_answers' => 'Verification Answers',
            ] as $key => $lbl) {
                if (!empty($alt[$key])) {
                    $altParts[] = $lbl . ': ' . condensePrintText($alt[$key], 90);
                }
            }
            if (!empty($alt['owner_only_details'])) {
                $altParts[] = 'Confidential Owner-Only Clue: Provided on record';
            }
            if (!empty($altParts)) {
                $methods[] = 'Structured Ownership Details';
                $lines[] = implode(' | ', $altParts);
            }
        }

        if (!empty($claim['admin_verification_questions']) || !empty($infoRequests)) {
            $methods[] = 'Custodian Clarification / Q&A';
        }
        if (!empty($claim['released_at'])) {
            $methods[] = 'In-Person Campus ID Check & Handover';
        }

        return [
            'method'        => implode(' · ', array_values(array_unique($methods))),
            'summary_lines' => $lines,
        ];
    }
}
