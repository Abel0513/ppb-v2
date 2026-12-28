<!DOCTYPE html>
<html lang="zh-TW">
<head>
        <meta charset="UTF-8">
    <title>分析師薪資</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Microsoft JhengHei", sans-serif;
            background: #f6f8fb;
            color: #0f172a;
        }

        .page-wrap {
            width: 100%;
            max-width: 980px;
            margin: 0 auto;
            padding: 28px 20px 40px;
        }

        .top-panel {
            background: #ffffff;
            border: 1px solid #cfd8e3;
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 18px;
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.04);
        }

        .tools-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .search-bar {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .search-input {
            height: 38px;
            width: 220px;
            border: 1px solid #cfd8e3;
            background: #ffffff;
            color: #334155;
            border-radius: 8px;
            padding: 0 12px;
            font-size: 14px;
            outline: none;
        }

        .search-input:focus {
            border-color: #94a3b8;
            box-shadow: 0 0 0 3px rgba(148, 163, 184, 0.18);
        }

        .btn {
            height: 38px;
            padding: 0 16px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            transition: 0.15s ease;
        }

        .btn-primary {
            background: #334155;
            color: #ffffff;
        }

        .btn-primary:hover {
            background: #1e293b;
            transform: translateY(-1px);
        }

        .btn-light {
            background: #ffffff;
            color: #64748b;
            border: 1px solid #cfd8e3;
        }

        .btn-light:hover {
            background: #f8fafc;
            transform: translateY(-1px);
        }

        .tabs {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .tab {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 38px;
            padding: 0 15px;
            border-radius: 999px;
            border: 1px solid #cfd8e3;
            background: #ffffff;
            color: #475569;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: 0.15s ease;
            user-select: none;
        }

        .tab:hover {
            transform: translateY(-1px);
            background: #f8fafc;
            color: #1e293b;
        }

        .tab.active {
            background: #334155;
            border-color: #334155;
            color: #ffffff;
            box-shadow: 0 8px 18px rgba(51, 65, 85, 0.16);
        }

        .table-card {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #cfd8e3;
            overflow: hidden;
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.05);
        }

        .table-scroll {
            width: 100%;
            overflow-x: auto;
        }

        .salary-table {
            width: 100%;
            min-width: 880px;
            border-collapse: separate;
            border-spacing: 0;
            background: #ffffff;
        }
        
        .salary-table thead th:first-child,
        .salary-table tbody td:first-child,
        .salary-table tfoot td:first-child {
            width: 170px;
            min-width: 170px;
            max-width: 170px;
        }

        .salary-table thead th {
            background: #eef2f7;
            color: #334155;
            font-size: 14px;
            font-weight: 700;
            text-align: center;
            padding: 14px 10px;
            border-right: 1px solid #c9d3df;
            border-bottom: 1px solid #bfcbd8;
            white-space: nowrap;
        }

        .salary-table thead th:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .salary-table tbody td {
            padding: 14px 10px;
            text-align: center;
            font-size: 14px;
            color: #334155;
            border-bottom: 1px solid #dbe3ec;
            border-right: 1px solid #dbe3ec;
            white-space: nowrap;
            font-weight: 400;
        }

        .salary-table tbody td:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .salary-table tbody tr:nth-child(even) {
            background: #fbfcfe;
        }

        .salary-table tbody tr:hover {
            background: #eef3f8;
        }

        .salary-table thead th:nth-child(8) {
            background: #f3ead7;
            color: #3f3320;
            border-left: 1px solid #d8c7a7;
            border-right: 1px solid #d8c7a7;
        }

        .salary-table tbody td:nth-child(8) {
            background: #fff8ea;
            color: #3f3320;
            border-left: 1px solid #e0cfad;
            border-right: 1px solid #e0cfad;
        }

        .salary-table tbody tr:nth-child(even) td:nth-child(8) {
            background: #fbf1dd;
        }

        .salary-table tbody tr:hover td:nth-child(8) {
            background: #f5e6c7;
        }

        /* ===== 總計列：同 index 樣式 ===== */
        .salary-table tfoot td {
            padding: 16px 10px;
            text-align: center;
            font-size: 14px;
            color: #e2e8f0;
            border-top: 2px solid #334155;
            border-right: 1px solid #3f4c61;
            background: #334155;
            font-weight: 600;
            white-space: nowrap;
        }
        
        .salary-table tfoot td:first-child {
            text-align: left;
            padding-left: 18px;
        }
        
        .salary-table tfoot td.total-label {
            background: #1e293b;
            color: #ffffff;
            font-weight: 700;
            letter-spacing: 2px;
        }
        
        .salary-table tfoot td.total-value {
            background: #334155;
            color: #f1f5f9;
            font-size: 15px;
            font-weight: 600;
        }
        
        .salary-table tfoot td.total-value.total-negative {
            color: #fca5a5;
        }
        
        .salary-table tfoot td.total-salary {
            background: #b7791f;
            color: #ffffff;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.5px;
            border-left: 1px solid #d69e2e;
            border-right: 1px solid #d69e2e;
        }
        
        
        .member-name {
            display: inline-flex;
            align-items: center;
            font-size: 15px;
            font-weight: 500;
            color: #0f172a;
        }

        .analyst-link {
            font-weight: 600;
            color: #3730a3;
            text-decoration: none;
        }

        .analyst-link:hover {
            color: #4f46e5;
            text-decoration: underline;
        }

        .salary-cell {
            font-size: 15px;
            letter-spacing: 0.2px;
            font-weight: 500;
            color: #3f3320;
        }

        .empty-row {
            text-align: center !important;
            color: #94a3b8;
            font-weight: 400;
            padding: 32px !important;
        }

        .amount-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 52px;
            color: #1e40af;
            cursor: pointer;
            text-decoration: none;
            border-bottom: 1px dashed #93c5fd;
        }

        .amount-link:hover {
            color: #1d4ed8;
            border-bottom-color: #1d4ed8;
        }

        .amount-link.amount-negative {
            color: #e60012 !important;
            border-bottom-color: #e60012;
            font-weight: 600;
        }

        .amount-link.amount-negative:hover {
            color: #b00000 !important;
            border-bottom-color: #b00000;
        }

        .detail-modal-mask {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 99999;
            background: rgba(15, 23, 42, 0.42);
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .detail-modal-mask.active {
            display: flex;
        }

        .detail-modal {
            width: 880px;
            max-width: 100vw;
            max-height: 86vh;
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        .detail-modal-header {
            padding: 16px 20px;
            border-bottom: 1px solid #dbe3ec;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f8fafc;
        }

        .detail-modal-title {
            font-size: 16px;
            font-weight: 700;
            color: #0f172a;
        }

        .detail-modal-subtitle {
            margin-top: 4px;
            font-size: 13px;
            color: #64748b;
            font-weight: 400;
        }

        .detail-modal-close {
            background: #ffffff;
            border: 1px solid #cfd8e3;
            color: #475569;
            width: 34px;
            height: 34px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 20px;
            line-height: 1;
        }

        .detail-modal-close:hover {
            background: #f1f5f9;
        }

        .detail-modal-body {
            padding: 16px 20px 20px;
            overflow: auto;
        }

        .detail-summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #fff8ea;
            border: 1px solid #e0cfad;
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 14px;
            color: #3f3320;
        }

        .detail-summary-label {
            font-size: 13px;
            color: #6b5b3e;
        }

        .detail-summary-value {
            font-size: 20px;
            font-weight: 700;
        }

        .detail-table {
            width: 100%;
            min-width: 760px;
            table-layout: fixed;
            border-collapse: collapse;
            background: #ffffff;
        }

        .detail-table th,
        .detail-table td {
            border: 1px solid #dbe3ec;
            text-align: center;
            white-space: nowrap;
            font-size: 13px;
            padding: 10px 8px;
        }

        .detail-table th {
            background: #eef2f7;
            color: #334155;
            font-weight: 700;
            border-color: #c9d3df;
        }

        .detail-table td {
            background: #ffffff;
            color: #334155;
            font-weight: 400;
        }

        .detail-table tbody tr:nth-child(even) td {
            background: #fbfcfe;
        }

        .detail-table tbody tr:hover td {
            background: #f8fafc;
        }

        .detail-table th.col-game,
        .detail-table td.col-game {
            width: 90px;
        }

        .detail-table th.col-date,
        .detail-table td.col-date {
            width: 70px;
        }

        .detail-table th.col-matchup,
        .detail-table td.col-matchup {
            width: auto;
        }

        .detail-table th.col-type,
        .detail-table td.col-type,
        .detail-table th.col-result,
        .detail-table td.col-result {
            width: 86px;
        }

        .detail-table th.col-base,
        .detail-table td.col-base,
        .detail-table th.col-target,
        .detail-table td.col-target,
        .detail-table th.col-total,
        .detail-table td.col-total {
            width: 92px;
        }

        .detail-table th.col-long-pay,
        .detail-table td.col-long-pay,
        .detail-table th.col-video-pay,
        .detail-table td.col-video-pay {
            width: 110px;
        }

        .detail-table td.matchup-td {
            text-align: left;
            white-space: normal;
            line-height: 1.45;
        }

        .detail-table th.col-total,
        .detail-table th.col-long-pay,
        .detail-table th.col-video-pay {
            background: #f3ead7;
            color: #3f3320;
            border-color: #d8c7a7;
        }

        .detail-table td.detail-pay-total,
        .detail-table td.col-long-pay,
        .detail-table td.col-video-pay {
            background: #fff8ea !important;
            color: #3f3320;
            font-weight: 600;
            border-color: #e0cfad;
        }

        .detail-table th.col-deduct,
        .detail-table td.col-deduct {
            width: 100px;
        }

        .detail-table th.col-deduct {
            background: #f8e7e7;
            color: #7f1d1d;
            border-color: #e7b8b8;
        }

        .detail-table td.col-deduct {
            background: #fff5f5 !important;
            color: #e60012;
            font-weight: 600;
            border-color: #efcaca;
        }

        .detail-result-win {
            color: #1d4ed8 !important;
            font-weight: 900;
        }

        .detail-result-lose {
            color: #dc2626 !important;
            font-weight: 900;
        }

        .detail-empty {
            padding: 28px;
            text-align: center;
            color: #94a3b8;
            font-size: 14px;
        }
    </style>
</head>

<body>
@php $category=$category??'analyst'; @endphp
@php $columns=$columns??[]; @endphp
@include('ppb.rating.payroll')
@if($category==='analyst')
<div class="page-wrap" style="padding-top:0">

    <div class="top-panel">
        <div class="tools-row">
            <div class="search-bar">
                <input type="text" id="searchName" class="search-input" placeholder="搜尋分析師名稱">
                <button class="btn btn-primary" onclick="doSearch()">搜尋</button>
                <button class="btn btn-light" onclick="resetSearch()">重置</button>
            </div>

            <div class="tabs">
                @php
$displayMonthCount = 0;
                    $realCurrentMonth = now('Asia/Taipei')->format('Y-m');

                    foreach ($monthList as $m):
                        if ($m['value'] === $realCurrentMonth) {
                            continue;
                        }

                        if ($displayMonthCount >= 5) {
                            break;
                        }

                        $displayMonthCount++;

@endphp
                    <div class="tab {{ $m['value'] === $currentMonth ? 'active' : '' }}"
                         data-month="{{ $m['value'] }}">
                        {{ $m['label'] }}
                    </div>
                @php
endforeach;
@endphp
            </div>
        </div>
    </div>

    <div class="table-card">
        <div class="table-scroll">
            <table class="salary-table">
                <thead>
                    <tr>
                        <th>分析師</th>
                        <th>短文分析</th>
                        <th>遲到</th>
                        <th>曠職</th>
                        <th>長文分析</th>
                        <th>影音費</th>
                        <th>其他</th>
                        <th>合計薪資</th>
                    </tr>
                </thead>

                @php
$totalShort  = 0;
                $totalLate   = 0;
                $totalAbsent = 0;
                $totalLong   = 0;
                $totalVideo  = 0;
                $totalSalary = 0;

                if (!empty($list)) {
                    foreach ($list as $sumItem) {
                        $totalShort  += intval($sumItem['short_analysis']);
                        $totalLate   += intval($sumItem['late_amount']);
                        $totalAbsent += intval($sumItem['absent_amount']);
                        $totalLong   += intval($sumItem['long_analysis']);
                        $totalVideo  += intval($sumItem['video_fee']);
                        $totalSalary += intval($sumItem['total_salary']);
                    }
                }

@endphp

                <tbody id="tableBody">
                    @php
if (!empty($list)):
@endphp
                        @php
foreach ($list as $item):
@endphp
                            @php
$lateAmount   = intval($item['late_amount']);
                                $absentAmount = intval($item['absent_amount']);

@endphp
                            <tr data-initial="{{ json_encode($item) }}" data-subject-key="{{ $item['subject_key'] }}" data-summary-url="{{ $item['summary_url'] }}" data-name="{{ $item['member_name'] }}">
                                <td style="white-space:normal">
                                    <span class="member-name">
                                        <a href="{{ $item['analyst_url'] }}" target="_top"
                                           class="analyst-link">
                                            {{ $item['member_name'] }}
                                        </a>
                                    </span>{{ \App\Services\Ppb\Labor\PayrollMonths::besideName($analystPeriods[$item['native_id'] ?? 0] ?? null) }}
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openShortPickDetail(@js($item['subject_key']), @js($item['member_name']))">
                                        {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'short_analysis') }}
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link {{ $lateAmount < 0 ? 'amount-negative' : '' }}"
                                          onclick="openAbsenceDetail(@js($item['subject_key']), @js($item['member_name']))">
                                        {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'late_amount') }}
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link {{ $absentAmount < 0 ? 'amount-negative' : '' }}"
                                          onclick="openAbsenceDetail(@js($item['subject_key']), @js($item['member_name']))">
                                        {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'absent_amount') }}
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openLongPickDetail(@js($item['subject_key']), @js($item['member_name']))">
                                        {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'long_analysis') }}
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openVideoDetail(@js($item['subject_key']), @js($item['member_name']))">
                                        {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'video_fee') }}
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link" role="button" tabindex="0" data-other-key="{{ $item['subject_key'] }}" data-other-name="{{ $item['member_name'] }}" data-other-url="{{ $item['other_url'] ?? route('ppb.rating.other.index',['type'=>explode(':',$item['subject_key'])[0],'id'=>$item['analyst_id']]) }}">
                                        {{ (int)($item['other_amount'] ?? 0) }}
                                    </span>
                                </td>

                                <td class="salary-cell">
                                    {{ \App\Services\Ppb\RatingPagePresenter::amount($item,'total_salary') }}
                                </td>
                            </tr>
                        @php
endforeach;
@endphp
                    @php
else:
@endphp
                        <tr>
                            <td colspan="8" class="empty-row">目前沒有資料</td>
                        </tr>
                    @php
endif;
@endphp
                </tbody>

                <tfoot>
                    <tr>
                        <td class="total-label">總計</td>
                        <td class="total-value">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'short_analysis') }}</td>
                        <td class="total-value {{ $totalLate < 0 ? 'total-negative' : '' }}">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'late_amount') }}</td>
                        <td class="total-value {{ $totalAbsent < 0 ? 'total-negative' : '' }}">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'absent_amount') }}</td>
                        <td class="total-value">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'long_analysis') }}</td>
                        <td class="total-value">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'video_fee') }}</td>
                        <td class="total-value">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'other_amount') }}</td>
                        <td class="total-salary">{{ \App\Services\Ppb\RatingPagePresenter::total($list,'total_salary') }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>

<div class="detail-modal-mask" id="detailModal">
    <div class="detail-modal">
        <div class="detail-modal-header">
            <div>
                <div class="detail-modal-title" id="detailTitle">分析明細</div>
                <div class="detail-modal-subtitle" id="detailSubtitle">-</div>
            </div>
            <button type="button" class="detail-modal-close" onclick="closeDetailModal()">×</button>
        </div>

        <div class="detail-modal-body">
            <div class="detail-summary">
                <div>
                    <div class="detail-summary-label" id="detailSummaryLabel">總金額</div>
                </div>
                <div class="detail-summary-value" id="detailTotal">0</div>
            </div>

            <div id="detailContent">
                <div class="detail-empty">載入中...</div>
            </div>
        </div>
    </div>
</div>

<script>
var currentMonth = '{{ $currentMonth }}';

document.querySelectorAll('.tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        var selectedMonth = this.getAttribute('data-month');

        if (selectedMonth && selectedMonth !== currentMonth) {
            window.location.href = '{{ route('ppb.rating.salary.page') }}?month=' + selectedMonth;
        }
    });
});

function doSearch() {
    var name = document.getElementById('searchName').value.toLowerCase();

    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        var rowName = (row.getAttribute('data-name') || '').toLowerCase();
        row.style.display = (name === '' || rowName.indexOf(name) !== -1) ? '' : 'none';
    });
}

function resetSearch() {
    document.getElementById('searchName').value = '';

    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        row.style.display = '';
    });
}

function openShortPickDetail(analystId, analystName) {
    openDetailBase(analystName + '｜短文分析明細', '短文分析總金額');

    ajaxGet('{{ route('ppb.rating.detail.short') }}', analystId, function(res) {
        setDetailResult(res, '短文分析明細');
        renderShortPickRows(res.rows || []);
    });
}

function openLongPickDetail(analystId, analystName) {
    openDetailBase(analystName + '｜長文分析明細', '長文分析總金額');

    ajaxGet('{{ route('ppb.rating.detail.long') }}', analystId, function(res) {
        setDetailResult(res, '長文分析明細');
        renderLongPickRows(res.rows || []);
    });
}

function openVideoDetail(analystId, analystName) {
    openDetailBase(analystName + '｜影音費明細', '影音費總金額');

    ajaxGet('{{ route('ppb.rating.detail.video') }}', analystId, function(res) {
        setDetailResult(res, '影音費明細');
        renderVideoRows(res.rows || []);
    });
}

function openAbsenceDetail(analystId, analystName) {
    openDetailBase(analystName + '｜遲到 / 曠職明細', '遲到 / 曠職扣款總額');

    ajaxGet('{{ route('ppb.rating.detail.absence') }}', analystId, function(res) {
        setDetailResult(res, '遲到 / 曠職明細');
        renderAbsenceRows(res.rows || []);
    });
}

function openDetailBase(titleText, summaryLabel) {
    document.getElementById('detailTitle').innerText = titleText;
    document.getElementById('detailSubtitle').innerText = '月份：' + currentMonth;
    document.getElementById('detailSummaryLabel').innerText = summaryLabel;
    document.getElementById('detailTotal').innerText = '0';
    document.getElementById('detailContent').innerHTML = '<div class="detail-empty">載入中...</div>';

    document.getElementById('detailModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function ajaxGet(url, analystId, successCallback) {
    var content = document.getElementById('detailContent');
    var xhr = new XMLHttpRequest();

    xhr.open('GET', url + '?analyst_id=' + encodeURIComponent(analystId) + '&month=' + encodeURIComponent(currentMonth), true);

    xhr.onload = function() {
        if (xhr.status !== 200) {
            content.innerHTML = '<div class="detail-empty">載入失敗，請稍後再試</div>';
            return;
        }

        var res;

        try {
            res = JSON.parse(xhr.responseText);
        } catch (e) {
            content.innerHTML = '<div class="detail-empty">資料格式錯誤</div>';
            return;
        }

        if (res.code != 1) {
            content.innerHTML = '<div class="detail-empty">' + (res.msg || '查詢失敗') + '</div>';
            return;
        }

        successCallback(res);
    };

    xhr.onerror = function() {
        content.innerHTML = '<div class="detail-empty">網路錯誤，請稍後再試</div>';
    };

    xhr.send();
}

function setDetailResult(res, suffixTitle) {
    document.getElementById('detailTitle').innerText = res.analyst + '｜' + suffixTitle;
    document.getElementById('detailSubtitle').innerText = '月份：' + res.month;
    document.getElementById('detailTotal').innerText = parseInt(res.totalPay || 0, 10);
}

function renderShortPickRows(rows) {
    var content = document.getElementById('detailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有短文分析資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead><tr>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-type">類型</th>';
    html += '<th class="col-result">推薦結果</th>';
    html += '<th class="col-base">短文費用</th>';
    html += '<th class="col-target">勝場加給</th>';
    html += '<th class="col-total">小計</th>';
    html += '</tr></thead><tbody>';

    rows.forEach(function(row) {
        var resultClass = '';

        if (row.result === '勝') {
            resultClass = ' detail-result-win';
        } else if (row.result === '敗') {
            resultClass = ' detail-result-lose';
        }

        html += '<tr>';
        html += '<td class="col-game"' + (row.gameNoUnverified ? ' title="待查證：賽事編號來源"' : '') + '>' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-date">' + escapeHtml(row.gameDate) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.type) + '</td>';
        html += '<td class="col-result' + resultClass + '">' + escapeHtml(row.result) + '</td>';
        html += '<td class="col-base">' + parseInt(row.basePay || 0, 10) + '</td>';
        html += '<td class="col-target">' + parseInt(row.targetPay || 0, 10) + '</td>';
        html += '<td class="col-total detail-pay-total">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody></table></div>';
    content.innerHTML = html;
}

function renderLongPickRows(rows) {
    var content = document.getElementById('detailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有長文分析資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead><tr>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-long-pay">長文費用</th>';
    html += '</tr></thead><tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-game"' + (row.gameNoUnverified ? ' title="待查證：賽事編號來源"' : '') + '>' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-date">' + escapeHtml(row.gameDate) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-long-pay">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody></table></div>';
    content.innerHTML = html;
}

function renderVideoRows(rows) {
    var content = document.getElementById('detailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有影音費資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead><tr>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-type">星期</th>';
    html += '<th class="col-video-pay">影音費用</th>';
    html += '</tr></thead><tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-date">' + escapeHtml(row.date) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.week) + '</td>';
        html += '<td class="col-video-pay">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody></table></div>';
    content.innerHTML = html;
}

function renderAbsenceRows(rows) {
    var content = document.getElementById('detailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有遲到 / 曠職資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead><tr>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-type">類型</th>';
    html += '<th class="col-deduct">扣款</th>';
    html += '</tr></thead><tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-date">' + escapeHtml(row.date) + '</td>';
        html += '<td class="col-game">' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.type) + '</td>';
        html += '<td class="col-deduct">' + parseInt(row.deductAmount || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody></table></div>';
    content.innerHTML = html;
}

function closeDetailModal() {
    document.getElementById('detailModal').classList.remove('active');
    document.body.style.overflow = '';
}

document.getElementById('detailModal').addEventListener('click', function(e) {
    if (e.target === this) {
        closeDetailModal();
    }
});

function escapeHtml(text) {
    text = text === null || text === undefined ? '' : String(text);

    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
</script>

@include('ppb.rating.progressive')
@include('ppb.rating.other-fees')
@endif
</body>
</html>
