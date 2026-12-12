<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>分析師列表</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Microsoft JhengHei', sans-serif;
            background: #f8fafc;
        }

        .container {
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 30px 20px;
        }

        /* 月份標籤 */
        .tabs-row {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .tabs {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .tab {
            border: 1px solid #e5e7eb;
            background: #fff;
            color: #374151;
            padding: 10px 14px;
            border-radius: 999px;
            font-weight: 800;
            font-size: 13px;
            cursor: pointer;
            transition: .15s ease;
            user-select: none;
        }

        .tab:hover {
            transform: translateY(-1px);
        }

        .tab.active {
            border-color: #c7d2fe;
            background: #eef2ff;
            color: #3730a3;
            box-shadow: 0 6px 18px rgba(0,0,0,.05);
        }

        /* 搜尋區 */
        .search-bar {
            display: flex;
            gap: 12px;
            margin-bottom: 20px;
            flex-wrap: wrap;
            align-items: center;
        }

        .search-input {
            height: 38px;
            padding: 0 14px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            font-size: 14px;
            background: #fff;
            width: 200px;
        }

        .search-select {
            height: 38px;
            padding: 0 14px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            font-size: 14px;
            background: #fff;
            cursor: pointer;
        }

        .search-btn {
            height: 38px;
            padding: 0 20px;
            background: #4f46e5;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        .reset-btn {
            height: 38px;
            padding: 0 20px;
            background: #fff;
            color: #64748b;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }

        /* 表格 */
        .table-container {
            background: #fff;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 6px 18px rgba(0,0,0,.04);
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        thead th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 700;
            font-size: 0.9rem;
            padding: 14px 20px;
            text-align: center;
            border-bottom: 2px solid #e2e8f0;
        }

        thead th:first-child { text-align: left; }

        thead th:nth-child(1) { width: 13%; }
        thead th:nth-child(2) { width: 16%; }
        thead th:nth-child(3) { width: 16%; }
        thead th:nth-child(4) { width: 20%; }
        thead th:nth-child(5) { width: 16%; }
        thead th:nth-child(6) { width: 16%; }

        tbody tr {
            transition: background 0.15s ease;
        }

        tbody tr:hover { background: #f8fafc; }

        tbody tr:not(:last-child) { border-bottom: 1px solid #f1f5f9; }

        td {
            padding: 16px 20px;
            font-size: 0.95rem;
            color: #334155;
            text-align: center;
        }

        td:first-child { text-align: left; }

        .analyst-link {
            font-weight: 600;
            color: #3730a3;
            text-decoration: none;
        }

        .analyst-link:hover {
            color: #4f46e5;
            text-decoration: underline;
        }

        .rate-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 4px 12px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.85rem;
            min-width: 55px;
        }

        .rate-high { background: #dcfce7; color: #166534; }
        .rate-mid  { background: #fef3c7; color: #92400e; }
        .rate-low  { background: #fee2e2; color: #991b1b; }

        .no-data { color: #94a3b8; font-style: italic; font-size: 0.85rem; }
    </style>
</head>
<body>
<div class="container">
    <div style="display:flex; align-items:center; justify-content:flex-start; margin-bottom:20px; flex-wrap:wrap; gap:12px;">

    <!-- 左：搜尋 -->
    <div class="search-bar" style="margin-bottom:0;">
        <input type="text" id="searchName" class="search-input" placeholder="搜尋分析師名稱">
        <select id="searchRank" class="search-select">
            <option value="">所有評級</option>
            <option value="S">S</option>
            <option value="A">A</option>
            <option value="B">B</option>
            <option value="C">C</option>
        </select>
        <button class="search-btn" onclick="doSearch()">搜尋</button>
        <button class="reset-btn" onclick="resetSearch()">重置</button>
    </div>

    <!-- 緊靠搜尋右邊：月份標籤 -->
    <div class="tabs">
        <?php foreach ($monthList as $m): ?>
        <div class="tab {{ $m['value'] === $currentMonth ? 'active' : '' }}"
             data-month="{{ $m['value'] }}">
            {{ $m['label'] }}
        </div>
        <?php endforeach; ?>
    </div>

</div>


    <div class="table-container">
        <table id="analystTable">
            <thead>
                <tr>
                    <th>分析師</th>
                    <th>類型</th>
                    <th>Line名稱</th>
                    <th data-sort="month_rate" style="cursor:pointer;">本月勝率 ⇅</th>
                    <th data-sort="total_score" style="cursor:pointer;">本月綜合評分 ⇅</th>
                    <th data-sort="rank_label" style="cursor:pointer;">分析師評級 ⇅</th>
                </tr>
            </thead>
            <tbody id="tableBody">
                <?php foreach ($list as $analyst): ?>
                <tr
                    data-name="{{ $analyst['name'] }}"
                    data-rank="{{ $analyst['rank_label'] }}"
                    data-month-rate="{{ $analyst['month_rate'] !== null ? $analyst['month_rate'] : '' }}"
                    data-total-score="{{ $analyst['total_score'] !== null ? $analyst['total_score'] : '' }}"
                >
                    <td>
                        <a href="{{ route('ppb.evaluations.show',[$analyst['type'],$analyst['id'],'month'=>$currentMonth]) }}" class="analyst-link">
                            {{ $analyst['name'] }}
                        </a>
                    </td>
                    <td>
                        <?php if ($analyst['level_label'] === '資深分析師'): ?>
                            <span style="font-size:0.85rem; font-weight:900; color:#0369a1;">💎 &nbsp;資深分析師</span>
                        <?php else: ?>
                            <span style="font-size:0.85rem; font-weight:900; color:#0ea5e9;">🌱 &nbsp;新銳分析師</span>
                        <?php endif; ?>
                    </td>
                    <td>{{ $analyst['line_name'] ?: '-' }}</td>
                    <td>
                        <?php if ($analyst['month_rate'] !== null): ?>
                            <span class="rate-badge <?php
                                if ($analyst['month_rate'] >= 55) echo 'rate-high';
                                elseif ($analyst['month_rate'] >= 45) echo 'rate-mid';
                                else echo 'rate-low';
                            ?>">{{ $analyst['month_rate'] }}%</span>
                        <?php else: ?>
                            <span class="no-data">未分析</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($analyst['total_score'] !== null): ?>
                            <strong>{{ $analyst['total_score'] }}</strong>
                        <?php else: ?>
                            <span class="no-data">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span style="font-weight: 700; font-size: 1rem; color: #3730a3;">{{ $analyst['rank_label'] }}</span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
var currentMonth = @json($currentMonth);

// 月份標籤點擊
document.querySelectorAll('.tab').forEach(function(tab) {
    tab.addEventListener('click', function() {
        var selectedMonth = this.getAttribute('data-month');
        if (selectedMonth && selectedMonth !== currentMonth) {
            window.location.href = '{{ route('ppb.analyst-list.page') }}?month=' + selectedMonth;
        }
    });
});

// 搜尋
function doSearch() {
    var name = document.getElementById('searchName').value.toLowerCase();
    var rank = document.getElementById('searchRank').value;

    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        var rowName = row.getAttribute('data-name').toLowerCase();
        var rowRank = row.getAttribute('data-rank');

        var matchName = name === '' || rowName.indexOf(name) !== -1;
        var matchRank = rank === '' || rowRank === rank;

        row.style.display = (matchName && matchRank) ? '' : 'none';
    });
}

function resetSearch() {
    document.getElementById('searchName').value = '';
    document.getElementById('searchRank').value = '';
    document.querySelectorAll('#tableBody tr').forEach(function(row) {
        row.style.display = '';
    });
}

// 排序
var currentSort = { column: '', direction: 'desc' };

document.querySelectorAll('thead th[data-sort]').forEach(function(th) {
    th.addEventListener('click', function() {
        var col = this.getAttribute('data-sort');
        if (currentSort.column === col) {
            currentSort.direction = currentSort.direction === 'desc' ? 'asc' : 'desc';
        } else {
            currentSort.column = col;
            currentSort.direction = 'desc';
        }
        sortTable(col, currentSort.direction);
        updateSortIndicators(col, currentSort.direction);
    });
});

function sortTable(col, direction) {
    var tbody = document.getElementById('tableBody');
    var rows = Array.from(tbody.querySelectorAll('tr'));
    var rankOrder = { 'S': 4, 'A': 3, 'B': 2, 'C': 1, '-': 0 };

    rows.sort(function(a, b) {
        var aVal, bVal;
        if (col === 'month_rate') {
            aVal = parseFloat(a.getAttribute('data-month-rate'));
            bVal = parseFloat(b.getAttribute('data-month-rate'));
            if (isNaN(aVal)) aVal = direction === 'desc' ? -Infinity : Infinity;
            if (isNaN(bVal)) bVal = direction === 'desc' ? -Infinity : Infinity;
        } else if (col === 'total_score') {
            aVal = parseFloat(a.getAttribute('data-total-score'));
            bVal = parseFloat(b.getAttribute('data-total-score'));
            if (isNaN(aVal)) aVal = direction === 'desc' ? -Infinity : Infinity;
            if (isNaN(bVal)) bVal = direction === 'desc' ? -Infinity : Infinity;
        } else if (col === 'rank_label') {
            aVal = rankOrder[a.getAttribute('data-rank')] || 0;
            bVal = rankOrder[b.getAttribute('data-rank')] || 0;
        }
        return direction === 'desc' ? bVal - aVal : aVal - bVal;
    });

    rows.forEach(function(row) { tbody.appendChild(row); });
}

function updateSortIndicators(col, direction) {
    document.querySelectorAll('thead th[data-sort]').forEach(function(th) {
        th.textContent = th.textContent.replace(' ▲', '').replace(' ▼', '').replace(' ⇅', '') + ' ⇅';
    });
    var current = document.querySelector('thead th[data-sort="' + col + '"]');
    if (current) {
        current.textContent = current.textContent.replace(' ⇅', '') + (direction === 'desc' ? ' ▼' : ' ▲');
    }
}
</script>
</body>
</html>
