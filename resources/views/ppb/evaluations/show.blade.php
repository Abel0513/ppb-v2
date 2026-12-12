<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $analyst['analyst_name'] }} - 分析師個人戰績</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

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
        
        .analyst-avatar {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            overflow: hidden;
            flex-shrink: 0;
        }
        
        .analyst-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center 20%; /* 往上偏移，讓臉部置中 */
        }

        thead th:nth-child(1) { width: 140px; }  /* 日期 */
        thead th:nth-child(2) { width: 300px; }  /* 賽事 */
        thead th:nth-child(3) { width: auto; }   /* 推薦內容 */
        thead th:nth-child(4) { width: 150px; }   /* 結果 */
        thead th:nth-child(5) { width: 150px; }   /* BONUS */
        thead th:nth-child(6) { width: 110px; }   /* 評鑑分數 */

        /* 返回按鈕 */
        .back-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 18px;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            color: #64748b;
            text-decoration: none;
            font-size: 0.9rem;
            font-weight: 500;
            margin-bottom: 20px;
            transition: all 0.15s ease;
        }

        .back-btn:hover {
            background: #f8fafc;
            color: #3730a3;
            border-color: #c7d2fe;
        }

        /* 月份標籤頁 */
        .tabs-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 10px 0 20px 0;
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

        /* 分析師資訊區 */
        .analyst-header {
            display: flex;
            align-items: center;
            gap: 30px;
            margin-bottom: 25px;
            padding: 25px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        }

        .analyst-avatar {
            width: 90px;
            height: 90px;
            border-radius: 50%;
            background: linear-gradient(135deg, #6366f1, #8b5cf6);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 2.2rem;
            font-weight: 700;
            flex-shrink: 0;
        }

        .analyst-info {
            flex: 1;
        }

        .analyst-name {
            font-size: 1.6rem;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 6px;
        }

        .analyst-subtitle {
            color: #64748b;
            font-size: 0.9rem;
        }

        .analyst-rank {
            flex-shrink: 0;
            text-align: center;
        }

        .analyst-rank img {
            width: 120px;
            height: auto;
        }

        .rank-label {
            margin-top: 8px;
            font-size: 1rem;
            color: #64748b;
            font-weight: 700;
        }

        /* 統計區塊 */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fff;
            border-radius: 10px;
            padding: 18px;
            text-align: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        }

        .stat-label {
            font-size: 0.8rem;
            color: #64748b;
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .stat-value {
            font-size: 1.4rem;
            font-weight: 700;
            color: #1e293b;
        }

        .stat-value.high { color: #16a34a; }
        .stat-value.mid { color: #f59e0b; }
        .stat-value.low { color: #dc2626; }
        .stat-value.positive { color: #16a34a; }
        .stat-value.negative { color: #dc2626; }

        .stat-sub {
            font-size: 0.85rem;
            color: #94a3b8;
            margin-top: 4px;
        }

        /* 賽事成績表格 */
        .section-title {
            font-size: 1.1rem;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 2px solid #e2e8f0;
        }

        /* 編輯評鑑按鈕 */
        .edit-evaluation-btn {
            display: inline-flex;
            align-items: center;
            padding: 8px 16px;
            background: #4f46e5;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 0.9rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .edit-evaluation-btn:hover {
            background: #4338ca;
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.3);
        }

        /* 評鑑編輯 Modal */
        .modal-overlay {
            display: none;
            position: fixed !important;
            inset: 0 !important;
            background: rgba(0,0,0,0.45) !important;
            z-index: 99999 !important;
            align-items: center;
            justify-content: center;
            overflow: hidden !important;
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal-content {
            width: 560px;
            max-height: 90vh;
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.25);
            position: relative;
            z-index: 100000 !important;
            display: flex !important;
            flex-direction: column !important;
            overflow: hidden !important;
        }

        .modal-content > form {
            display: flex !important;
            flex-direction: column !important;
            flex: 1 1 auto !important;
            min-height: 0 !important;
            overflow: hidden !important;
        }

        .modal-header {
            flex-shrink: 0 !important;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 16px 20px;
            border-bottom: 1px solid #e5e7eb;
            background: #fff;
        }

        .modal-title {
            font-size: 20px;
            font-weight: 700;
        }

        .modal-close {
            background: none;
            border: none;
            font-size: 22px;
            cursor: pointer;
            color: #666;
        }

        .modal-body {
            flex: 1 1 auto !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            padding: 20px;
            min-height: 0 !important;
        }

        .modal-body::-webkit-scrollbar {
            width: 6px;
        }

        .modal-body::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 3px;
        }

        .modal-body::-webkit-scrollbar-thumb {
            background: #ccc;
            border-radius: 3px;
        }

        .modal-body::-webkit-scrollbar-thumb:hover {
            background: #aaa;
        }

        .modal-footer {
            flex-shrink: 0 !important;
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            padding: 16px 20px;
            border-top: 1px solid #e5e7eb;
            background: #fff;
        }

        .btn {
            height: 40px;
            padding: 0 22px;
            border-radius: 6px;
            border: none;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
        }

        .btn-cancel {
            background: #ffffff;
            border: 1px solid #d1d5db;
            color: #333;
        }

        .btn-save {
            background: #7da0f7;
            color: #fff;
        }

        /* 評鑑區塊 */
        .rating-section {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            margin-bottom: 12px;
            overflow: hidden;
        }

        .rating-section-title {
            display: flex;
            align-items: center;
            padding: 12px 14px;
            background: #f9fafb;
            font-size: 14px;
            font-weight: 700;
            color: #374151;
            border-bottom: 1px solid #e5e7eb;
        }

        .rating-section-score {
            margin-left: auto;
            background: #3b82f6;
            color: #fff;
            padding: 2px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }

        .rating-item-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 14px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 13px;
            color: #374151;
        }

        .rating-item-row:last-child {
            border-bottom: none;
        }

        .rating-toggle {
            display: flex;
            gap: 6px;
        }

        .toggle-btn {
            min-width: 68px;
            padding: 6px 10px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #fff;
            font-size: 12px;
            font-weight: 600;
            color: #6b7280;
            cursor: pointer;
            transition: all 0.15s ease;
            text-align: center;
        }

        .toggle-btn:hover {
            border-color: #3b82f6;
            color: #3b82f6;
        }

        .toggle-btn.active {
            background: #3b82f6;
            border-color: #3b82f6;
            color: #fff;
        }

        .btn-score-mini {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            border: none;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
        }

        .btn-score-mini.btn-minus {
            background: #fee2e2;
            color: #dc2626;
        }

        .btn-score-mini.btn-minus:hover {
            background: #fecaca;
            transform: scale(1.1);
        }

        .btn-score-mini.btn-plus {
            background: #dcfce7;
            color: #16a34a;
        }

        .btn-score-mini.btn-plus:hover {
            background: #bbf7d0;
            transform: scale(1.1);
        }

        .score-display {
            text-align: center;
            font-size: 15px;
            font-weight: 800;
            color: #111;
        }

        .score-display.positive {
            color: #16a34a;
        }

        .score-display.negative {
            color: #dc2626;
        }

        .score-display.readonly {
            color: #6b7280;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            background: #fff;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        }

        thead th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 600;
            font-size: 0.85rem;
            padding: 14px 16px;
            text-align: center;
            border-bottom: 2px solid #cbd5e1;
        }

        thead th:first-child {
            text-align: left;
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
            padding: 14px 16px;
            color: #334155;
            font-size: 0.9rem;
            text-align: center;
        }

        td:first-child {
            text-align: left;
        }

        .date-cell {
            white-space: nowrap;
        }

        .date-cell .game-id {
            color: #94a3b8;
            font-size: 0.8rem;
        }

        .match-cell {
            font-weight: 500;
            color: #1e293b;
        }

        .recommend-cell {
            color: #64748b;
        }

        .result-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 4px 14px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.85rem;
            min-width: 50px;
        }

        .result-win {
            background: #dcfce7;
            color: #166534;
        }

        .result-lose {
            background: #fee2e2;
            color: #991b1b;
        }

        .bonus-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 4px 10px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.8rem;
        }

        .bonus-yes {
            background: #fef3c7;
            color: #92400e;
        }

        .bonus-no {
            color: #cbd5e1;
        }

        .score-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 4px 12px;
            border-radius: 20px;
            font-weight: 700;
            font-size: 0.9rem;
            min-width: 45px;
        }

        .score-excellent {
            background: #dcfce7;
            color: #166534;
        }

        .score-good {
            background: #dbeafe;
            color: #1e40af;
        }

        .score-fair {
            background: #fef3c7;
            color: #92400e;
        }

        .score-poor {
            background: #fee2e2;
            color: #991b1b;
        }

        .score-none {
            color: #cbd5e1;
            font-weight: 400;
        }

        .no-data {
            text-align: center;
            padding: 40px;
            color: #94a3b8;
        }

        @media (max-width: 768px) {
            .analyst-header {
                flex-direction: column;
                text-align: center;
            }

            .analyst-avatar {
                width: 70px;
                height: 70px;
                font-size: 1.8rem;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            thead th, td {
                padding: 10px 8px;
                font-size: 0.8rem;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- 返回按鈕 -->
        @php
        $from = trim((string)request()->query('from',''));
        if($from==='AnalystRating'){$backUrl=route('ppb.rating.index');$backText='返回分析師評級異動';}
        elseif(parse_url(request()->header('referer',''),PHP_URL_PATH)===parse_url(route('ppb.analyst-list.page'),PHP_URL_PATH)){$backUrl=route('ppb.analyst-list.page');$backText='返回分析師列表';}
        elseif((str_contains(request()->header('referer',''),'analystlist')||str_contains(request()->header('referer',''),parse_url(route('ppb.analyst-list'),PHP_URL_PATH)))){$backUrl=route('ppb.analyst-list');$backText='返回分析師列表';}
        else{$backUrl=route('ppb.performance');$backText='返回戰績排行榜';}
        @endphp
        <a href="{{ $backUrl }}" class="back-btn">
            ← {{ $backText }}
        </a>

        <!-- 分析師資訊區 -->
        <div class="analyst-header">
            <div class="analyst-avatar">
    <img src="/Public/ui/images/{{ $analyst['analyst_name'] }}.png" 
         alt="{{ $analyst['analyst_name'] }}"
         onerror="this.style.display='none'; this.parentNode.innerHTML={{ \Illuminate\Support\Js::from(e(mb_substr($analyst['analyst_name'], 0, 1, 'UTF-8'))) }};">
</div>
            <div class="analyst-info">
                <h1 class="analyst-name">{{ $analyst['analyst_name'] }}</h1>
                <p class="analyst-subtitle">{{ $analyst['analyst_level_text'] }}</p>
            </div>
            
            <div style="text-align: center; padding: 0 20px; align-self: flex-end; padding-bottom: 5px;">
                <div style="font-size: 0.8rem; color: #334155; letter-spacing: 1px; margin-bottom: 6px; font-weight: 600;">評鑑總分</div>
                @php if ($totalEvaluationScore !== null && $totalEvaluationScore < 60): @endphp
                    <div style="font-size: 3.5rem; font-weight: 900; line-height: 1; color: #dc2626;">
                        {{ $totalEvaluationScore }}
                    </div>
                @php else: @endphp
                    <div style="font-size: 3.5rem; font-weight: 900; line-height: 1;
                        background: linear-gradient(135deg, #3730a3, #6366f1);
                        -webkit-background-clip: text;
                        -webkit-text-fill-color: transparent;">
                        {{ $totalEvaluationScore !== null ? $totalEvaluationScore : '-' }}
                    </div>
                @php endif; @endphp
                <div style="font-size: 0.8rem; color: #475569; margin-top: 6px; font-weight: 500;">本月綜合評分</div>
            </div>
            
            <div class="analyst-rank">
                <img src="{{ $rankImage }}" alt="評級"> 
                <p class="rank-label">分析師評級</p>
            </div>
            
            
        </div>

        <!-- 月份標籤頁 -->
        <div class="tabs-row">
            <div class="tabs" id="tabsContainer">
                <!-- 動態生成月份標籤 -->
            </div>
        </div>

        <!-- 統計區塊 -->
        <div class="stats-grid">
            <!-- 本月戰績 -->
            <div class="stat-card">
                <div class="stat-label">本月戰績</div>
                @php if ($monthStats['rate'] !== null): @endphp
                    <div class="stat-value @php 
                        if ($monthStats['rate'] >= 55) echo e('high');
                        elseif ($monthStats['rate'] >= 45) echo e('mid');
                        else echo e('low');
                    @endphp">{{ $monthStats['rate'] }}%</div>
                    <div class="stat-sub">{{ $monthStats['win'] }} 勝 {{ $monthStats['lose'] }} 敗</div>
                @php else: @endphp
                    <div class="stat-value">-</div>
                    <div class="stat-sub">無資料</div>
                @php endif; @endphp
            </div>

            <!-- 近10場勝率 -->
            <div class="stat-card">
                <div class="stat-label">近10場勝率</div>
                @php if ($recent10Stats['rate'] !== null): @endphp
                    <div class="stat-value @php 
                        if ($recent10Stats['rate'] >= 55) echo e('high');
                        elseif ($recent10Stats['rate'] >= 45) echo e('mid');
                        else echo e('low');
                    @endphp">{{ $recent10Stats['rate'] }}%</div>
                    <div class="stat-sub">{{ $recent10Stats['win'] }} 勝 {{ $recent10Stats['lose'] }} 敗</div>
                @php else: @endphp
                    <div class="stat-value">-</div>
                    <div class="stat-sub">未達10場</div>
                @php endif; @endphp
            </div>

            <!-- BONUS勝率 -->
            <div class="stat-card">
                <div class="stat-label">BONUS勝率</div>
                @php if ($bonusStats['rate'] !== null): @endphp
                    <div class="stat-value @php 
                        if ($bonusStats['rate'] >= 55) echo e('high');
                        elseif ($bonusStats['rate'] >= 45) echo e('mid');
                        else echo e('low');
                    @endphp">{{ $bonusStats['rate'] }}%</div>
                    <div class="stat-sub">{{ $bonusStats['win'] }} 勝 {{ $bonusStats['lose'] }} 敗</div>
                @php else: @endphp
                    <div class="stat-value">-</div>
                    <div class="stat-sub">無資料</div>
                @php endif; @endphp
            </div>

            <!-- 連續狀態 -->
            <div class="stat-card">
                <div class="stat-label">連續狀態</div>
                <div class="stat-value @php 
                    if ($streakStats['type'] == 'win') echo e('high');
                    elseif ($streakStats['type'] == 'lose') echo e('low');
                @endphp">{{ $streakStats['text'] }}</div>
                <div class="stat-sub">保持中</div>
            </div>

            <!-- 總場次 -->
            <div class="stat-card">
                <div class="stat-label">本月總場次</div>
                <div class="stat-value">{{ $totalStats['total'] }}</div>
                <div class="stat-sub">一般賽事</div>
            </div>
        </div>

        <!-- 評鑑指數區塊 -->
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 15px;">
            <h2 class="section-title" style="margin-bottom: 0; border-bottom: none;">評鑑指數</h2>
            <button class="edit-evaluation-btn" onclick="openMonthlyEvaluationModal()">
                <svg width="16" height="16" viewBox="0 0 16 16" fill="none" style="margin-right: 6px;">
                    <path d="M11.333 2.00004C11.5081 1.82494 11.716 1.68605 11.9447 1.59129C12.1735 1.49653 12.4187 1.44775 12.6663 1.44775C12.914 1.44775 13.1592 1.49653 13.3879 1.59129C13.6167 1.68605 13.8246 1.82494 13.9997 2.00004C14.1748 2.17513 14.3137 2.383 14.4084 2.61178C14.5032 2.84055 14.552 3.08575 14.552 3.33337C14.552 3.58099 14.5032 3.82619 14.4084 4.05497C14.3137 4.28374 14.1748 4.49161 13.9997 4.66671L5.33301 13.3334L1.33301 14.6667L2.66634 10.6667L11.333 2.00004Z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                編輯評鑑分數
            </button>
        </div>
        <div style="border-bottom: 2px solid #e2e8f0; margin-bottom: 15px;"></div>
        
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">交稿時間</div>
                <div class="stat-value">
                    {{ $evaluation['score_delivery_time'] !== null ? $evaluation['score_delivery_time'] : '-' }}
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">規範遵照程度</div>
                <div class="stat-value">
                    {{ $evaluation['score_compliance'] !== null ? $evaluation['score_compliance'] : '-' }}
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">分析師專業</div>
                <div class="stat-value">
                    {{ $evaluation['score_professionalism'] !== null ? $evaluation['score_professionalism'] : '-' }}
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">互動與廠商彩迷反饋</div>
                <div class="stat-value">
                    {{ $evaluation['score_interaction_avg'] !== null ? round($evaluation['score_interaction_avg']) : '-' }}
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">自發性 & 勝率</div>
                <div class="stat-value {{ $evaluation['score_initiative_winrate_total'] > 0 ? 'positive' : ($evaluation['score_initiative_winrate_total'] < 0 ? 'negative' : '') }}">
                    @php 
                    if ($evaluation['score_initiative_winrate_total'] > 0) {
                        echo e('+' . $evaluation['score_initiative_winrate_total']);
                    } elseif ($evaluation['score_initiative_winrate_total'] < 0) {
                        echo e($evaluation['score_initiative_winrate_total']);
                    } else {
                        echo e('0');
                    }
                    @endphp
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">額外重大加扣分</div>
                <div class="stat-value {{ $evaluation['score_extra_adjustment'] > 0 ? 'positive' : ($evaluation['score_extra_adjustment'] < 0 ? 'negative' : '') }}">
                    @php 
                    if ($evaluation['score_extra_adjustment'] > 0) {
                        echo e('+' . $evaluation['score_extra_adjustment']);
                    } elseif ($evaluation['score_extra_adjustment'] < 0) {
                        echo e($evaluation['score_extra_adjustment']);
                    } else {
                        echo e('0');
                    }
                    @endphp
                </div>
            </div>
        </div>

        <!-- 賽事成績表格 -->
        <h2 class="section-title">賽事成績紀錄</h2>
        
        @php if (count($gameRecords) > 0): @endphp
        <table>
            <thead>
                <tr>
                    <th>日期</th>
                    <th>賽事</th>
                    <th>推薦內容</th>
                    <th>推薦結果</th>
                    <th>類型</th>
                    <th>評鑑分數</th>
                </tr>
            </thead>
            <tbody>
                @php foreach ($gameRecords as $record): @endphp
                <tr>
                    <td class="date-cell">
                        <span class="game-id" @if($record['game_code_unverified']) title="待查證：賽事編號來源" @endif>({{ $record['game_id'] }})</span>
                        {{ $record['date'] }}
                    </td>
                    <td class="match-cell">{{ $record['matchup'] ?: '-' }}</td>
                    <td class="recommend-cell">
                        @php if (!empty($record['is_absent'])): @endphp
                            <span style="color:#94a3b8;">-</span>
                        @php elseif ($record['is_long'] == 1 && !empty($record['recommend_pick'])): @endphp
                            <a href="{{ $record['recommend_pick'] }}" target="_blank" style="color:#6366f1; text-decoration:none; font-weight:500;">
                                {{ $record['recommend_pick'] }}
                            </a>
                        @php else: @endphp
                            {{ $record['recommend_pick'] }}
                        @php endif; @endphp
                    </td>
                    <td>
                        @php if ($record['is_long'] == 1): @endphp
                            <span class="result-badge" style="background:#f1f5f9; color:#94a3b8;">-</span>
                        @php elseif ($record['is_win'] == 1): @endphp
                            <span class="result-badge result-win">贏</span>
                        @php elseif ($record['is_win'] == 2): @endphp
                            <span class="result-badge result-lose">輸</span>
                        @php else: @endphp
                            <span class="result-badge" style="background:#f1f5f9; color:#94a3b8;">未結算</span>
                        @php endif; @endphp
                    </td>
                    <td>
                        @php if (!empty($record['is_absent'])): @endphp
                            <span class="bonus-badge" style="background:#dc2626; color:#fff;">曠職</span>
                        @php elseif ($record['is_substitute'] > 0): @endphp
                            <span class="bonus-badge" style="background:#f59e0b; color:#fff;">代班</span>
                        @php elseif ($record['is_bonus'] == 1): @endphp
                            <span class="bonus-badge bonus-yes">BONUS</span>
                        @php elseif ($record['is_long'] == 1): @endphp
                            <span class="bonus-badge" style="background:#6366f1; color:#fff;">分析文</span>
                        @php else: @endphp
                            <span class="bonus-badge bonus-no">-</span>
                        @php endif; @endphp
                    </td>
                    <td>
                    @php if (!empty($record['is_absent'])): @endphp
                        <span class="score-badge score-poor"
                        style="cursor: pointer;"
                        data-pick-id="{{ $record['id'] }}"
                        data-analyst-name="{{ $analyst['analyst_name'] }}"
                        data-recommend=""
                        data-game-id="{{ $record['game_id'] }}"
                        data-matchup="賽事資訊"
                        data-game-info="{{ date('Y/m/d H:i', strtotime($record['recommended_time'])) }}"
                        data-type="absent"
                        onclick="openPickRatingModal(this)">20</span>
                    @php elseif ($record['total_score'] !== null): @endphp
                        <span class="score-badge @php 
                            if ($record['total_score'] >= 85) echo e('score-excellent');
                            elseif ($record['total_score'] >= 75) echo e('score-good');
                            elseif ($record['total_score'] >= 60) echo e('score-fair');
                            else echo e('score-poor');
                        @endphp" 
                        style="cursor: pointer;"
                        data-pick-id="{{ $record['id'] }}"
                        data-analyst-name="{{ $analyst['analyst_name'] }}"
                        data-recommend="{{ $record['recommend_pick'] }}"
                        data-game-id="{{ $record['game_id'] }}"
                        data-matchup="賽事資訊"
                        data-game-info="{{ date('Y/m/d H:i', strtotime($record['recommended_time'])) }}"
                        data-type="{{ $record['is_bonus'] == 1 ? 'bonus' : 'short' }}"
                        onclick="openPickRatingModal(this)">{{ round($record['total_score']/3) }}</span>
                    @php else: @endphp
                        <span class="score-badge score-none" 
                        style="cursor: pointer;"
                        data-pick-id="{{ $record['id'] }}"
                        data-analyst-name="{{ $analyst['analyst_name'] }}"
                        data-recommend="{{ $record['recommend_pick'] }}"
                        data-game-id="{{ $record['game_id'] }}"
                        data-matchup="賽事資訊"
                        data-game-info="{{ date('Y/m/d H:i', strtotime($record['recommended_time'])) }}"
                        data-type="{{ $record['is_bonus'] == 1 ? 'bonus' : 'short' }}"
                        onclick="openPickRatingModal(this)">-</span>
                    @php endif; @endphp
                </td>
                </tr>
                @php endforeach; @endphp
            </tbody>
        </table>
        @php else: @endphp
        <div class="no-data">目前無賽事記錄</div>
        @php endif; @endphp
    </div>

    <!-- 月度評鑑 Modal (4~6) -->
    <div class="modal-overlay" id="monthlyEvaluationModal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">📋 月度評鑑</span>
                <button type="button" class="modal-close" onclick="closeMonthlyEvaluationModal()">×</button>
            </div>
            
            <form id="monthlyEvaluationForm" onsubmit="saveMonthlyEvaluation(event)">
                <input type="hidden" name="revision" value="{{ $report['revision'] }}">
                <input type="hidden" name="source_sha256" value="{{ $report['source_sha256'] }}">
                <div class="modal-body">
                    <input type="hidden" id="analystId" value="{{ $analyst['id'] }}">
                    <input type="hidden" id="evalMonth" value="{{ $currentMonth }}">
                    
                    <!-- (1) 互動與合作廠商、彩迷反饋 -->
                    @php $daysInMonth = date('t', strtotime($currentMonth . '-01')); @endphp
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#fef3c7; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">🤝</span>
                            (4) 互動與合作廠商、彩迷反饋
                            <span class="rating-section-score" id="monthly-section1-score">60</span>
                        </div>
                        <div class="rating-item-row">
                            <span>互動與合作廠商、彩迷反饋 W1</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="w1" data-value="40" onclick="setMonthlyToggle(this)">40</button>
                                <button type="button" class="toggle-btn" data-key="w1" data-value="60" onclick="setMonthlyToggle(this)">60</button>
                                <button type="button" class="toggle-btn" data-key="w1" data-value="80" onclick="setMonthlyToggle(this)">80</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>互動與合作廠商、彩迷反饋 W2</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="w2" data-value="40" onclick="setMonthlyToggle(this)">40</button>
                                <button type="button" class="toggle-btn" data-key="w2" data-value="60" onclick="setMonthlyToggle(this)">60</button>
                                <button type="button" class="toggle-btn" data-key="w2" data-value="80" onclick="setMonthlyToggle(this)">80</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>互動與合作廠商、彩迷反饋 W3</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="w3" data-value="40" onclick="setMonthlyToggle(this)">40</button>
                                <button type="button" class="toggle-btn" data-key="w3" data-value="60" onclick="setMonthlyToggle(this)">60</button>
                                <button type="button" class="toggle-btn" data-key="w3" data-value="80" onclick="setMonthlyToggle(this)">80</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>互動與合作廠商、彩迷反饋 W4</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="w4" data-value="40" onclick="setMonthlyToggle(this)">40</button>
                                <button type="button" class="toggle-btn" data-key="w4" data-value="60" onclick="setMonthlyToggle(this)">60</button>
                                <button type="button" class="toggle-btn" data-key="w4" data-value="80" onclick="setMonthlyToggle(this)">80</button>
                            </div>
                        </div>
                        @php if ($daysInMonth >= 29): @endphp
                        <div class="rating-item-row" id="w5-row">
                            <span>互動與合作廠商、彩迷反饋 W5</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="w5" data-value="40" onclick="setMonthlyToggle(this)">40</button>
                                <button type="button" class="toggle-btn" data-key="w5" data-value="60" onclick="setMonthlyToggle(this)">60</button>
                                <button type="button" class="toggle-btn" data-key="w5" data-value="80" onclick="setMonthlyToggle(this)">80</button>
                            </div>
                        </div>
                        @php endif; @endphp
                        <div class="rating-item-row">
                            <span>合作商反饋加分項</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn" data-key="feedback" data-value="-10" onclick="setMonthlyToggle(this)">-10</button>
                                <button type="button" class="toggle-btn active" data-key="feedback" data-value="0" onclick="setMonthlyToggle(this)">0</button>
                                <button type="button" class="toggle-btn" data-key="feedback" data-value="10" onclick="setMonthlyToggle(this)">+10</button>
                            </div>
                        </div>
                    </div>

                    <!-- (2) 其他自發性&勝率加分 -->
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#e0e7ff; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">⭐</span>
                            (5) 其他自發性&勝率加分
                            <span class="rating-section-score" id="monthly-section2-score">0</span>
                        </div>
                        <div class="rating-item-row">
                            <span>自發性 (0~5)</span>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="btn-score-mini btn-minus" onclick="adjustMonthlyInitiative(-1)">−</button>
                                <span id="monthly-initiative-score" class="score-display">0</span>
                                <button type="button" class="btn-score-mini btn-plus" onclick="adjustMonthlyInitiative(1)">+</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>勝率（自動計算）</span>
                            <span id="monthly-winrate-score" class="score-display readonly">0</span>
                        </div>
                    </div>

                    <!-- (3) 額外重大加扣分 -->
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#ffe4e6; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">🎁</span>
                            (6) 額外重大加扣分
                            <span class="rating-section-score" id="monthly-section3-score">0</span>
                        </div>
                        <div class="rating-item-row">
                            <span>額外調整 (-50 ~ +5)</span>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="btn-score-mini btn-minus" onclick="adjustMonthlyExtra(-5)">−</button>
                                <span id="monthly-extra-score" class="score-display">0</span>
                                <button type="button" class="btn-score-mini btn-plus" onclick="adjustMonthlyExtra(1)">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-save" onclick="saveMonthlyEvaluation(event)">💾 儲存評鑑</button>
                    <button type="button" class="btn btn-cancel" onclick="closeMonthlyEvaluationModal()">取消</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 場次評鑑 Modal (1~3) -->
    <div class="modal-overlay" id="pickRatingModal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="modal-title">📋 場次評鑑</span>
                <button type="button" class="modal-close" onclick="closePickRatingModal()">×</button>
            </div>
            
            <form id="pickRatingForm">
                <div class="modal-body">
                    <input type="hidden" id="pickRatingPickId">
                    
                    <!-- 場次 + 分析師資訊 -->
                    <div style="background:#f9fafb; border-radius:10px; padding:14px; margin-bottom:16px; border:1px solid #e5e7eb;">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:12px; padding-bottom:12px; border-bottom:1px dashed #e5e7eb;">
                            <span id="pickRatingGameBadge" style="padding:6px 14px; border-radius:999px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); color:#fff; font-size:14px; font-weight:800;">G21</span>
                            <div>
                                <div id="pickRatingMatchup" style="font-weight:700; color:#111; font-size:14px;">賽事資訊</div>
                                <div id="pickRatingGameInfo" style="font-size:12px; color:#6b7280;">2026/02/05 16:00</div>
                            </div>
                        </div>
                        <div style="display:flex; align-items:center; gap:12px;">
                            <div id="pickRatingAvatar" style="width:44px; height:44px; border-radius:50%; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.1rem; font-weight:700;">?</div>
                            <div style="flex:1;">
                                <div id="pickRatingAnalystName" style="font-size:15px; font-weight:800; color:#111;">分析師</div>
                                <div id="pickRatingAnalystMeta" style="font-size:12px; color:#6b7280;">推薦：-</div>
                            </div>
                            <div style="text-align:center; padding:8px 14px; background:#fff; border-radius:8px; border:1px solid #e5e7eb;">
                                <div style="font-size:10px; color:#6b7280;">平均分</div>
                                <div id="pickRatingTotal" style="font-size:22px; font-weight:900; color:#3b82f6;">0</div>
                            </div>
                        </div>
                    </div>

                    <!-- (1) 交稿時間 -->
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#dbeafe; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">⏰</span>
                            (1) 交稿時間
                            <span class="rating-section-score" id="pick-section1-score">60</span>
                        </div>
                        <div class="rating-item-row">
                            <span>交稿時間評分</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn" data-key="submitTime" data-value="40" onclick="setPickToggle(this)">遲交 40</button>
                                <button type="button" class="toggle-btn active" data-key="submitTime" data-value="60" onclick="setPickToggle(this)">準時 60</button>
                      
                            </div>
                        </div>
                    </div>

                    <!-- (2) 規範遵照程度 -->
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#fce7f3; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">📏</span>
                            (2) 規範遵照程度
                            <span class="rating-section-score" id="pick-section2-score">60</span>
                        </div>
                        <div class="rating-item-row">
                            <span>是否符合文章字數規定</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="wordCount" data-value="60" onclick="setPickToggle(this)">是 60</button>
                                <button type="button" class="toggle-btn" data-key="wordCount" data-value="40" onclick="setPickToggle(this)">否 40</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>是否符合文章格式規定</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="formatRule" data-value="60" onclick="setPickToggle(this)">是 60</button>
                                <button type="button" class="toggle-btn" data-key="formatRule" data-value="40" onclick="setPickToggle(this)">否 40</button>
                            </div>
                        </div>
                    </div>

                    <!-- (3) 分析師專業 -->
                    <div class="rating-section">
                        <div class="rating-section-title">
                            <span style="width:26px; height:26px; border-radius:6px; background:#dcfce7; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">🎯</span>
                            (3) 分析師專業
                            <span class="rating-section-score" id="pick-section3-score">90</span>
                        </div>
                        <div class="rating-item-row">
                            <span>是否有錯別字</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="typo" data-value="20" onclick="setPickToggle(this)">無 20</button>
                                <button type="button" class="toggle-btn" data-key="typo" data-value="10" onclick="setPickToggle(this)">少 10</button>
                                <button type="button" class="toggle-btn" data-key="typo" data-value="0" onclick="setPickToggle(this)">多 0</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>語意是否表達不清</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="clarity" data-value="20" onclick="setPickToggle(this)">清楚 20</button>
                                <button type="button" class="toggle-btn" data-key="clarity" data-value="10" onclick="setPickToggle(this)">尚可 10</button>
                                <button type="button" class="toggle-btn" data-key="clarity" data-value="0" onclick="setPickToggle(this)">不清 0</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>引用資料是否有誤</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="reference" data-value="20" onclick="setPickToggle(this)">正確 20</button>
                                <button type="button" class="toggle-btn" data-key="reference" data-value="10" onclick="setPickToggle(this)">小誤 10</button>
                                <button type="button" class="toggle-btn" data-key="reference" data-value="0" onclick="setPickToggle(this)">有誤 0</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>邏輯是否互相牴觸</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="logic" data-value="20" onclick="setPickToggle(this)">無 20</button>
                                <button type="button" class="toggle-btn" data-key="logic" data-value="10" onclick="setPickToggle(this)">輕微 10</button>
                                <button type="button" class="toggle-btn" data-key="logic" data-value="0" onclick="setPickToggle(this)">有 0</button>
                            </div>
                        </div>
                        <div class="rating-item-row">
                            <span>用字是否過於激進、偏激或語帶髒字</span>
                            <div class="rating-toggle">
                                <button type="button" class="toggle-btn active" data-key="wording" data-value="10" onclick="setPickToggle(this)">無 10</button>
                                <button type="button" class="toggle-btn" data-key="wording" data-value="5" onclick="setPickToggle(this)">輕微 5</button>
                                <button type="button" class="toggle-btn" data-key="wording" data-value="0" onclick="setPickToggle(this)">有 0</button>
                            </div>
                        </div>
                        <div class="rating-item-row" style="background:#fffbeb; border-color:#fef3c7;">
                            <span>⭐ 額外加分項目（最高 +10 分）</span>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <button type="button" class="btn-score-mini btn-minus" onclick="adjustPickBonus(-1)">−</button>
                                <span id="pick-bonus" class="score-display" style="min-width:40px;">0</span>
                                <button type="button" class="btn-score-mini btn-plus" onclick="adjustPickBonus(1)">+</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-save" onclick="savePickRating()">💾 儲存評鑑</button>
                    <button type="button" class="btn btn-cancel" onclick="closePickRatingModal()">取消</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        var analystId = {{ \Illuminate\Support\Js::from($analyst['id']) }};
        var currentMonth = {{ \Illuminate\Support\Js::from($currentMonth) }};
        var tabsContainer = document.getElementById('tabsContainer');
        var daysInMonth = {{ \Illuminate\Support\Js::from((int)date('t', strtotime($currentMonth . '-01'))) }};

        // ==================== 月度評鑑 (4~6) ====================
        var monthlyRatingData = {
            w1: 40,
            w2: 40,
            w3: 40,
            w4: 40,
            w5: 40,
            feedback: 0,
            initiative: 0,
            winrate: 0,
            extra: 0
        };

        function openMonthlyEvaluationModal() {
            // 載入現有資料
            loadMonthlyEvaluationData();
            document.getElementById('monthlyEvaluationModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeMonthlyEvaluationModal() {
            document.getElementById('monthlyEvaluationModal').classList.remove('active');
            document.body.style.overflow = '';
        }

        function loadMonthlyEvaluationData() {
            // 從 PHP 傳入的資料設定初始值
            monthlyRatingData.w1 = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_w1'] !== null ? $evaluation['score_interaction_w1'] : 40)) }};
            monthlyRatingData.w2 = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_w2'] !== null ? $evaluation['score_interaction_w2'] : 40)) }};
            monthlyRatingData.w3 = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_w3'] !== null ? $evaluation['score_interaction_w3'] : 40)) }};
            monthlyRatingData.w4 = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_w4'] !== null ? $evaluation['score_interaction_w4'] : 40)) }};
            monthlyRatingData.w5 = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_w5'] !== null ? $evaluation['score_interaction_w5'] : 40)) }};
            monthlyRatingData.initiative = {{ \Illuminate\Support\Js::from((float)($evaluation['score_initiative'] !== null ? $evaluation['score_initiative'] : 0)) }};
            monthlyRatingData.winrate = {{ \Illuminate\Support\Js::from((float)($evaluation['score_winrate_bonus'] !== null ? $evaluation['score_winrate_bonus'] : 0)) }};
            monthlyRatingData.extra = {{ \Illuminate\Support\Js::from((float)($evaluation['score_extra_adjustment'] !== null ? $evaluation['score_extra_adjustment'] : 0)) }};
            monthlyRatingData.feedback = {{ \Illuminate\Support\Js::from((float)($evaluation['score_interaction_feedback'] !== null ? $evaluation['score_interaction_feedback'] : 0)) }};
            // 更新按鈕狀態
            updateMonthlyButtonStates();
            
            // 更新顯示值
            var initiativeEl = document.getElementById('monthly-initiative-score');
            initiativeEl.textContent = monthlyRatingData.initiative;
            initiativeEl.classList.remove('positive', 'negative');
            if (monthlyRatingData.initiative > 0) initiativeEl.classList.add('positive');
            
            document.getElementById('monthly-winrate-score').textContent = monthlyRatingData.winrate;
            
            var extraEl = document.getElementById('monthly-extra-score');
            extraEl.textContent = monthlyRatingData.extra > 0 ? '+' + monthlyRatingData.extra : monthlyRatingData.extra;
            extraEl.classList.remove('positive', 'negative');
            if (monthlyRatingData.extra > 0) extraEl.classList.add('positive');
            else if (monthlyRatingData.extra < 0) extraEl.classList.add('negative');
            
            updateMonthlyScores();
        }

        function updateMonthlyButtonStates() {
            document.querySelectorAll('#monthlyEvaluationModal .toggle-btn').forEach(function(btn) {
                var key = btn.getAttribute('data-key');
                var value = parseInt(btn.getAttribute('data-value'));
                btn.classList.remove('active');
                if (monthlyRatingData[key] === value) {
                    btn.classList.add('active');
                }
            });
        }

        function setMonthlyToggle(btn) {
            var key = btn.getAttribute('data-key');
            var value = parseInt(btn.getAttribute('data-value'));
            
            btn.parentElement.querySelectorAll('.toggle-btn').forEach(function(b) {
                b.classList.remove('active');
            });
            btn.classList.add('active');
            
            monthlyRatingData[key] = value;
            updateMonthlyScores();
        }

        function adjustMonthlyInitiative(delta) {
            var newVal = monthlyRatingData.initiative + delta;
            if (newVal < -10) newVal = -10;
            if (newVal > 5) newVal = 5;
            
            monthlyRatingData.initiative = newVal;
            
            var el = document.getElementById('monthly-initiative-score');
            el.textContent = newVal;
            el.classList.remove('positive', 'negative');
            if (newVal > 0) el.classList.add('positive');
            
            updateMonthlyScores();
        }

        function adjustMonthlyExtra(delta) {
            var newVal = monthlyRatingData.extra + delta;
            if (newVal < -50) newVal = -50;
            if (newVal > 5) newVal = 5;
            
            monthlyRatingData.extra = newVal;
            
            var el = document.getElementById('monthly-extra-score');
            el.textContent = newVal > 0 ? '+' + newVal : newVal;
            el.classList.remove('positive', 'negative');
            if (newVal > 0) el.classList.add('positive');
            else if (newVal < 0) el.classList.add('negative');
            
            updateMonthlyScores();
        }

        function updateMonthlyScores() {
            // (1) 互動與合作廠商、彩迷反饋
            var w5Value = daysInMonth >= 29 ? monthlyRatingData.w5 : 0;
            var w5Count = daysInMonth >= 29 ? 5 : 4;
            var section1 = ((monthlyRatingData.w1 + monthlyRatingData.w2 + monthlyRatingData.w3 + monthlyRatingData.w4 + w5Value) / w5Count) + monthlyRatingData.feedback;
            document.getElementById('monthly-section1-score').textContent = Math.round(section1);
            
            // (2) 其他自發性&勝率加分
            var section2 = monthlyRatingData.initiative + monthlyRatingData.winrate;
            document.getElementById('monthly-section2-score').textContent = section2;
            
            // (3) 額外重大加扣分
            var section3 = monthlyRatingData.extra;
            document.getElementById('monthly-section3-score').textContent = section3;
        }

        function saveMonthlyEvaluation(event) {
            event.preventDefault();
            
            var data = {
                analyst_id: analystId,
                eval_month: currentMonth,
                score_interaction_w1: monthlyRatingData.w1,
                score_interaction_w2: monthlyRatingData.w2,
                score_interaction_w3: monthlyRatingData.w3,
                score_interaction_w4: monthlyRatingData.w4,
                score_interaction_w5: daysInMonth >= 29 ? monthlyRatingData.w5 : null,
                score_interaction_feedback: monthlyRatingData.feedback,
                score_initiative: monthlyRatingData.initiative,
                score_winrate_bonus: monthlyRatingData.winrate,
                score_extra_adjustment: monthlyRatingData.extra
            };
            
            var xhr = new XMLHttpRequest();
            xhr.open('POST', {{ \Illuminate\Support\Js::from(route('ppb.evaluations.saveEvaluation',[$report['subject']['type'],$report['subject']['id']])) }}, true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.setRequestHeader('X-CSRF-TOKEN', {{ \Illuminate\Support\Js::from(csrf_token()) }});
            
            xhr.onload = function() {
                if (xhr.status === 200) {
                    var res = JSON.parse(xhr.responseText);
                    if (res.code === 1) {
                        alert('保存成功！');
                        closeMonthlyEvaluationModal();
                        location.reload();
                    } else {
                        alert('保存失敗：' + res.msg);
                    }
                } else if (xhr.status === 409) {
                    var conflict = JSON.parse(xhr.responseText);
                    alert(conflict.msg);
                } else {
                    alert('保存失敗，請稍後再試');
                }
            };
            
            xhr.onerror = function() {
                alert('網絡錯誤，請稍後再試');
            };
            
            data.request_id=crypto.randomUUID(); data.revision={{ $report['revision'] }}; data.source_sha256={{ \Illuminate\Support\Js::from($report['source_sha256']) }}; data.month=currentMonth;
            var formData = [];
            for (var key in data) {
                formData.push(encodeURIComponent(key) + '=' + encodeURIComponent(data[key]));
            }
            
            xhr.send(formData.join('&'));
        }

        // ==================== 場次評鑑 (1~3) ====================
        var currentPickId = null;
        var pickRatingData = {
            submitTime: 60,
            wordCount: 60,
            formatRule: 60,
            typo: 20,
            clarity: 20,
            reference: 20,
            logic: 20,
            wording: 10,
            bonus: 0
        };

        function openPickRatingModal(el) {
            var pickId = el.getAttribute('data-pick-id');
            if (!pickId || pickId == '0') {
                alert('此分析師尚未指派');
                return;
            }
            
            currentPickId = pickId;
            
            // 設定顯示資料
            document.getElementById('pickRatingPickId').value = pickId;
            document.getElementById('pickRatingGameBadge').textContent = el.getAttribute('data-game-id') || 'G--';
            document.getElementById('pickRatingMatchup').textContent = el.getAttribute('data-matchup') || '';
            document.getElementById('pickRatingGameInfo').textContent = el.getAttribute('data-game-info') || '';
            
            var analystName = el.getAttribute('data-analyst-name') || '';
            document.getElementById('pickRatingAnalystName').textContent = analystName;
            document.getElementById('pickRatingAvatar').textContent = analystName.charAt(0) || '?';
            
            var recommend = el.getAttribute('data-recommend') || '尚未推薦';
            var type = el.getAttribute('data-type') || 'short';
            
            disablePickRatingModal(false);
            
            if (type === 'absent') {
                document.getElementById('pickRatingAnalystMeta').innerHTML = '<span style="display:inline-flex;align-items:center;background:#dc2626;color:#fff;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600;">曠職</span>';
                pickRatingData = {
                    submitTime: 20,
                    wordCount: 40,
                    formatRule: 40,
                    typo: 0,
                    clarity: 0,
                    reference: 0,
                    logic: 0,
                    wording: 0,
                    bonus: 0
                };
                updatePickButtonStates();
                updatePickScores();
                disablePickRatingModal(true);
                document.getElementById('pickRatingModal').classList.add('active');
                document.body.style.overflow = 'hidden';
                return;
            }
            
            var typeTag = type === 'bonus' ? '<span style="font-size:10px;padding:1px 6px;margin-left:4px;background:#f59e0b;color:#fff;border-radius:4px;">BONUS</span>' : '<span style="font-size:10px;padding:1px 6px;margin-left:4px;background:#6366f1;color:#fff;border-radius:4px;">短文</span>';
            document.getElementById('pickRatingAnalystMeta').innerHTML = '推薦：' + recommend + ' ' + typeTag;
            
            loadPickRatingData(pickId);
            document.getElementById('pickRatingModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }
        
        function disablePickRatingModal(disabled) {
            document.querySelectorAll('#pickRatingModal .toggle-btn').forEach(function(btn) {
                btn.disabled = disabled;
                btn.style.opacity = disabled ? '0.5' : '';
                btn.style.cursor = disabled ? 'not-allowed' : '';
            });
            document.querySelectorAll('#pickRatingModal .btn-score-mini').forEach(function(btn) {
                btn.disabled = disabled;
                btn.style.opacity = disabled ? '0.5' : '';
                btn.style.cursor = disabled ? 'not-allowed' : '';
            });
            var saveBtn = document.querySelector('#pickRatingModal .btn-save');
            saveBtn.disabled = disabled;
            saveBtn.style.opacity = disabled ? '0.5' : '';
        }

        function closePickRatingModal() {
            document.getElementById('pickRatingModal').classList.remove('active');
            document.body.style.overflow = '';
        }

        function loadPickRatingData(pickId) {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', {{ \Illuminate\Support\Js::from(route('ppb.evaluations.rating',[$report['subject']['type'],$report['subject']['id']])) }} + '?pick_id=' + encodeURIComponent(pickId) + '&month=' + currentMonth, true);
            xhr.onload = function() {
                var res = JSON.parse(xhr.responseText);
                if (res.code == 1 && res.data) {
                    var d = res.data;
                    pickRatingData = {
                        submitTime: pickScore(d.score_delivery_time, 60),
                        wordCount: pickScore(d.score_word_count, 60),
                        formatRule: pickScore(d.score_format, 60),
                        typo: pickScore(d.score_typos, 20),
                        clarity: pickScore(d.score_semantic_clarity, 20),
                        reference: pickScore(d.score_reference_accuracy, 20),
                        logic: pickScore(d.score_logic_consistency, 20),
                        wording: pickScore(d.score_language_appropriateness, 10),
                        bonus: pickScore(d.score_professional_bonus, 0)
                    };
                    
                    updatePickButtonStates();
                    
                    var bonusEl = document.getElementById('pick-bonus');
                    bonusEl.textContent = pickRatingData.bonus > 0 ? '+' + pickRatingData.bonus : pickRatingData.bonus;
                    bonusEl.classList.remove('positive', 'negative');
                    if (pickRatingData.bonus > 0) bonusEl.classList.add('positive');
                    else if (pickRatingData.bonus < 0) bonusEl.classList.add('negative');
                    
                    updatePickScores();
                } else {
                    resetPickRating();
                }
            };
            xhr.onerror = function() {
                console.error('載入評鑑資料失敗');
                resetPickRating();
            };
            xhr.send();
        }

        function updatePickButtonStates() {
            document.querySelectorAll('#pickRatingModal .toggle-btn').forEach(function(btn) {
                var key = btn.getAttribute('data-key');
                var value = parseInt(btn.getAttribute('data-value'));
                btn.classList.remove('active');
                if (pickRatingData[key] === value) {
                    btn.classList.add('active');
                }
            });
        }

        function resetPickRating() {
            pickRatingData = {
                submitTime: 60,
                wordCount: 60,
                formatRule: 60,
                typo: 20,
                clarity: 20,
                reference: 20,
                logic: 20,
                wording: 10,
                bonus: 0
            };
            
            updatePickButtonStates();
            
            document.getElementById('pick-bonus').textContent = '0';
            document.getElementById('pick-bonus').classList.remove('positive', 'negative');
            
            updatePickScores();
        }

        function setPickToggle(btn) {
            var key = btn.getAttribute('data-key');
            var value = parseInt(btn.getAttribute('data-value'));
            
            btn.parentElement.querySelectorAll('.toggle-btn').forEach(function(b) {
                b.classList.remove('active');
            });
            btn.classList.add('active');
            
            pickRatingData[key] = value;
            updatePickScores();
        }

        function adjustPickBonus(delta) {
            var newVal = pickRatingData.bonus + delta;
            if (newVal < -10) newVal = -10;
            if (newVal > 10) newVal = 10;
            
            pickRatingData.bonus = newVal;
            
            var el = document.getElementById('pick-bonus');
            el.textContent = newVal > 0 ? '+' + newVal : newVal;
            el.classList.remove('positive', 'negative');
            if (newVal > 0) el.classList.add('positive');
            else if (newVal < 0) el.classList.add('negative');
            
            updatePickScores();
        }

        function updatePickScores() {
            var section1 = pickRatingData.submitTime;
            document.getElementById('pick-section1-score').textContent = section1;
            
            var section2 = (pickRatingData.wordCount + pickRatingData.formatRule) / 2;
            document.getElementById('pick-section2-score').textContent = section2;
            
            var section3 = pickRatingData.typo + pickRatingData.clarity + pickRatingData.reference + 
                          pickRatingData.logic + pickRatingData.wording + pickRatingData.bonus;
            document.getElementById('pick-section3-score').textContent = section3;
            
            var total = Math.round((section1 + section2 + section3) / 3);
            var totalEl = document.getElementById('pickRatingTotal');
            totalEl.textContent = total;
            
            if (total >= 80) {
                totalEl.style.color = '#16a34a';
            } else if (total >= 60) {
                totalEl.style.color = '#3b82f6';
            } else {
                totalEl.style.color = '#dc2626';
            }
        }

        function savePickRating() {
            if (!currentPickId) {
                alert('缺少 pick_id');
                return;
            }
            
            var postData = {
                pick_id: currentPickId,
                score_delivery_time: pickRatingData.submitTime,
                score_word_count: pickRatingData.wordCount,
                score_format: pickRatingData.formatRule,
                score_typos: pickRatingData.typo,
                score_semantic_clarity: pickRatingData.clarity,
                score_reference_accuracy: pickRatingData.reference,
                score_logic_consistency: pickRatingData.logic,
                score_language_appropriateness: pickRatingData.wording,
                score_professional_bonus: pickRatingData.bonus
            };
            
            var xhr = new XMLHttpRequest();
            xhr.open('POST', {{ \Illuminate\Support\Js::from(route('ppb.evaluations.saveRating',[$report['subject']['type'],$report['subject']['id']])) }}, true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.setRequestHeader('X-CSRF-TOKEN', {{ \Illuminate\Support\Js::from(csrf_token()) }});
            xhr.onload = function() {
                var res = JSON.parse(xhr.responseText);
                if (res.code == 1) {
                    alert('評鑑已儲存！\n平均分：' + document.getElementById('pickRatingTotal').textContent);
                    closePickRatingModal();
                    location.reload();
                } else {
                    alert('儲存失敗：' + (res.msg || '未知錯誤'));
                }
            };
            xhr.onerror = function() {
                alert('儲存失敗，請稍後再試');
            };
            
            postData.request_id=crypto.randomUUID(); postData.revision={{ $report['revision'] }}; postData.source_sha256={{ \Illuminate\Support\Js::from($report['source_sha256']) }}; postData.month=currentMonth;
            var formData = [];
            for (var key in postData) {
                formData.push(encodeURIComponent(key) + '=' + encodeURIComponent(postData[key]));
            }
            xhr.send(formData.join('&'));
        }

        // ==================== 月份標籤 ====================
        window.addEventListener('DOMContentLoaded', function() {
            loadAvailableMonths();
        });

        function loadAvailableMonths() {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', {{ \Illuminate\Support\Js::from(route('ppb.evaluations.months',[$report['subject']['type'],$report['subject']['id']])) }} + '?analyst_id=' + analystId, true);
            xhr.onload = function() {
                if (xhr.status === 200) {
                    var res = JSON.parse(xhr.responseText);
                    if (res.code === 1 && res.data.length > 0) {
                        generateMonthTabs(res.data);
                    } else {
                        tabsContainer.innerHTML = '<div class="tab active">無資料</div>';
                    }
                }
            };
            xhr.onerror = function() {
                tabsContainer.innerHTML = '<div class="tab active">載入失敗</div>';
            };
            xhr.send();
        }

        function generateMonthTabs(months) {
            var html = '';
            months.forEach(function(m) {
                var isActive = m.value === currentMonth ? ' active' : '';
                html += '<div class="tab' + isActive + '" data-month="' + m.value + '">' + m.label + '</div>';
            });
            tabsContainer.innerHTML = html;
            bindTabEvents();
        }

        function bindTabEvents() {
            var tabs = document.querySelectorAll('.tab');
            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    var selectedMonth = this.getAttribute('data-month');
                    if (selectedMonth && selectedMonth !== currentMonth) {
                        window.location.href = {{ \Illuminate\Support\Js::from(route('ppb.evaluations.show',[$report['subject']['type'],$report['subject']['id']])) }} + '?id=' + analystId + '&month=' + selectedMonth;
                    }
                });
            });
        }
        // 只有在值真的不存在（null/undefined/空字串）時才用預設值，0 是合法值要保留
        function pickScore(val, defaultVal) {
            if (val === null || val === undefined || val === '') {
                return defaultVal;
            }
            var n = parseInt(val);
            return isNaN(n) ? defaultVal : n;
        }

    </script>
</body>
</html>