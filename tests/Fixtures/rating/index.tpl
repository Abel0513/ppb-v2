<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <title>分析師薪資/評級異動</title>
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
            max-width: 1500px;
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

        .search-input,
        .search-select {
            height: 38px;
            border: 1px solid #cfd8e3;
            background: #ffffff;
            color: #334155;
            border-radius: 8px;
            padding: 0 12px;
            font-size: 14px;
            outline: none;
        }

        .search-input {
            width: 210px;
        }

        .search-input:focus,
        .search-select:focus {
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
            white-space: nowrap;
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

        .btn-update {
            background: #b7791f;
            color: #ffffff;
            border: 1px solid #b7791f;
        }

        .btn-update:hover {
            background: #975a16;
            border-color: #975a16;
            transform: translateY(-1px);
        }

        .btn-update:disabled {
            background: #cbd5e1;
            border-color: #cbd5e1;
            color: #ffffff;
            cursor: not-allowed;
            transform: none;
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

        .rating-table {
            width: 100%;
            min-width: 0;
            table-layout: fixed;
            border-collapse: collapse;
            background: #ffffff;
        }

        .rating-table thead th {
            background: #eef2f7;
            color: #334155;
            font-size: 13px;
            font-weight: 700;
            text-align: center;
            padding: 13px 6px;
            border-right: 1px solid #c9d3df;
            border-bottom: 1px solid #bfcbd8;
            white-space: nowrap;
        }

        .rating-table thead th:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .rating-table tbody td {
            padding: 13px 6px;
            text-align: center;
            font-size: 13px;
            color: #334155;
            border-bottom: 1px solid #dbe3ec;
            border-right: 1px solid #dbe3ec;
            white-space: nowrap;
            font-weight: 400;
        }

        .rating-table tbody td:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .rating-table tbody tr:nth-child(even) {
            background: #fbfcfe;
        }

        .rating-table tbody tr:hover {
            background: #eef3f8;
        }

        .rating-table thead th:nth-child(7) {
            background: #f3ead7;
            color: #3f3320;
            border-left: 1px solid #d8c7a7;
            border-right: 1px solid #d8c7a7;
        }

        .rating-table tbody td:nth-child(7) {
            background: #fff8ea;
            color: #3f3320;
            border-left: 1px solid #e0cfad;
            border-right: 1px solid #e0cfad;
        }

        .rating-table tbody tr:nth-child(even) td:nth-child(7) {
            background: #fbf1dd;
        }

        .rating-table tbody tr:hover td:nth-child(7) {
            background: #f5e6c7;
        }

        .rating-table th:nth-child(1),
        .rating-table td:nth-child(1) {
            width: 95px;
        }

        .rating-table th:nth-child(2),
        .rating-table td:nth-child(2),
        .rating-table th:nth-child(3),
        .rating-table td:nth-child(3),
        .rating-table th:nth-child(4),
        .rating-table td:nth-child(4),
        .rating-table th:nth-child(5),
        .rating-table td:nth-child(5),
        .rating-table th:nth-child(6),
        .rating-table td:nth-child(6) {
            width: 82px;
        }

        .rating-table th:nth-child(7),
        .rating-table td:nth-child(7) {
            width: 95px;
        }

        .rating-table th:nth-child(8),
        .rating-table td:nth-child(8),
        .rating-table th:nth-child(9),
        .rating-table td:nth-child(9) {
            width: 78px;
        }

        .rating-table th:nth-child(10),
        .rating-table td:nth-child(10) {
            width: 90px;
        }

        .rating-table th:nth-child(11),
        .rating-table td:nth-child(11),
        .rating-table th:nth-child(12),
        .rating-table td:nth-child(12),
        .rating-table th:nth-child(13),
        .rating-table td:nth-child(13) {
            width: 78px;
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

        .rating-table tfoot td {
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

        .rating-table tfoot td:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .rating-table tfoot td.total-label {
            background: #1e293b;
            color: #ffffff;
            font-weight: 700;
            letter-spacing: 2px;
        }

        .rating-table tfoot td.total-value {
            background: #334155;
            color: #f1f5f9;
            font-size: 15px;
            font-weight: 600;
        }

        .rating-table tfoot td.total-value.total-negative {
            color: #fca5a5;
        }

        .rating-table tfoot td.total-empty {
            background: #334155;
            color: #64748b;
            font-weight: 400;
        }

        .rating-table tfoot td.total-salary {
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

        .num {
            font-weight: 400;
            color: #334155;
        }

        .score-low {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 42px;
            padding: 4px 10px;
            border-radius: 999px;
            background: #dc2626;
            color: #ffffff !important;
            font-weight: 700;
        }

        .minus {
            color: #991b1b;
            font-weight: 400;
        }

        .salary-cell {
            font-size: 15px;
            letter-spacing: 0.2px;
            font-weight: 500;
            color: #3f3320;
        }

        .rank-text {
            color: #1e293b;
            font-weight: 400;
            letter-spacing: 0.3px;
        }

        .rank-empty,
        .score-empty {
            color: #94a3b8;
            font-weight: 400;
        }

        .change-status {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-width: 68px;
    height: 28px;
    padding: 0 10px;
    border-radius: 6px;
    font-size: 14px;
    font-weight: 700;
    line-height: 1;
    letter-spacing: 0.3px;
    vertical-align: middle;
}

.change-status::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 999px;
    display: inline-block;
    flex-shrink: 0;
}

/* 升級 */
.change-up {
    color: #166534;
    background: #ecfdf3;
    border-left: 3px solid #16a34a;
}

.change-up::before {
    background: #16a34a;
}

/* 降級 */
.change-down {
    color: #991b1b;
    background: #fef2f2;
    border-left: 3px solid #dc2626;
}

.change-down::before {
    background: #dc2626;
}

/* 維持 */
.change-stay {
    color: #334155;
    background: #f1f5f9;
    border-left: 3px solid #94a3b8;
}

.change-stay::before {
    background: #94a3b8;
}

/* 無資料 */
.change-none {
    color: #94a3b8;
    background: #f8fafc;
    border-left: 3px solid #cbd5e1;
}

.change-none::before {
    background: #cbd5e1;
}

.change-up {
    color: #ffffff;
    background: #15803d;
    box-shadow: 0 5px 12px rgba(21, 128, 61, 0.22);
}

.change-up::before {
    content: "▲";
    color: #ffffff;
    font-size: 13px;
}

.change-down {
    color: #ffffff;
    background: #dc2626;
    box-shadow: 0 5px 12px rgba(220, 38, 38, 0.22);
}

.change-down::before {
    content: "▼";
    color: #ffffff;
    font-size: 13px;
}

.change-stay {
    color: #334155;
    background: #e2e8f0;
}

.change-stay::before {
    content: "●";
    color: #64748b;
    font-size: 8px;
}

.change-none {
    color: #94a3b8;
    background: #f1f5f9;
    font-weight: 600;
}

.change-none::before {
    content: "–";
    color: #94a3b8;
    font-size: 14px;
}

        .change-up {
            color: #ffffff;
            background: #15803d;
            box-shadow: 0 5px 12px rgba(21, 128, 61, 0.22);
        }

        .change-up::before {
            content: "▲";
            color: #ffffff;
            font-size: 13px;
        }

        .change-down {
            color: #ffffff;
            background: #dc2626;
            box-shadow: 0 5px 12px rgba(220, 38, 38, 0.22);
        }

        .change-down::before {
            content: "▼";
            color: #ffffff;
            font-size: 13px;
        }

        .change-stay {
            color: #334155;
            background: #e2e8f0;
        }

        .change-stay::before {
            content: "●";
            color: #64748b;
            font-size: 8px;
        }

        .change-none {
            color: #94a3b8;
            background: #f1f5f9;
            font-weight: 600;
        }

        .change-none::before {
            content: "–";
            color: #94a3b8;
            font-size: 14px;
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

        .detail-result-win {
            color: #1d4ed8 !important;
            font-weight: 900;
        }

        .detail-result-lose {
            color: #dc2626 !important;
            font-weight: 900;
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
        .detail-table td.col-type {
            width: 86px;
        }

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

        .detail-table tbody tr:nth-child(even) td.detail-pay-total,
        .detail-table tbody tr:nth-child(even) td.col-long-pay,
        .detail-table tbody tr:nth-child(even) td.col-video-pay {
            background: #fbf1dd !important;
        }

        .detail-table tbody tr:hover td.detail-pay-total,
        .detail-table tbody tr:hover td.col-long-pay,
        .detail-table tbody tr:hover td.col-video-pay {
            background: #f5e6c7 !important;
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
            color: #b91c1c;
            font-weight: 600;
            border-color: #efcaca;
        }

        .detail-table tbody tr:nth-child(even) td.col-deduct {
            background: #fdecec !important;
        }

        .detail-table tbody tr:hover td.col-deduct {
            background: #fbdada !important;
        }

        .detail-empty {
            padding: 28px;
            text-align: center;
            color: #94a3b8;
            font-size: 14px;
        }

        @media (max-width: 900px) {
            .tools-row {
                align-items: flex-start;
                flex-direction: column;
            }

            .tabs {
                width: 100%;
            }
        }

        @media (max-width: 560px) {
            .search-input {
                width: 100%;
            }

            .search-bar {
                width: 100%;
            }

            .search-select,
            .btn {
                flex: 1;
            }
        }
    </style>
</head>

<body>
<div class="page-wrap">

    <div class="top-panel">
        <div class="tools-row">

            <div class="search-bar">
                <input type="text" id="searchName" class="search-input" placeholder="搜尋分析師名稱">

                <select id="searchRank" class="search-select">
                    <option value="">所有評級</option>
                    <option value="S">S</option>
                    <option value="A">A</option>
                    <option value="B">B</option>
                    <option value="C">C</option>
                    <option value="D">D</option>
                    <option value="-">無資料</option>
                </select>

                <select id="searchChange" class="search-select">
                    <option value="">所有異動</option>
                    <option value="升級">升級</option>
                    <option value="維持">維持</option>
                    <option value="降級">降級</option>
                    <option value="無資料">無資料</option>
                </select>

                <button class="btn btn-primary" onclick="doSearch()">搜尋</button>
                <button class="btn btn-light" onclick="resetSearch()">重置</button>
                <button class="btn btn-update" id="updateLatestRatingBtn" onclick="updateLatestMonthlyRating()">更新當月評級</button>
            </div>

            <div class="tabs">
                <?php
                    $displayMonthCount = 0;
                    $realCurrentMonth = date('Y-m');

                    foreach ($monthList as $m):
                        if ($m['value'] === $realCurrentMonth) {
                            continue;
                        }

                        if ($displayMonthCount >= 5) {
                            break;
                        }

                        $displayMonthCount++;
                ?>
                    <div class="tab <?php echo $m['value'] === $currentMonth ? 'active' : ''; ?>"
                         data-month="<?php echo $m['value']; ?>">
                        <?php echo $m['label']; ?>
                    </div>
                <?php endforeach; ?>
            </div>

        </div>
    </div>

    <div class="table-card">
        <div class="table-scroll">
            <table class="rating-table">
                <thead>
                    <tr>
                        <th>分析師</th>
                        <th>短文分析</th>
                        <th>遲到</th>
                        <th>曠職</th>
                        <th>長文分析</th>
                        <th>影音費</th>
                        <th>合計薪資</th>
                        <th><?php echo $monthHeaders['rank_next']; ?></th>
                        <th><?php echo $monthHeaders['rank_current']; ?></th>
                        <th>評級異動</th>
                        <th><?php echo $monthHeaders['score_current']; ?></th>
                        <th><?php echo $monthHeaders['score_prev1']; ?></th>
                        <th><?php echo $monthHeaders['score_prev2']; ?></th>
                    </tr>
                </thead>

                <?php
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
                ?>

                <tbody id="tableBody">
                    <?php if (!empty($list)): ?>
                        <?php foreach ($list as $item): ?>
                            <tr
                                data-name="<?php echo htmlspecialchars($item['member_name']); ?>"
                                data-rank="<?php echo htmlspecialchars($item['rank_current']); ?>"
                                data-change="<?php echo htmlspecialchars($item['rating_change']); ?>"
                            >
                                <td>
                                    <span class="member-name">
                                        <a href="<?php echo U('Admin/AdminSchedule/analyststats'); ?>?id=<?php echo intval($item['analyst_id']); ?>&month=<?php echo $currentMonth; ?>&from=AnalystRating&back_month=<?php echo $currentMonth; ?>"
                                           class="analyst-link">
                                            <?php echo htmlspecialchars($item['member_name']); ?>
                                        </a>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openShortPickDetail(<?php echo intval($item['analyst_id']); ?>, '<?php echo htmlspecialchars($item['member_name']); ?>')">
                                        <?php echo intval($item['short_analysis']); ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link <?php echo intval($item['late_amount']) < 0 ? 'amount-negative' : ''; ?>"
                                          onclick="openAbsenceDetail(<?php echo intval($item['analyst_id']); ?>, '<?php echo htmlspecialchars($item['member_name']); ?>')">
                                        <?php echo intval($item['late_amount']); ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link <?php echo intval($item['absent_amount']) < 0 ? 'amount-negative' : ''; ?>"
                                          onclick="openAbsenceDetail(<?php echo intval($item['analyst_id']); ?>, '<?php echo htmlspecialchars($item['member_name']); ?>')">
                                        <?php echo intval($item['absent_amount']); ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openLongPickDetail(<?php echo intval($item['analyst_id']); ?>, '<?php echo htmlspecialchars($item['member_name']); ?>')">
                                        <?php echo intval($item['long_analysis']); ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount-link"
                                          onclick="openVideoDetail(<?php echo intval($item['analyst_id']); ?>, '<?php echo htmlspecialchars($item['member_name']); ?>')">
                                        <?php echo intval($item['video_fee']); ?>
                                    </span>
                                </td>

                                <td class="salary-cell">
                                    <?php echo intval($item['total_salary']); ?>
                                </td>

                                <td>
                                    <?php if (in_array($item['rank_next'], array('S', 'A', 'B', 'C', 'D'))): ?>
                                        <span class="rank-text"><?php echo htmlspecialchars($item['rank_next']); ?></span>
                                    <?php else: ?>
                                        <span class="rank-empty">-</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if (in_array($item['rank_current'], array('S', 'A', 'B', 'C', 'D'))): ?>
                                        <span class="rank-text"><?php echo htmlspecialchars($item['rank_current']); ?></span>
                                    <?php else: ?>
                                        <span class="rank-empty">-</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="change-status <?php echo $item['rating_change_class']; ?>">
                                        <?php echo htmlspecialchars($item['rating_change']); ?>
                                    </span>
                                </td>

                                <td>
                                    <?php $scoreCurrent = intval($item['score_current']); ?>
                                    <span class="num <?php echo ($scoreCurrent > 0 && $scoreCurrent < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scoreCurrent; ?>
                                    </span>
                                </td>

                                <td>
                                    <?php $scorePrev1 = intval($item['score_prev1']); ?>
                                    <span class="num <?php echo ($scorePrev1 > 0 && $scorePrev1 < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scorePrev1; ?>
                                    </span>
                                </td>

                                <td>
                                    <?php $scorePrev2 = intval($item['score_prev2']); ?>
                                    <span class="num <?php echo ($scorePrev2 > 0 && $scorePrev2 < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scorePrev2; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="13" class="empty-row">目前沒有資料</td>
                        </tr>
                    <?php endif; ?>
                </tbody>

                <tfoot>
                    <tr>
                        <td class="total-label">總計</td>
                        <td class="total-value"><?php echo intval($totalShort); ?></td>
                        <td class="total-value <?php echo $totalLate < 0 ? 'total-negative' : ''; ?>"><?php echo intval($totalLate); ?></td>
                        <td class="total-value <?php echo $totalAbsent < 0 ? 'total-negative' : ''; ?>"><?php echo intval($totalAbsent); ?></td>
                        <td class="total-value"><?php echo intval($totalLong); ?></td>
                        <td class="total-value"><?php echo intval($totalVideo); ?></td>
                        <td class="total-salary"><?php echo intval($totalSalary); ?></td>
                        <td class="total-empty">-</td>
                        <td class="total-empty">-</td>
                        <td class="total-empty">-</td>
                        <td class="total-empty">-</td>
                        <td class="total-empty">-</td>
                        <td class="total-empty">-</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

</div>

<div class="detail-modal-mask" id="shortPickDetailModal">
    <div class="detail-modal">
        <div class="detail-modal-header">
            <div>
                <div class="detail-modal-title" id="shortPickDetailTitle">分析明細</div>
                <div class="detail-modal-subtitle" id="shortPickDetailSubtitle">-</div>
            </div>
            <button type="button" class="detail-modal-close" onclick="closeShortPickDetail()">×</button>
        </div>

        <div class="detail-modal-body">
            <div class="detail-summary">
                <div>
                    <div class="detail-summary-label" id="detailSummaryLabel">分析總金額</div>
                </div>
                <div class="detail-summary-value" id="shortPickDetailTotal">0</div>
            </div>

            <div id="shortPickDetailContent">
                <div class="detail-empty">載入中...</div>
            </div>
        </div>
    </div>
</div>

<script>
var currentMonth = '<?php echo $currentMonth; ?>';

document.querySelectorAll('.tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        var selectedMonth = this.getAttribute('data-month');

        if (selectedMonth && selectedMonth !== currentMonth) {
            window.location.href = '<?php echo U("Admin/AnalystRating/index"); ?>?month=' + selectedMonth;
        }
    });
});

function doSearch() {
    var name = document.getElementById('searchName').value.toLowerCase();
    var rank = document.getElementById('searchRank').value;
    var change = document.getElementById('searchChange').value;

    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        var rowName = (row.getAttribute('data-name') || '').toLowerCase();
        var rowRank = row.getAttribute('data-rank') || '';
        var rowChange = row.getAttribute('data-change') || '';

        var matchName = name === '' || rowName.indexOf(name) !== -1;
        var matchRank = rank === '' || rowRank === rank;
        var matchChange = change === '' || rowChange === change;

        row.style.display = (matchName && matchRank && matchChange) ? '' : 'none';
    });
}

function resetSearch() {
    document.getElementById('searchName').value = '';
    document.getElementById('searchRank').value = '';
    document.getElementById('searchChange').value = '';

    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        row.style.display = '';
    });
}

function updateLatestMonthlyRating() {
    var btn = document.getElementById('updateLatestRatingBtn');

    if (!confirm('確定要更新最新月份的分析師評級嗎？')) {
        return;
    }

    btn.disabled = true;
    btn.innerText = '更新中...';

    var xhr = new XMLHttpRequest();
    xhr.open('GET', '<?php echo U("Admin/AnalystRating/rebuildMonthlyRating"); ?>', true);

    xhr.onload = function() {
        btn.disabled = false;
        btn.innerText = '更新當月評級';

        if (xhr.status !== 200) {
            alert('更新失敗，HTTP 狀態：' + xhr.status);
            return;
        }

        var res;

        try {
            res = JSON.parse(xhr.responseText);
        } catch (e) {
            alert('更新失敗：回傳格式錯誤');
            return;
        }

        if (res.code != 1) {
            alert(res.msg || '更新失敗');
            return;
        }

        alert(res.msg || '更新完成');

        window.location.href = '<?php echo U("Admin/AnalystRating/index"); ?>';
    };

    xhr.onerror = function() {
        btn.disabled = false;
        btn.innerText = '更新當月評級';
        alert('更新失敗：網路錯誤');
    };

    xhr.send();
}

function openShortPickDetail(analystId, analystName) {
    var modal = document.getElementById('shortPickDetailModal');
    var title = document.getElementById('shortPickDetailTitle');
    var subtitle = document.getElementById('shortPickDetailSubtitle');
    var totalEl = document.getElementById('shortPickDetailTotal');
    var content = document.getElementById('shortPickDetailContent');

    document.getElementById('detailSummaryLabel').innerText = '短文分析總金額';

    title.innerText = analystName + '｜短文分析明細';
    subtitle.innerText = '月份：' + currentMonth;
    totalEl.innerText = '0';
    content.innerHTML = '<div class="detail-empty">載入中...</div>';

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';

    var xhr = new XMLHttpRequest();
    xhr.open('GET', '<?php echo U("Admin/AnalystRating/shortPickStatsDetail"); ?>?analyst_id=' + encodeURIComponent(analystId) + '&month=' + encodeURIComponent(currentMonth), true);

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

        title.innerText = res.analyst + '｜短文分析明細';
        subtitle.innerText = '月份：' + res.month;
        totalEl.innerText = parseInt(res.totalPay || 0, 10);

        renderShortPickRows(res.rows || []);
    };

    xhr.onerror = function() {
        content.innerHTML = '<div class="detail-empty">網路錯誤，請稍後再試</div>';
    };

    xhr.send();
}

function renderShortPickRows(rows) {
    var content = document.getElementById('shortPickDetailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有短文分析資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead>';
    html += '<tr>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-type">類型</th>';
    html += '<th class="col-result">推薦結果</th>';
    html += '<th class="col-base">短文費用</th>';
    html += '<th class="col-target">勝場加給</th>';
    html += '<th class="col-total">小計</th>';
    html += '</tr>';
    html += '</thead>';
    html += '<tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-game">' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-date">' + escapeHtml(row.gameDate) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.type) + '</td>';

        var resultClass = '';
        if (row.result === '勝') {
            resultClass = ' detail-result-win';
        } else if (row.result === '敗') {
            resultClass = ' detail-result-lose';
        }

        html += '<td class="col-result' + resultClass + '">' + escapeHtml(row.result) + '</td>';
        html += '<td class="col-base">' + parseInt(row.basePay || 0, 10) + '</td>';
        html += '<td class="col-target">' + parseInt(row.targetPay || 0, 10) + '</td>';
        html += '<td class="col-total detail-pay-total">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody>';
    html += '</table>';
    html += '</div>';

    content.innerHTML = html;
}

function openLongPickDetail(analystId, analystName) {
    var modal = document.getElementById('shortPickDetailModal');
    var title = document.getElementById('shortPickDetailTitle');
    var subtitle = document.getElementById('shortPickDetailSubtitle');
    var totalEl = document.getElementById('shortPickDetailTotal');
    var content = document.getElementById('shortPickDetailContent');

    document.getElementById('detailSummaryLabel').innerText = '長文分析總金額';

    title.innerText = analystName + '｜長文分析明細';
    subtitle.innerText = '月份：' + currentMonth;
    totalEl.innerText = '0';
    content.innerHTML = '<div class="detail-empty">載入中...</div>';

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';

    var xhr = new XMLHttpRequest();
    xhr.open('GET', '<?php echo U("Admin/AnalystRating/longPickStatsDetail"); ?>?analyst_id=' + encodeURIComponent(analystId) + '&month=' + encodeURIComponent(currentMonth), true);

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

        title.innerText = res.analyst + '｜長文分析明細';
        subtitle.innerText = '月份：' + res.month;
        totalEl.innerText = parseInt(res.totalPay || 0, 10);

        renderLongPickRows(res.rows || []);
    };

    xhr.onerror = function() {
        content.innerHTML = '<div class="detail-empty">網路錯誤，請稍後再試</div>';
    };

    xhr.send();
}

function renderLongPickRows(rows) {
    var content = document.getElementById('shortPickDetailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有長文分析資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead>';
    html += '<tr>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-long-pay">長文費用</th>';
    html += '</tr>';
    html += '</thead>';
    html += '<tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-game">' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-date">' + escapeHtml(row.gameDate) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-long-pay">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody>';
    html += '</table>';
    html += '</div>';

    content.innerHTML = html;
}

function openVideoDetail(analystId, analystName) {
    var modal = document.getElementById('shortPickDetailModal');
    var title = document.getElementById('shortPickDetailTitle');
    var subtitle = document.getElementById('shortPickDetailSubtitle');
    var totalEl = document.getElementById('shortPickDetailTotal');
    var content = document.getElementById('shortPickDetailContent');

    document.getElementById('detailSummaryLabel').innerText = '影音費總金額';

    title.innerText = analystName + '｜影音費明細';
    subtitle.innerText = '月份：' + currentMonth;
    totalEl.innerText = '0';
    content.innerHTML = '<div class="detail-empty">載入中...</div>';

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';

    var xhr = new XMLHttpRequest();
    xhr.open('GET', '<?php echo U("Admin/AnalystRating/videoStatsDetail"); ?>?analyst_id=' + encodeURIComponent(analystId) + '&month=' + encodeURIComponent(currentMonth), true);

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

        title.innerText = res.analyst + '｜影音費明細';
        subtitle.innerText = '月份：' + res.month;
        totalEl.innerText = parseInt(res.totalPay || 0, 10);

        renderVideoRows(res.rows || []);
    };

    xhr.onerror = function() {
        content.innerHTML = '<div class="detail-empty">網路錯誤，請稍後再試</div>';
    };

    xhr.send();
}

function openAbsenceDetail(analystId, analystName) {
    var modal = document.getElementById('shortPickDetailModal');
    var title = document.getElementById('shortPickDetailTitle');
    var subtitle = document.getElementById('shortPickDetailSubtitle');
    var totalEl = document.getElementById('shortPickDetailTotal');
    var content = document.getElementById('shortPickDetailContent');

    document.getElementById('detailSummaryLabel').innerText = '遲到 / 曠職扣款總額';

    title.innerText = analystName + '｜遲到 / 曠職明細';
    subtitle.innerText = '月份：' + currentMonth;
    totalEl.innerText = '0';
    content.innerHTML = '<div class="detail-empty">載入中...</div>';

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';

    var xhr = new XMLHttpRequest();
    xhr.open('GET', '<?php echo U("Admin/AnalystRating/absenceStatsDetail"); ?>?analyst_id=' + encodeURIComponent(analystId) + '&month=' + encodeURIComponent(currentMonth), true);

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

        title.innerText = res.analyst + '｜遲到 / 曠職明細';
        subtitle.innerText = '月份：' + res.month;
        totalEl.innerText = parseInt(res.totalPay || 0, 10);

        renderAbsenceRows(res.rows || []);
    };

    xhr.onerror = function() {
        content.innerHTML = '<div class="detail-empty">網路錯誤，請稍後再試</div>';
    };

    xhr.send();
}

function renderAbsenceRows(rows) {
    var content = document.getElementById('shortPickDetailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有遲到 / 曠職資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead>';
    html += '<tr>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-game">場次</th>';
    html += '<th class="col-matchup">賽事</th>';
    html += '<th class="col-type">類型</th>';
    html += '<th class="col-deduct">扣款</th>';
    html += '</tr>';
    html += '</thead>';
    html += '<tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-date">' + escapeHtml(row.date) + '</td>';
        html += '<td class="col-game">' + escapeHtml(row.gameNo) + '</td>';
        html += '<td class="col-matchup matchup-td">' + escapeHtml(row.matchup) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.type) + '</td>';
        html += '<td class="col-deduct">' + parseInt(row.deductAmount || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody>';
    html += '</table>';
    html += '</div>';

    content.innerHTML = html;
}

function renderVideoRows(rows) {
    var content = document.getElementById('shortPickDetailContent');

    if (!rows || rows.length <= 0) {
        content.innerHTML = '<div class="detail-empty">此月份沒有影音費資料</div>';
        return;
    }

    var html = '';
    html += '<div style="overflow-x:auto;">';
    html += '<table class="detail-table">';
    html += '<thead>';
    html += '<tr>';
    html += '<th class="col-date">日期</th>';
    html += '<th class="col-type">星期</th>';
    html += '<th class="col-video-pay">影音費用</th>';
    html += '</tr>';
    html += '</thead>';
    html += '<tbody>';

    rows.forEach(function(row) {
        html += '<tr>';
        html += '<td class="col-date">' + escapeHtml(row.date) + '</td>';
        html += '<td class="col-type">' + escapeHtml(row.week) + '</td>';
        html += '<td class="col-video-pay">' + parseInt(row.pay || 0, 10) + '</td>';
        html += '</tr>';
    });

    html += '</tbody>';
    html += '</table>';
    html += '</div>';

    content.innerHTML = html;
}

function closeShortPickDetail() {
    document.getElementById('shortPickDetailModal').classList.remove('active');
    document.body.style.overflow = '';
}

document.getElementById('shortPickDetailModal').addEventListener('click', function(e) {
    if (e.target === this) {
        closeShortPickDetail();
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

</body>
</html>