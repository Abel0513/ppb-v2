<?php
namespace App\Services\Ppb\Labor;

/** Literal template/table renderer from owner-provided LaborRewardPdfController:969–1070,1429–1903.
 * Legacy controller remains outside git; paths point only to our packaged logo.
 */
final class SalaryRewardTemplate
{
    public function data(string $name,string $targetMonth,array $details): array
    {
        $shortStats=$details['short']; $longStats=$details['long'];
        $videoStats=$details['video']; $absenceStats=$details['absence'];

        $shortRows = array();
        foreach ($shortStats['rows'] as $row) {
            $shortRows[] = array(
                'game_no'    => $row['gameNo'],
                'game_date'  => $row['gameDate'],
                'match_name' => $row['matchup'],
                'type'       => $row['type'],
                'result'     => $row['result'],
                'base_fee'   => $row['basePay'],
                'win_bonus'  => $row['targetPay'],
            );
        }

        $longRows = array();
        foreach ($longStats['rows'] as $row) {
            $longRows[] = array(
                'game_no'    => $row['gameNo'],
                'game_date'  => $row['gameDate'],
                'match_name' => $row['matchup'],
                'long_fee'   => $row['pay'],
            );
        }

        $videoRows = array();
        foreach ($videoStats['rows'] as $row) {
            $videoRows[] = array(
                'date'      => $row['date'],
                'week_name' => $row['week'],
                'video_fee' => $row['pay'],
            );
        }

        $absenceRows = array();
        foreach ($absenceStats['rows'] as $row) {
            $absenceRows[] = array(
                'date'         => $row['date'],
                'game_no'      => $row['gameNo'],
                'match_name'   => $row['matchup'],
                'absence_type' => $row['type'],
                'deduct_fee'   => $row['deductAmount'],
            );
        }

        return $this->headerData($name, $targetMonth) + array(
            'pay_month' => $targetMonth,
            'sections' => array(
                array(
                    'title' => '一、短文分析',
                    'columns' => array(
                        array('key' => 'game_no',    'label' => '場次',     'align' => 'center', 'width' => '11%'),
                        array('key' => 'game_date',  'label' => '日期',     'align' => 'center', 'width' => '10%'),
                        array('key' => 'match_name', 'label' => '對戰組合', 'align' => 'left',   'width' => '35%'),
                        array('key' => 'type',       'label' => '類型',     'align' => 'center', 'width' => '12%'),
                        array('key' => 'result',     'label' => '結果',     'align' => 'center', 'width' => '10%'),
                        array('key' => 'base_fee',   'label' => '短文費用', 'align' => 'right',  'width' => '11%', 'money' => true),
                        array('key' => 'win_bonus',  'label' => '勝場加給', 'align' => 'right',  'width' => '11%', 'money' => true),
                    ),
                    'rows'       => $shortRows,
                    'sum_fields' => array('base_fee', 'win_bonus'),
                    'empty_text' => '本月份無短文分析資料',
                ),

                array(
                    'title' => '二、長文分析',
                    'columns' => array(
                        array('key' => 'game_no',    'label' => '場次',     'align' => 'center', 'width' => '15%'),
                        array('key' => 'game_date',  'label' => '日期',     'align' => 'center', 'width' => '15%'),
                        array('key' => 'match_name', 'label' => '對戰組合', 'align' => 'left',   'width' => '50%'),
                        array('key' => 'long_fee',   'label' => '長文費用', 'align' => 'right',  'width' => '20%', 'money' => true),
                    ),
                    'rows'       => $longRows,
                    'sum_fields' => array('long_fee'),
                    'empty_text' => '本月份無長文分析資料',
                ),

                array(
                    'title' => '三、影音費',
                    'columns' => array(
                        array('key' => 'date',      'label' => '日期',     'align' => 'center', 'width' => '30%'),
                        array('key' => 'week_name', 'label' => '場次',     'align' => 'center', 'width' => '45%'),
                        array('key' => 'video_fee', 'label' => '來賓費用', 'align' => 'right',  'width' => '25%', 'money' => true),
                    ),
                    'rows'       => $videoRows,
                    'sum_fields' => array('video_fee'),
                    'empty_text' => '本月份無影音費資料',
                ),

                array(
                    'title' => '四、遲到 / 曠職',
                    'columns' => array(
                        array('key' => 'date',         'label' => '日期',     'align' => 'center', 'width' => '15%'),
                        array('key' => 'game_no',      'label' => '場次',     'align' => 'center', 'width' => '15%'),
                        array('key' => 'match_name',   'label' => '對戰組合', 'align' => 'left',   'width' => '40%'),
                        array('key' => 'absence_type', 'label' => '缺勤類型', 'align' => 'center', 'width' => '15%'),
                        array('key' => 'deduct_fee',   'label' => '應扣金額', 'align' => 'right',  'width' => '15%', 'money' => true),
                    ),
                    'rows'       => $absenceRows,
                    'sum_fields' => array('deduct_fee'),
                    'empty_text' => '本月份無遲到 / 曠職扣款',
                ),
            ),
        );
    }

    private function headerData(string $name, string $targetMonth): array
    {
        return array(
            'company_name'  => '中華民國運動彩券發展協會',
            'salary_month'  => $this->formatChineseMonth($targetMonth),
            'report_title'  => '勞務報酬單',
            'analyst_name'  => $name,
            'logo_path'     => public_path('Public/ui/images/LOGO3.png'),
        );
    }

    public function staffHeader(string $name, string $month, string $label): string
    {
        return '<style>' . $this->headerStyles() . '</style>' . $this->header($this->headerData($name, $month), $label);
    }

    private function headerStyles(): string
    {
        return '    .page-header {
        width: 100%;
        padding-bottom: 14px;
        margin-bottom: 18px;
        border-bottom: 1.5px solid #111827;
    }

    .header-table {
        width: 100%;
        border-collapse: collapse;
    }

    .header-logo-cell {
        width: 115px;
        vertical-align: middle;
        text-align: left;
    }

    .logo {
        width: 96px;
        height: auto;
    }

    .logo-placeholder {
        width: 88px;
        height: 48px;
        border: 1px solid #c4c4c4;
        text-align: center;
        line-height: 48px;
        font-size: 12px;
        font-weight: bold;
        color: #777;
    }

    .company-name {
        font-size: 24px;
        font-weight: bold;
        letter-spacing: 1.5px;
        color: #111827;
        margin-bottom: 6px;
    }

    .meta-box {
        margin-top: 4px;
        font-size: 12.5px;
        color: #111827;
    }

    .meta-row {
        margin-bottom: 3px;
        line-height: 1.35;
    }

    .meta-label {
        display: inline-block;
        width: 74px;
        font-weight: bold;
        color: #374151;
    }

    .meta-value {
        font-weight: bold;
        color: #111827;
    }';
    }

    private function header(array $data, string $label = '分析師'): string
    {
        $logoHtml = '';

        if (!empty($data['logo_path']) && file_exists($data['logo_path'])) {
            $logoHtml = '<img class="logo" src="' . $this->e($data['logo_path']) . '">';
        } else {
            $logoHtml = '<div class="logo-placeholder">LOGO</div>';
        }

        return '<div class="page-header">
    <table class="header-table">
        <tr>
            <td class="header-logo-cell">' . $logoHtml . '</td>
            <td>
                <div class="company-name">' . $this->e($data['company_name']) . '</div>
                <div class="meta-box">
                    <div class="meta-row">
                        <span class="meta-label">薪資月份：</span>
                        <span class="meta-value">' . $this->e($data['salary_month'] . $data['report_title']) . '</span>
                    </div>
                    <div class="meta-row">
                        <span class="meta-label">' . $this->e($label) . '：</span>
                        <span class="meta-value">' . $this->e($data['analyst_name']) . '</span>
                    </div>
                </div>
            </td>
        </tr>
    </table>
</div>';
    }

    public function render($data)
    {
        $sectionsHtml = '';
        $summaryRows = array();

        foreach ($data['sections'] as $section) {
            $sectionTotal = $this->getSectionTotal($section);

            $summaryRows[] = array(
                'title'  => $this->cleanSectionTitle($section['title']),
                'amount' => $sectionTotal,
            );

            $sectionsHtml .= $this->renderSectionTable($section, $sectionTotal);
        }

        foreach($data['other_fees']??[] as $fee) {
            $summaryRows[]=['title'=>$fee['title'].($fee['include_in_labor']?'':'（不記勞報）'),'amount'=>$fee['amount']];
        }
        $summaryRows[] = array(
            'title'    => '總合計',
            'amount'   => $this->grandTotal($data),
            'is_total' => true,
        );

        $summaryHtml = $this->renderSummaryTable($summaryRows);

        $html = '
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
    body {
        font-family: "Noto Sans CJK TC", "Microsoft JhengHei", sans-serif;
        font-size: 11px;
        color: #1f2933;
        background: #ffffff;
    }

' . $this->headerStyles() . '

    .section {
        margin-top: 14px;
        page-break-inside: auto;
    }

    .section-title {
        font-size: 14px;
        font-weight: bold;
        margin-bottom: 7px;
        padding: 7px 10px;
        background: #f6f7f9;
        border-left: 4px solid #111827;
        color: #111827;
        letter-spacing: 0.5px;
    }

    table.data-table {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
        margin-bottom: 8px;
    }

    table.data-table thead {
        display: table-header-group;
    }

    table.data-table th {
        background: #374151;
        color: #ffffff;
        font-size: 10.5px;
        padding: 6px 5px;
        border: 1px solid #374151;
        text-align: center;
        font-weight: bold;
        line-height: 1.25;
    }

    table.data-table td {
        padding: 6px 6px;
        border: 1px solid #d7dce2;
        vertical-align: middle;
        word-break: break-all;
        line-height: 1.35;
        color: #1f2933;
    }

    table.data-table tbody tr:nth-child(even) td {
        background: #fbfbfc;
    }

    table.data-table tbody tr:nth-child(odd) td {
        background: #ffffff;
    }

    .text-left {
        text-align: left;
    }

    .text-center {
        text-align: center;
    }

    .text-right {
        text-align: right;
    }

    .amount-negative {
        color: #d00000;
        font-weight: bold;
    }

    .empty-row {
        text-align: center;
        color: #6b7280;
        padding: 13px;
        background: #fbfbfc !important;
    }

    .subtotal-row td {
        background: #f8f4e8 !important;
        font-weight: bold;
        border-top: 1.8px solid #111827 !important;
        color: #111827;
        padding-top: 7px;
        padding-bottom: 7px;
    }

    .summary-section {
        margin-top: 18px;
        page-break-inside: avoid;
    }

    .summary-table {
        width: 48%;
        margin-left: auto;
        border-collapse: collapse;
    }

    .summary-table th {
        background: #374151;
        color: #ffffff;
        padding: 7px;
        border: 1px solid #374151;
        font-size: 11px;
    }

    .summary-table td {
        padding: 8px;
        border: 1px solid #d7dce2;
        font-size: 11.5px;
    }

    .summary-table tr:nth-child(even) td {
        background: #fbfbfc;
    }

    .summary-total td {
        background: #111827 !important;
        color: #ffffff;
        font-size: 13.5px;
        font-weight: bold;
        border-color: #111827 !important;
    }

    .footer-note {
        margin-top: 16px;
        font-size: 9.5px;
        color: #8a8f98;
        text-align: right;
    }
</style>
</head>
<body>

' . $this->header($data) . '

' . $sectionsHtml . '

' . $summaryHtml . '
' . (isset($data['carry']) ? '<p>'.$this->e(PayrollMonths::label($data['carry'])).'</p>' : '') . '

<div class="footer-note">
    本報酬單由系統自動產生
</div>

</body>
</html>';

        return $html;
    }

    private function renderSectionTable($section, $sectionTotal)
    {
        $columns = isset($section['columns']) ? $section['columns'] : array();
        $rows    = isset($section['rows']) ? $section['rows'] : array();

        if (empty($columns) && !empty($rows)) {
            $columns = $this->guessColumnsFromRows($rows);
        }

        $html = '<div class="section">';
        $html .= '<div class="section-title">' . $this->e($section['title']) . '</div>';

        $html .= '<table class="data-table">';
        $html .= '<thead><tr>';

        foreach ($columns as $col) {
            $width = !empty($col['width']) ? ' style="width:' . $this->e($col['width']) . ';"' : '';
            $html .= '<th' . $width . '>' . $this->e($col['label']) . '</th>';
        }

        $html .= '</tr></thead>';
        $html .= '<tbody>';

        if (empty($rows)) {
            $emptyText = !empty($section['empty_text']) ? $section['empty_text'] : '無資料';

            $html .= '<tr>';
            $html .= '<td class="empty-row" colspan="' . count($columns) . '">' . $this->e($emptyText) . '</td>';
            $html .= '</tr>';
        } else {
            foreach ($rows as $row) {
                $html .= '<tr>';

                foreach ($columns as $col) {
                    $key   = $col['key'];
                    $align = !empty($col['align']) ? $col['align'] : 'center';
                    $class = 'text-' . $align;

                    $value = isset($row[$key]) ? $row[$key] : '';

                    if (!empty($col['money'])) {
                        $value = $this->money($value);
                    }

                    if (is_numeric(str_replace(',', '', $value)) && floatval(str_replace(',', '', $value)) < 0) {
                        $class .= ' amount-negative';
                    }

                    $html .= '<td class="' . $class . '">' . $this->e($value) . '</td>';
                }

                $html .= '</tr>';
            }
        }

        $colCount = count($columns);
        if ($colCount <= 0) {
            $colCount = 1;
        }

        $html .= '<tr class="subtotal-row">';
        $html .= '<td colspan="' . max($colCount - 1, 1) . '" class="text-right">小計</td>';
        $html .= '<td class="text-right">' . $this->e($this->money($sectionTotal)) . '</td>';
        $html .= '</tr>';

        $html .= '</tbody>';
        $html .= '</table>';
        $html .= '</div>';

        return $html;
    }

    private function renderSummaryTable($summaryRows)
    {
        $html = '<div class="summary-section">';
        $html .= '<div class="section-title">五、總合計</div>';
        $html .= '<table class="summary-table">';
        $html .= '<thead><tr><th>項目</th><th>金額</th></tr></thead>';
        $html .= '<tbody>';

        foreach ($summaryRows as $row) {
            $class = !empty($row['is_total']) ? ' class="summary-total"' : '';

            $html .= '<tr' . $class . '>';
            $html .= '<td>' . $this->e($row['title']) . '</td>';
            $html .= '<td class="text-right">' . $this->e($this->money($row['amount'])) . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        $html .= '</div>';

        return $html;
    }

    /** Same section totals and owner-added other-fee rows used by render()'s 總合計. */
    private function rawTotal(array $data): int
    {
        $total=0;
        foreach($data['sections'] as $section) $total+=$this->getSectionTotal($section);
        foreach($data['other_fees']??[] as $fee)$total+=(int)$fee['amount'];
        abort_unless(is_finite((float)$total) && floor((float)$total)===(float)$total && $total<=PHP_INT_MAX,422,'報酬總合計必須是整元。');
        return (int)$total;
    }

    public function grandTotal(array $data): int
    {
        return PayrollMonths::analystAmount($data['pay_month'] ?? '', $this->rawTotal($data));
    }

    /** Issued snapshots without other_fees keep the original section-only amount. */
    public function laborTotal(array $data): int
    {
        $total = $this->grandTotal($data);
        $month = $data['pay_month'] ?? '';
        if ($month >= PayrollMonths::ZERO_PAY_FROM && $total === 0) return 0;
        foreach($data['other_fees']??[] as $fee)if(!$fee['include_in_labor'])$total-=(int)$fee['amount'];
        return PayrollMonths::analystAmount($month, $total);
    }

    private function getSectionTotal($section)
    {
        $rows = isset($section['rows']) ? $section['rows'] : array();
        $sumFields = isset($section['sum_fields']) ? $section['sum_fields'] : array();

        $total = 0;

        foreach ($rows as $row) {
            foreach ($sumFields as $field) {
                $total += isset($row[$field]) ? floatval($row[$field]) : 0;
            }
        }

        return $total;
    }

    private function guessColumnsFromRows($rows)
    {
        $first = reset($rows);
        $columns = array();

        foreach ($first as $key => $value) {
            $columns[] = array(
                'key'   => $key,
                'label' => $key,
                'align' => is_numeric($value) ? 'right' : 'center',
            );
        }

        return $columns;
    }

    private function getMaxColumnCount($sections)
    {
        $max = 0;

        foreach ($sections as $section) {
            $count = !empty($section['columns']) ? count($section['columns']) : 0;

            if ($count > $max) {
                $max = $count;
            }
        }

        return $max;
    }

    private function cleanSectionTitle($title)
    {
        $title = preg_replace('/^[一二三四五六七八九十]+、/u', '', $title);
        return trim($title);
    }

    private function money($value)
    {
        $value = floatval($value);

        if (floor($value) == $value) {
            return number_format($value, 0);
        }

        return number_format($value, 2);
    }

    private function formatChineseMonth($month)
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return date('n月份');
        }

        $ts = strtotime($month . '-01');

        if (!$ts) {
            return date('n月份');
        }

        return date('n月份', $ts);
    }

    public function safeFileName($name)
    {
        $name = trim((string)$name);

        $name = preg_replace('/[\/\\\\\:\*\?\"\<\>\|]+/u', '-', $name);
        $name = preg_replace('/\s+/u', '_', $name);

        if ($name === '') {
            $name = 'salary';
        }

        return $name;
    }

    private function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

}
