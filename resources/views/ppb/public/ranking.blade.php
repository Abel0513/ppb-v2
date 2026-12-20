<!DOCTYPE html>
<html lang="zh-TW">
<head>
    @include('ppb.partials.favicon')

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>分析師戰績表</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Noto Sans TC', 'Microsoft JhengHei', sans-serif;
            background: #f8fafc;
        }

        /* Banner 圖片 */
        .banner {
            width: 100%;
            margin: 0 auto;
            display: block;
        }

        .banner img {
            width: 100%;
            height: auto;
            display: block;
        }

        /* 容器 */
        .container {
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 24px;
        }

        /* 月份標籤頁 */
        .tabs-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 10px 0 14px 0;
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

        /* 表格容器 */
        .table-container {
            width: 100%;
            background: #fff;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 6px 18px rgba(0,0,0,.04);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
            table-layout: auto;
        }

        thead th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 700;
            font-size: 0.95rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 14px 16px;
            text-align: center;
            border-bottom: 2px solid #e2e8f0;
            position: relative;
            cursor: pointer;
            user-select: none;
            white-space: nowrap;
            transition: background 0.15s ease;
        }

        thead th:first-child {
            text-align: left;
            cursor: default;
        }

        thead th:not(:first-child):hover {
            background: #e2e8f0;
        }

        thead th:first-child::after {
            content: '';
        }

        thead th::after {
            content: '⇅';
            margin-left: 6px;
            opacity: 0.4;
            font-size: 0.7rem;
            font-weight: 700;
            transition: opacity 0.15s ease;
        }

        thead th:not(:first-child):hover::after {
            opacity: 0.8;
        }

        /* 排序指示器 */
        thead th.sort-asc::after {
            content: '▲';
            opacity: 1;
            color: #3730a3;
        }

        thead th.sort-desc::after {
            content: '▼';
            opacity: 1;
            color: #3730a3;
        }

        tbody tr {
            transition: background 0.15s ease;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        tbody tr:not(:last-child) {
            border-bottom: 1px solid #f1f5f9;
        }

        td {
            padding: 16px;
            color: #334155;
            font-size: 0.95rem;
            text-align: center;
        }

        td:first-child {
            text-align: left;
        }

        .analyst-name {
            font-weight: 600;
            color: #1e293b;
        }

        .analyst-name a {
            color: #3730a3;
            text-decoration: none;
            transition: color 0.15s ease;
        }

        .analyst-name a:hover {
            color: #4f46e5;
            text-decoration: underline;
        }

        /* 勝率 Badge */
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

        .rate-high {
            background: #dcfce7;
            color: #166534;
        }

        .rate-mid {
            background: #fef3c7;
            color: #92400e;
        }

        .rate-low {
            background: #fee2e2;
            color: #991b1b;
        }

        /* 戰績 */
        .record {
            font-family: 'SF Mono', 'Monaco', 'Consolas', monospace;
            color: #64748b;
            font-size: 0.9rem;
        }

        .record .win {
            color: #16a34a;
            font-weight: 600;
        }

        .record .lose {
            color: #dc2626;
            font-weight: 600;
        }

        /* 未達標 */
        .no-data {
            color: #94a3b8;
            font-style: italic;
            font-size: 0.85rem;
        }

        /* Loading */
        .loading {
            text-align: center;
            padding: 40px;
            color: #94a3b8;
        }

        /* Responsive */
        @media (max-width: 768px) {
            .container {
                padding: 16px;
            }

            .tabs {
                gap: 8px;
            }

            .tab {
                padding: 8px 12px;
                font-size: 12px;
            }

            thead th, td {
                padding: 12px 10px;
                font-size: 0.85rem;
            }

            .rate-badge {
                padding: 3px 8px;
                font-size: 0.8rem;
                min-width: 50px;
            }
        }
    </style>
</head>
<body data-selected-month="{{ $selected ?? '' }}" data-stats-links="{{ auth('ppb')->user()?->hasPpbPermission('evaluations.view') ? '1' : '0' }}" data-months-url="{{ route('ppb.public.ranking.months') }}" data-analysts-url="{{ $analystsUrl }}">
    <!-- Banner 圖片 -->
    <div class="banner">
        <img src="/Public/ui/images/analyst_performance.jpg" alt="Banner">
    </div>

    <div class="container">
        <!-- 月份標籤頁 -->
        <div class="tabs-row">
            <div class="tabs" id="tabsContainer">
                <!-- 動態生成月份標籤 -->
            </div>
        </div>

        <!-- 表格容器 -->
        <div class="table-container">
            <table id="analystTable">
                <thead>
                    <tr>
                        <th>分析師</th>
                        <th data-sort="month_rate" class="sort-desc">本月戰績</th>
                        <th data-sort="month_record">本月勝敗</th>
                        <th data-sort="recent10_rate">近10場勝率</th>
                        <th data-sort="recent10_record">近10場勝敗</th>
                        <th data-sort="bonus_record">BONUS勝敗</th>
                        <th data-sort="bonus_rate">BONUS勝率</th>
                    </tr>
                </thead>
                <tbody id="tableBody">
                    <tr>
                        <td colspan="7" class="loading">載入中...</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <script src="{{ route('ppb.public.ranking.script') }}" defer></script>
</body>
</html>
