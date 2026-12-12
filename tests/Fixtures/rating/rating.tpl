<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <title>分析師評級異動</title>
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
            min-width: 880px;
            border-collapse: collapse;
            background: #ffffff;
        }

        .rating-table thead th:first-child,
        .rating-table tbody td:first-child {
            width: 170px;
            min-width: 170px;
            max-width: 170px;
        }

        .rating-table thead th {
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

        .rating-table thead th:first-child {
            text-align: left;
            padding-left: 18px;
        }

        .rating-table tbody td {
            padding: 14px 10px;
            text-align: center;
            font-size: 14px;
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

        .rank-text {
            color: #1e293b;
            font-weight: 400;
            letter-spacing: 0.3px;
        }

        .rank-empty {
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

        .empty-row {
            text-align: center !important;
            color: #94a3b8;
            font-weight: 400;
            padding: 32px !important;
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
                        <th><?php echo $monthHeaders['rank_next']; ?></th>
                        <th><?php echo $monthHeaders['rank_current']; ?></th>
                        <th>評級異動</th>
                        <th><?php echo $monthHeaders['score_current']; ?></th>
                        <th><?php echo $monthHeaders['score_prev1']; ?></th>
                        <th><?php echo $monthHeaders['score_prev2']; ?></th>
                    </tr>
                </thead>

                <tbody id="tableBody">
                    <?php if (!empty($list)): ?>
                        <?php foreach ($list as $item): ?>
                            <?php
                                $scoreCurrent = intval($item['score_current']);
                                $scorePrev1   = intval($item['score_prev1']);
                                $scorePrev2   = intval($item['score_prev2']);
                            ?>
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
                                    <span class="num <?php echo ($scoreCurrent > 0 && $scoreCurrent < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scoreCurrent; ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="num <?php echo ($scorePrev1 > 0 && $scorePrev1 < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scorePrev1; ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="num <?php echo ($scorePrev2 > 0 && $scorePrev2 < 60) ? 'score-low' : ''; ?>">
                                        <?php echo $scorePrev2; ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="empty-row">目前沒有資料</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<script>
var currentMonth = '<?php echo $currentMonth; ?>';

document.querySelectorAll('.tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        var selectedMonth = this.getAttribute('data-month');

        if (selectedMonth && selectedMonth !== currentMonth) {
            window.location.href = '<?php echo U("Admin/AnalystRating/rating"); ?>?month=' + selectedMonth;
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

        window.location.href = '<?php echo U("Admin/AnalystRating/rating"); ?>';
    };

    xhr.onerror = function() {
        btn.disabled = false;
        btn.innerText = '更新當月評級';
        alert('更新失敗：網路錯誤');
    };

    xhr.send();
}
</script>

</body>
</html>