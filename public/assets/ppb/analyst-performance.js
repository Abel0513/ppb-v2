
        // 分析師詳細頁面 URL
        var isLogin = document.body.dataset.statsLinks === '1';
        
        // 當前排序狀態
        var currentSort = {
            column: 'month_rate',
            direction: 'desc'
        };

        var tableBody = document.getElementById('tableBody');
        var tabsContainer = document.getElementById('tabsContainer');
        var currentMonth = ''; // 當前選中的月份

        // 從後端取得可用月份並生成標籤
        function loadAvailableMonths() {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', document.body.dataset.monthsUrl, true);
            xhr.onload = function() {
                if (xhr.status === 200) {
                    var res = JSON.parse(xhr.responseText);
                    if (res.code === 1 && res.data.length > 0) {
                        generateMonthTabs(res.data);
                        // 載入第一個月份的資料
                        currentMonth = res.data[0].value;
                        loadMonthData(currentMonth);
                    } else {
                        tabsContainer.innerHTML = '<div class="tab active">無資料</div>';
                        tableBody.innerHTML = '<tr><td colspan="6" class="loading">無可用月份資料</td></tr>';
                    }
                }
            };
            xhr.onerror = function() {
                tabsContainer.innerHTML = '<div class="tab active">載入失敗</div>';
                tableBody.innerHTML = '<tr><td colspan="6" class="loading">載入月份失敗</td></tr>';
            };
            xhr.send();
        }

        // 生成月份標籤 (根據後端返回的資料)
        function generateMonthTabs(months) {
            // 渲染標籤
            var html = '';
            months.forEach(function(m, index) {
                html += '<div class="tab' + (index === 0 ? ' active' : '') + '" data-month="' + m.value + '">' + m.label + '</div>';
            });
            tabsContainer.innerHTML = html;
            
            // 綁定點擊事件
            bindTabEvents();
        }

        // 綁定月份標籤點擊事件
        function bindTabEvents() {
            var tabs = document.querySelectorAll('.tab');
            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    // 移除所有 active
                    tabs.forEach(function(t) {
                        t.classList.remove('active');
                    });
                    
                    // 設定當前 active
                    this.classList.add('active');
                    
                    // 取得選擇的月份
                    currentMonth = this.getAttribute('data-month');
                    
                    // 載入該月份資料
                    loadMonthData(currentMonth);
                });
            });
        }

        // 載入月份資料
        function loadMonthData(month) {
            // 顯示載入中
            tableBody.innerHTML = '<tr><td colspan="7" class="loading">載入中...</td></tr>';
            
            var xhr = new XMLHttpRequest();
            xhr.open('GET', document.body.dataset.analystsUrl + '?month=' + month, true);
            xhr.onload = function() {
                if (xhr.status === 200) {
                    var res = JSON.parse(xhr.responseText);
                    if (res.code === 1) {
                        renderTable(res.data);
                        // 重新應用當前排序
                        sortTable(currentSort.column, currentSort.direction);
                    } else {
                        tableBody.innerHTML = '<tr><td colspan="6" class="loading">載入失敗：' + res.msg + '</td></tr>';
                    }
                } else {
                    tableBody.innerHTML = '<tr><td colspan="6" class="loading">載入失敗，請稍後再試</td></tr>';
                }
            };
            xhr.onerror = function() {
                tableBody.innerHTML = '<tr><td colspan="6" class="loading">載入失敗，請稍後再試</td></tr>';
            };
            xhr.send();
        }

        // 渲染表格
        function renderTable(data) {
            if (!data || data.length === 0) {
                tableBody.innerHTML = '<tr><td colspan="6" class="loading">本月無資料</td></tr>';
                return;
            }
            
            var html = '';
            data.forEach(function(analyst) {
                // 準備 data 屬性
                var monthRate = analyst.month_rate !== null ? analyst.month_rate : -1;
                var recent10Rate = analyst.recent10_rate !== null ? analyst.recent10_rate : -1;
                var bonusRate = analyst.bonus_rate !== null ? analyst.bonus_rate : -1;
                
                html += '<tr ';
                html += 'data-month-rate="' + monthRate + '" ';
                html += 'data-month-win="' + (analyst.month_win || 0) + '" ';
                html += 'data-month-lose="' + (analyst.month_lose || 0) + '" ';
                html += 'data-recent10-rate="' + recent10Rate + '" ';
                html += 'data-recent10-win="' + (analyst.recent10_win || -1) + '" ';
                html += 'data-recent10-lose="' + (analyst.recent10_lose || -1) + '" ';
                html += 'data-bonus-rate="' + bonusRate + '" ';
                html += 'data-bonus-win="' + (analyst.bonus_win || -1) + '" ';
                html += 'data-bonus-lose="' + (analyst.bonus_lose || -1) + '">';
                
                // 分析師名稱（可點擊）
                html += '<td class="analyst-name">';
                                if (isLogin && analyst.stats_url) {
                    var link = document.createElement('a'); link.href = analyst.stats_url;
                    link.textContent = analyst.name; html += link.outerHTML;
                } else html += escapeAnalystName(analyst.name);
                                html += '</td>';
                
                // 本月戰績
                if (analyst.month_rate !== null) {
                    html += '<td><span class="rate-badge ' + getRateClass(analyst.month_rate) + '">' + analyst.month_rate + '%</span></td>';
                } else {
                    html += '<td><span class="no-data">未分析</span></td>';
                }
                
                // 本月勝敗
                if (analyst.month_win !== null && analyst.month_lose !== null) {
                    html += '<td class="record"><span class="win">' + analyst.month_win + '</span> - <span class="lose">' + analyst.month_lose + '</span></td>';
                } else {
                    html += '<td><span class="no-data">未分析</span></td>';
                }
                
                // 近10場勝率
                if (analyst.recent10_rate !== null) {
                    html += '<td><span class="rate-badge ' + getRateClass(analyst.recent10_rate) + '">' + analyst.recent10_rate + '%</span></td>';
                } else {
                    html += '<td><span class="no-data">未達10場</span></td>';
                }
                
                // 近10場勝敗
                if (analyst.recent10_win !== null && analyst.recent10_lose !== null) {
                    html += '<td class="record"><span class="win">' + analyst.recent10_win + '</span> - <span class="lose">' + analyst.recent10_lose + '</span></td>';
                } else {
                    html += '<td><span class="no-data">未達10場</span></td>';
                }
                
                // BONUS勝敗
                if (analyst.bonus_win !== null && analyst.bonus_lose !== null) {
                    html += '<td class="record"><span class="win">' + analyst.bonus_win + '</span> - <span class="lose">' + analyst.bonus_lose + '</span></td>';
                } else {
                    html += '<td><span class="no-data">未分析</span></td>';
                }
                
                // BONUS勝率
                if (analyst.bonus_rate !== null) {
                    html += '<td><span class="rate-badge ' + getRateClass(analyst.bonus_rate) + '">' + analyst.bonus_rate + '%</span></td>';
                } else {
                    html += '<td><span class="no-data">未分析</span></td>';
                }
                
                html += '</tr>';
            });
            
            tableBody.innerHTML = html;
        }

        // 取得勝率樣式
        function getRateClass(rate) {
            if (rate >= 55) return 'rate-high';
            if (rate >= 45) return 'rate-mid';
            return 'rate-low';
        }

        // ===== 排序功能 =====
        var table = document.getElementById('analystTable');
        var headers = table.querySelectorAll('thead th[data-sort]');

        headers.forEach(function(header) {
            header.addEventListener('click', function() {
                var sortKey = this.getAttribute('data-sort');
                var direction = 'desc';
                
                // 如果點擊同一欄，切換排序方向
                if (currentSort.column === sortKey) {
                    direction = currentSort.direction === 'desc' ? 'asc' : 'desc';
                }
                
                currentSort = {
                    column: sortKey,
                    direction: direction
                };
                
                sortTable(sortKey, direction);
            });
        });

        function sortTable(sortKey, direction) {
            var rows = Array.from(tableBody.querySelectorAll('tr'));
            
            // 如果沒有資料行，直接返回
            if (rows.length === 0 || rows[0].cells.length === 1) {
                return;
            }
            
            rows.sort(function(a, b) {
                var aVal, bVal;
                
                if (sortKey === 'month_rate') {
                    aVal = parseFloat(a.getAttribute('data-month-rate'));
                    bVal = parseFloat(b.getAttribute('data-month-rate'));
                    if (aVal === -1) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (bVal === -1) bVal = direction === 'desc' ? -Infinity : Infinity;
                }  else if (sortKey === 'month_record') {
                    aVal = parseInt(a.getAttribute('data-month-win'));
                    bVal = parseInt(b.getAttribute('data-month-win'));
                    if (isNaN(aVal) || (aVal === 0 && parseInt(a.getAttribute('data-month-lose')) === 0)) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (isNaN(bVal) || (bVal === 0 && parseInt(b.getAttribute('data-month-lose')) === 0)) bVal = direction === 'desc' ? -Infinity : Infinity;
                } else if (sortKey === 'recent10_rate') {
                    aVal = parseFloat(a.getAttribute('data-recent10-rate'));
                    bVal = parseFloat(b.getAttribute('data-recent10-rate'));
                    // -1 表示無資料，放到最後
                    if (aVal === -1) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (bVal === -1) bVal = direction === 'desc' ? -Infinity : Infinity;
                } else if (sortKey === 'recent10_record') {
                    aVal = parseInt(a.getAttribute('data-recent10-win'));
                    bVal = parseInt(b.getAttribute('data-recent10-win'));
                    if (aVal === -1) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (bVal === -1) bVal = direction === 'desc' ? -Infinity : Infinity;
                } else if (sortKey === 'bonus_rate') {
                    aVal = parseFloat(a.getAttribute('data-bonus-rate'));
                    bVal = parseFloat(b.getAttribute('data-bonus-rate'));
                    if (aVal === -1) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (bVal === -1) bVal = direction === 'desc' ? -Infinity : Infinity;
                } else if (sortKey === 'bonus_record') {
                    aVal = parseInt(a.getAttribute('data-bonus-win'));
                    bVal = parseInt(b.getAttribute('data-bonus-win'));
                    if (aVal === -1) aVal = direction === 'desc' ? -Infinity : Infinity;
                    if (bVal === -1) bVal = direction === 'desc' ? -Infinity : Infinity;
                }
                
                if (direction === 'desc') {
                    return bVal - aVal;
                } else {
                    return aVal - bVal;
                }
            });
            
            // 重新插入排序後的行
            rows.forEach(function(row) {
                tableBody.appendChild(row);
            });
            
            // 更新表頭排序指示器
            updateSortIndicators(sortKey, direction);
        }

        function updateSortIndicators(sortKey, direction) {
            // 移除所有排序類別
            headers.forEach(function(header) {
                header.classList.remove('sort-asc', 'sort-desc');
            });
            
            // 添加當前排序類別
            var currentHeader = table.querySelector('thead th[data-sort="' + sortKey + '"]');
            if (currentHeader) {
                currentHeader.classList.add('sort-' + direction);
            }
        }

        // 頁面載入時初始化
        window.addEventListener('DOMContentLoaded', function() {
            // 從後端取得可用月份並載入資料
            loadAvailableMonths();
        });
    
// V2 keeps names as text: identical visible names, never executable analyst HTML.
function escapeAnalystName(name) {
    var node = document.createElement('span');
    node.textContent = name;
    return node.innerHTML;
}
