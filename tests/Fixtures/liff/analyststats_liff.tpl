<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo $analyst['analyst_name']; ?> - 個人戰績</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; -webkit-tap-highlight-color: transparent; }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Microsoft JhengHei', sans-serif;
            background: #f0f2f5;
            padding-bottom: 30px;
        }

        .container { width: 100%; padding: 16px 12px; }

        /* 分析師資訊區 */
        .analyst-header {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 16px;
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.08);
            margin-bottom: 14px;
        }

        .analyst-avatar {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            overflow: hidden;
            flex-shrink: 0;
            background: linear-gradient(135deg, #6366f1, #8b5cf6);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-size: 1.6rem;
            font-weight: 700;
        }
        
        .analyst-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: center top;
            display: block;
        }

        .analyst-info { flex: 1; min-width: 0; }

        .analyst-name {
            font-size: 1.2rem;
            font-weight: 700;
            color: #1e293b;
        }

        .analyst-subtitle {
            font-size: 0.8rem;
            color: #64748b;
            margin-top: 2px;
        }

        .analyst-score-block {
            text-align: center;
            flex-shrink: 0;
        }

        .score-value {
            font-size: 1.6rem;
            font-weight: 900;
            line-height: 1.1;
            background: linear-gradient(135deg, #3730a3, #6366f1);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .score-label {
            font-size: 0.65rem;
            color: #64748b;
            font-weight: 600;
        }

        .score-sub {
            font-size: 0.6rem;
            color: #475569;
            font-weight: 500;
        }

        .score-value.low { 
            background: none;
            -webkit-text-fill-color: #dc2626;
            color: #dc2626;
        }

        /* 月份標籤 */
        .tabs-wrap {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none;
            margin-bottom: 14px;
        }

        .tabs-wrap::-webkit-scrollbar { display: none; }

        .tabs {
            display: flex;
            gap: 8px;
            padding: 2px 0;
            width: max-content;
        }

        .tab {
            border: 1px solid #e5e7eb;
            background: #fff;
            color: #374151;
            padding: 8px 14px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            white-space: nowrap;
            transition: .15s ease;
        }

        .tab.active {
            border-color: #c7d2fe;
            background: #eef2ff;
            color: #3730a3;
        }

        /* 統計卡片 */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            margin-bottom: 14px;
        }

        .stat-card {
            background: #fff;
            border-radius: 10px;
            padding: 12px 8px;
            text-align: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }

        .stat-label {
            font-size: 0.68rem;
            color: #64748b;
            margin-bottom: 5px;
            letter-spacing: 0.3px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
        }

        .stat-value {
            font-size: 1.15rem;
            font-weight: 700;
            color: #1e293b;
        }

        .stat-value.high { color: #16a34a; }
        .stat-value.mid  { color: #f59e0b; }
        .stat-value.low  { color: #dc2626; }
        .stat-value.positive { color: #16a34a; }
        .stat-value.negative { color: #dc2626; }

        .stat-sub {
            font-size: 0.7rem;
            color: #94a3b8;
            margin-top: 2px;
        }

        /* 小問號樣式 */
        .help-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 16px;
            height: 16px;
            background: #d1d5db;
            color: #6b7280;
            border-radius: 50%;
            font-size: 11px;
            font-weight: bold;
            cursor: pointer;
            flex-shrink: 0;
        }

        .help-icon:hover {
            background: #9ca3af;
            color: #fff;
        }

        /* 說明彈出框 */
        .help-popup {
            display: none;
            position: fixed;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            width: 280px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.3);
            z-index: 1000;
            padding: 0;
            overflow: hidden;
        }

        .help-popup.show {
            display: block;
        }

        .help-popup-header {
            background: #f3f4f6;
            padding: 14px 16px;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .help-popup-title {
            font-size: 15px;
            font-weight: bold;
            color: #1e293b;
        }

        .help-popup-close {
            background: none;
            border: none;
            font-size: 20px;
            color: #9ca3af;
            cursor: pointer;
            padding: 0;
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .help-popup-close:hover {
            color: #6b7280;
        }

        .help-popup-body {
            padding: 16px;
        }

        .help-popup-desc {
            font-size: 13px;
            color: #475569;
            line-height: 1.6;
            white-space: pre-wrap;
            word-break: break-word;
        }

        /* 遮罩背景 */
        .help-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.3);
            z-index: 999;
        }

        .help-overlay.show {
            display: block;
        }

        /* 評鑑指數 */
        .section-title {
            font-size: 0.95rem;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 2px solid #e2e8f0;
        }

        /* 賽事表格 */
        .table-wrap {
            background: #fff;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
            margin-bottom: 14px;
        }

        table { width: 100%; border-collapse: collapse; }

        thead th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 600;
            font-size: 0.75rem;
            padding: 10px 8px;
            text-align: center;
            border-bottom: 2px solid #cbd5e1;
            white-space: nowrap;
        }

        tbody tr:not(:last-child) { border-bottom: 1px solid #f1f5f9; }
        tbody tr:hover { background: #f8fafc; }

        td {
            padding: 10px 6px;
            color: #334155;
            font-size: 0.8rem;
            text-align: center;
            vertical-align: middle;
        }

        .date-cell { white-space: nowrap; font-size: 0.75rem; }
        .game-id   { color: #94a3b8; font-size: 0.7rem; display: block; }
        .match-cell { font-weight: 500; font-size: 0.78rem; text-align: left; padding-left: 8px; }

        .result-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 3px 10px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.75rem;
        }

        .result-win  { background: #dcfce7; color: #166534; }
        .result-lose { background: #fee2e2; color: #991b1b; }

        .bonus-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 3px 8px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.72rem;
        }

        .bonus-yes { background: #fef3c7; color: #92400e; }
        .bonus-no  { color: #cbd5e1; }

        .score-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 3px 10px;
            border-radius: 20px;
            font-weight: 700;
            font-size: 0.8rem;
        }

        .score-excellent { background: #dcfce7; color: #166534; }
        .score-good      { background: #dbeafe; color: #1e40af; }
        .score-fair      { background: #fef3c7; color: #92400e; }
        .score-poor      { background: #fee2e2; color: #991b1b; }
        .score-none      { color: #cbd5e1; font-weight: 400; }

        .no-data {
            text-align: center;
            padding: 30px;
            color: #94a3b8;
            font-size: 0.9rem;
        }

        /* 評鑑指數 grid */
        .eval-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            margin-bottom: 14px;
        }
    </style>
</head>
<body>
<div class="container">

    <!-- 分析師資訊 -->
    <div class="analyst-header">
        <div class="analyst-avatar">
            <img src="/Public/ui/images/<?php echo $analyst['analyst_name']; ?>.png" 
                 alt="<?php echo $analyst['analyst_name']; ?>"
                 onerror="this.style.display='none'; this.parentNode.innerHTML='<?php echo mb_substr($analyst['analyst_name'], 0, 1, 'UTF-8'); ?>';">
        </div>
        <div class="analyst-info">
            <div class="analyst-name"><?php echo $analyst['analyst_name']; ?></div>
            <p class="analyst-subtitle"><?php echo $analyst['analyst_level_text']; ?></p>
        </div>
        <div class="analyst-score-block">
            <div class="score-label">評鑑總分</div>
            <?php if ($totalEvaluationScore !== null && $totalEvaluationScore < 60): ?>
                <div class="score-value low"><?php echo $totalEvaluationScore; ?></div>
            <?php else: ?>
                <div class="score-value"><?php echo $totalEvaluationScore !== null ? $totalEvaluationScore : '-'; ?></div>
            <?php endif; ?>
            <div class="score-sub">本月綜合</div>
        </div>
        <div style="flex-shrink:0;">
            <img src="<?php echo $rankImage; ?>" alt="評級" style="width:50px; height:auto;">
        </div>
    </div>

    <!-- 月份標籤 -->
    <div class="tabs-wrap">
        <div class="tabs" id="tabsContainer"></div>
    </div>

    <!-- 統計卡片 -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-label">本月戰績</div>
            <?php if ($monthStats['rate'] !== null): ?>
                <div class="stat-value <?php echo $monthStats['rate'] >= 55 ? 'high' : ($monthStats['rate'] >= 45 ? 'mid' : 'low'); ?>">
                    <?php echo $monthStats['rate']; ?>%
                </div>
                <div class="stat-sub"><?php echo $monthStats['win']; ?>勝<?php echo $monthStats['lose']; ?>敗</div>
            <?php else: ?>
                <div class="stat-value">-</div>
                <div class="stat-sub">無資料</div>
            <?php endif; ?>
        </div>

        <div class="stat-card">
            <div class="stat-label">近10場</div>
            <?php if ($recent10Stats['rate'] !== null): ?>
                <div class="stat-value <?php echo $recent10Stats['rate'] >= 55 ? 'high' : ($recent10Stats['rate'] >= 45 ? 'mid' : 'low'); ?>">
                    <?php echo $recent10Stats['rate']; ?>%
                </div>
                <div class="stat-sub"><?php echo $recent10Stats['win']; ?>勝<?php echo $recent10Stats['lose']; ?>敗</div>
            <?php else: ?>
                <div class="stat-value">-</div>
                <div class="stat-sub">未達10場</div>
            <?php endif; ?>
        </div>

        <div class="stat-card">
            <div class="stat-label">BONUS</div>
            <?php if ($bonusStats['rate'] !== null): ?>
                <div class="stat-value <?php echo $bonusStats['rate'] >= 55 ? 'high' : ($bonusStats['rate'] >= 45 ? 'mid' : 'low'); ?>">
                    <?php echo $bonusStats['rate']; ?>%
                </div>
                <div class="stat-sub"><?php echo $bonusStats['win']; ?>勝<?php echo $bonusStats['lose']; ?>敗</div>
            <?php else: ?>
                <div class="stat-value">-</div>
                <div class="stat-sub">無資料</div>
            <?php endif; ?>
        </div>

        <div class="stat-card">
            <div class="stat-label">連續狀態</div>
            <div class="stat-value <?php echo $streakStats['type'] == 'win' ? 'high' : ($streakStats['type'] == 'lose' ? 'low' : ''); ?>">
                <?php echo $streakStats['text']; ?>
            </div>
            <div class="stat-sub">保持中</div>
        </div>

        <div class="stat-card">
            <div class="stat-label">本月場次</div>
            <div class="stat-value"><?php echo $totalStats['total']; ?></div>
            <div class="stat-sub">一般賽事</div>
        </div>
    </div>

    <!-- 評鑑指數 -->
    <div class="section-title">評鑑指數</div>
    <div class="eval-grid">
        <div class="stat-card">
            <div class="stat-label">
                交稿時間
                <span class="help-icon" onclick="showHelp('delivery')">?</span>
            </div>
            <div class="stat-value"><?php echo $evaluation['score_delivery_time'] !== null ? $evaluation['score_delivery_time'] : '-'; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">
                規範遵照
                <span class="help-icon" onclick="showHelp('compliance')">?</span>
            </div>
            <div class="stat-value"><?php echo $evaluation['score_compliance'] !== null ? $evaluation['score_compliance'] : '-'; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">
                分析師專業
                <span class="help-icon" onclick="showHelp('professional')">?</span>
            </div>
            <div class="stat-value"><?php echo $evaluation['score_professionalism'] !== null ? $evaluation['score_professionalism'] : '-'; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">
                互動反饋
                <span class="help-icon" onclick="showHelp('interaction')">?</span>
            </div>
            <div class="stat-value"><?php echo $evaluation['score_interaction_avg'] !== null ? round($evaluation['score_interaction_avg']) : '-'; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">
                自發性&勝率
                <span class="help-icon" onclick="showHelp('winrate')">?</span>
            </div>
            <div class="stat-value <?php echo $evaluation['score_initiative_winrate_total'] > 0 ? 'positive' : ($evaluation['score_initiative_winrate_total'] < 0 ? 'negative' : ''); ?>">
                <?php
                $v = $evaluation['score_initiative_winrate_total'];
                echo $v > 0 ? '+' . $v : $v;
                ?>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-label">
                額外加扣分
                <span class="help-icon" onclick="showHelp('adjustment')">?</span>
            </div>
            <div class="stat-value <?php echo $evaluation['score_extra_adjustment'] > 0 ? 'positive' : ($evaluation['score_extra_adjustment'] < 0 ? 'negative' : ''); ?>">
                <?php
                $e = $evaluation['score_extra_adjustment'];
                echo $e > 0 ? '+' . $e : $e;
                ?>
            </div>
        </div>
    </div>

    <!-- 賽事成績 -->
    <div class="section-title">賽事成績紀錄</div>

    <?php if (count($gameRecords) > 0): ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>日期</th>
                    <th>賽事</th>
                    <th>結果</th>
                    <th>類型</th>
                    <th>評鑑</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($gameRecords as $record): ?>
                <tr>
                    <td class="date-cell">
                        <span class="game-id"><?php echo $record['game_id']; ?></span>
                        <?php echo $record['date']; ?>
                    </td>
                    <td class="match-cell"><?php echo $record['matchup'] ?: '-'; ?></td>
                    <td>
                        <?php if ($record['is_long'] == 1): ?>
                            <span class="result-badge" style="background:#f1f5f9; color:#94a3b8;">-</span>
                        <?php elseif ($record['is_win'] == 1): ?>
                            <span class="result-badge result-win">贏</span>
                        <?php elseif ($record['is_win'] == 2): ?>
                            <span class="result-badge result-lose">輸</span>
                        <?php else: ?>
                            <span class="result-badge" style="background:#f1f5f9; color:#94a3b8;">未結算</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($record['is_absent'])): ?>
                            <span class="bonus-badge" style="background:#dc2626; color:#fff;">曠職</span>
                        <?php elseif ($record['is_substitute'] > 0): ?>
                            <span class="bonus-badge" style="background:#f59e0b; color:#fff;">代班</span>
                        <?php elseif ($record['is_bonus'] == 1): ?>
                            <span class="bonus-badge bonus-yes">BONUS</span>
                        <?php elseif ($record['is_long'] == 1): ?>
                            <span class="bonus-badge" style="background:#6366f1; color:#fff;">分析文</span>
                        <?php else: ?>
                            <span class="bonus-badge bonus-no">-</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($record['is_absent'])): ?>
                            <span class="score-badge score-poor">20</span>
                        <?php elseif ($record['total_score'] !== null): ?>
                            <span class="score-badge <?php
                                if ($record['total_score'] >= 85) echo 'score-excellent';
                                elseif ($record['total_score'] >= 75) echo 'score-good';
                                elseif ($record['total_score'] >= 60) echo 'score-fair';
                                else echo 'score-poor';
                            ?>"><?php echo round($record['total_score']/3); ?></span>
                        <?php else: ?>
                            <span class="score-badge score-none">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="no-data">目前無賽事記錄</div>
    <?php endif; ?>

</div>

<!-- 說明彈出框 -->
<div class="help-overlay" id="helpOverlay"></div>
<div class="help-popup" id="helpPopup">
    <div class="help-popup-header">
        <div class="help-popup-title" id="helpTitle"></div>
        <button class="help-popup-close" onclick="closeHelp()">×</button>
    </div>
    <div class="help-popup-body">
        <div class="help-popup-desc" id="helpDesc"></div>
    </div>
</div>

<script>
    var helpTexts = {
        'delivery': {
            title: '交稿時間',
            desc: '是否ON Time\n• 是 → 60分\n• 遲到但有完成 → 40分\n• 無法完成 → 20分\n• 全勤 → 平均後加10分'
        },
        'compliance': {
            title: '規範遵照',
            desc: '1. 是否符合文章字數規定\n   • 是 → 60分\n   • 否 → 40分\n   • 一個月完成度達95%以上 → 平均後+5分\n\n2. 是否符合文章格式規定\n   • 是 → 60分\n   • 否 → 40分\n   • 一個月完成度達95%以上 → 平均後+5分'
        },
        'professional': {
            title: '分析師專業',
            desc: '1. 是否有錯別字 → 20/10/0分\n2. 語意是否表達不清 → 20/10/0分\n3. 引用資料是否有誤 → 20/10/0分\n4. 邏輯是否互相牴觸 → 20/10/0分\n5. 用字是否過於激進、偏激或語帶髒字 → 10/5/0分\n6. 額外加分項目（審核人員審核）→ 最高+10分'
        },
        'interaction': {
            title: '互動反饋',
            desc: '此項目一週評核一次\n• 最高80分 → 表現優良\n• 60分 → 至少1次互動或有讀者反饋\n• 40分 → 無互動'
        },
        'winrate': {
            title: '自發性&勝率',
            desc: '自發性：\n分享分析師觀點解析，經子乃花、羅蘋哥、鬍子哥其一審閱過並核准發表，可增加月評分1~5分\n\n勝率（單月超過15場推薦）：\n• 勝率60% → 月評分+1\n• 勝率65% → 月評分+2\n• 勝率70% → 月評分+3\n• 勝率71%以上 → 月評分+4'
        },
        'adjustment': {
            title: '額外加扣分',
            desc: '加分：\n受訪時發揮出色推廣協會、公益場合、活動場合出色分享協會業務等，視情況+1~5分\n\n扣分：\n各種情況影響到協會風評，扣10~50分'
        }
    };

    function showHelp(type) {
        var popup = document.getElementById('helpPopup');
        var overlay = document.getElementById('helpOverlay');
        var text = helpTexts[type];
        if (text) {
            document.getElementById('helpTitle').textContent = text.title;
            document.getElementById('helpDesc').textContent = text.desc;
            popup.classList.add('show');
            overlay.classList.add('show');
        }
    }

    function closeHelp() {
        document.getElementById('helpPopup').classList.remove('show');
        document.getElementById('helpOverlay').classList.remove('show');
    }

    document.getElementById('helpOverlay').addEventListener('click', function() {
        closeHelp();
    });

    var analystId    = <?php echo $analyst['id']; ?>;
    var currentMonth = '<?php echo $currentMonth; ?>';
    var tabsContainer = document.getElementById('tabsContainer');

    window.addEventListener('DOMContentLoaded', function() {
        loadAvailableMonths();
    });

    function loadAvailableMonths() {
        var xhr = new XMLHttpRequest();
        xhr.open('GET', '<?php echo U("getAnalystAvailableMonths"); ?>?analyst_id=' + analystId, true);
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
        xhr.send();
    }

    function generateMonthTabs(months) {
        var html = '';
        months.forEach(function(m) {
            var isActive = m.value === currentMonth ? ' active' : '';
            html += '<div class="tab' + isActive + '" data-month="' + m.value + '">' + m.label + '</div>';
        });
        tabsContainer.innerHTML = html;
        tabsContainer.querySelectorAll('.tab').forEach(function(tab) {
            tab.addEventListener('click', function() {
                var selectedMonth = this.getAttribute('data-month');
                if (selectedMonth && selectedMonth !== currentMonth) {
                    window.location.href = '<?php echo U("analyststatsLiff"); ?>?id=' + analystId + '&month=' + selectedMonth;
                }
            });
        });
    }
</script>
</body>
</html>
