<?php
namespace App\Services\Ppb\Line;

/** Legacy WPF:644-711 prompt (owner-provided expert-recommend-gpt-prompt.txt) plus owner-requested normalization rules (pt273u, 2026-12-16). */
final class ExpertRecommendPrompt
{
    public static function make(array $gameInfo,array $normalPicks): string
    {
        $parts = explode('@', $gameInfo['matchup']);
        $home = trim(end($parts));
        $away = trim(preg_replace('/.*\s/', '', trim($parts[0])));

        $playTypeMap = array(1 => '讓分', 2 => '不讓分', 3 => '大小分', 4 => '特殊玩法');
        $marketTypeMap = array(1 => '兩路盤', 2 => '三路盤');

        $playTypeName = isset($playTypeMap[$gameInfo['play_type']]) ? $playTypeMap[$gameInfo['play_type']] : '特殊玩法';
        $marketTypeName = isset($marketTypeMap[$gameInfo['market_type']]) ? $marketTypeMap[$gameInfo['market_type']] : '';

        // 組分析師推薦列表
        $analystLines = '';
        for ($i = 0; $i < 5; $i++) {
        $pick = isset($normalPicks[$i]) ? $normalPicks[$i] : null;
        $input = $pick ? trim((string)$pick['recommend_pick']) : '';
        $analystLines .= "分析師" . ($i + 1) . "：" . ($input ?: '（無）') . "\n";
        }

        $prompt = "你是運動彩券分析助手。\n\n";
        $prompt .= "賽事：{$away} @ {$home}\n";
        $prompt .= "玩法類型：{$playTypeName}\n";
        if ($marketTypeName) $prompt .= "盤口類型：{$marketTypeName}\n";
        if ($gameInfo['play_value']) $prompt .= "讓分/大小分基準：{$gameInfo['play_value']}\n";
        $prompt .= "\n五位分析師的推薦輸入：\n{$analystLines}\n";

        $prompt .= "【推薦判斷規則】\n";
        $prompt .= "- 玩法為「大小分」：recommend 只能輸出「大分」或「小分」\n";
        $prompt .= "- 玩法為「讓分」或「不讓分」：recommend 只能輸出「主隊」或「客隊」或「和局」\n";
        $prompt .= " （{$home} 視為主隊，{$away} 視為客隊）\n";
        $prompt .= "- 玩法為「特殊玩法」或無法判斷：recommend 輸出「特殊玩法」\n";
        $prompt .= "- 推薦輸入為空：recommend 和 recommend_pick 都輸出空字串\n\n";

        $prompt .= "【推薦投注格式規則】\n";
        $prompt .= "- 同一場賽事所有分析師的 recommend_pick 格式必須一致，玩法類型為「{$playTypeName}」，不可混用其他玩法格式\n";
        $prompt .= "- 讓分數字格式必須與讓分/大小分基準完全一致，基準是「{$gameInfo['play_value']}」就輸出「{$gameInfo['play_value']}」，不可轉換格式\n";
        $prompt .= " 例如基準為「1:0」，輸出應為「推 讓分 利物浦1:0」而不是「推 讓分 利物浦-1」\n";
        $prompt .= "- 讓分的 recommend_pick 必須包含讓分數字，若推薦輸入沒有明確數字，請從讓分/大小分基準「{$gameInfo['play_value']}」補上\n";
        $prompt .= "- 大小分：格式為「推 {$gameInfo['play_value']} 大分」或「推 {$gameInfo['play_value']} 小分」\n";
        $prompt .= "- 讓分（推主隊）：格式為「推 讓分 {$home}{$gameInfo['play_value']}」\n";
        $prompt .= "- 讓分（推客隊）：正負號反轉，例如基準-3.5客隊為「推 讓分 {$away}+3.5」\n";
        $prompt .= "- 不讓分：格式為「推 不讓分 {$home}」或「推 不讓分 {$away}」或「推 不讓分 和局」\n";
        $prompt .= "- 特殊玩法：格式為「推 {$gameInfo['play_value']}」\n";
        $prompt .= "- 推薦輸入為空：recommend_pick 輸出空字串\n\n";
        $prompt .= "- 若分析師輸入包含「總分」字樣，recommend_pick 保留「總分」前綴，例如「推 總分大小 3.5 小分」\n";

        // Owner request 2026-12-16 (pt273u): normalization guidance added on top of the legacy prompt.
        $prompt .= "【輸入正規化規則（逐位分析師判斷 recommend 時必須遵守）】\n";
        $prompt .= "- 先忽略 emoji、裝飾符號、標點與多餘空白；全形數字與符號視為半形（例如「＋５.５」=「+5.5」）\n";
        $prompt .= "- 錯字、同音字、形近字要還原成正確的詞：例如「煮隊」「住隊」「豬隊」「主對」「竹隊」都是「主隊」；「克隊」「刻隊」「客對」「課隊」都是「客隊」；「大份」是「大分」，「小份」是「小分」\n";
        $prompt .= "- 主隊是「{$home}」，客隊是「{$away}」。出現主隊隊名、簡稱或暱稱視為主隊；出現客隊隊名、簡稱或暱稱視為客隊（例如 NBA 的湖人、勇士、Lakers、Warriors 等，依本場主客對應）\n";
        $prompt .= "- 「主」「主勝」「主隊勝」「主贏」「讓分主隊」視為主隊；「客」「客勝」「客隊勝」「客贏」「讓分客隊」視為客隊；不要因為出現「隊」字或隊名以外的字就改變主客判斷\n";
        $prompt .= "- 讓分：推薦文字中的數字與正負號只用來辨識方向，recommend_pick 的讓分數字一律以讓分/大小分基準為準。寫「客+1.5」「客隊受讓」表示客隊；「受讓」表示接受讓分的一方\n";
        $prompt .= "- 不讓分：「和局」「和」「平手」「平局」「打和」視為和局\n";
        $prompt .= "- 大小分：「大」「大分」「OVER」「Over」「over」「大球」視為大分；「小」「小分」「UNDER」「Under」「under」「小球」視為小分；「總分」只是大小分的另一種說法，不改變大/小判斷\n";
        $prompt .= "- 每一位分析師都要獨立判斷，只根據該位分析師自己的輸入，不要參考其他分析師\n";
        $prompt .= "- 輸入非空但完全無法判斷方向時，該位分析師的 recommend 和 recommend_pick 都輸出「特殊玩法」，不可輸出只有讓分數字而沒有隊伍的文字（例如「推 -3.5」），也不可猜測主客\n";
        $prompt .= "- recommend 只能是上述允許值之一（主隊／客隊／和局／大分／小分）或「特殊玩法」，不可留空、不可填數字或讓分線\n\n";

        $prompt .= "【合盤推薦規則】\n";
        $prompt .= "- 統計合盤時，recommend 為空的分析師不計入，只統計有值的分析師\n";
        $prompt .= "- 例如5位中有2位空白，只統計剩下3位的推薦結果\n";
        $prompt .= "- 合盤推薦的玩法類型必須和賽事玩法類型「{$playTypeName}」完全一致，不可替換成其他玩法\n";
        $prompt .= "- 唯一最多票：majority 輸出對應的完整推薦投注文字\n";
        $prompt .= "- 平票時使用不敗邏輯（僅用於判斷方向，格式仍維持原玩法格式）：\n";
        $prompt .= "  - 主隊票 + 和局票 > 客隊票 且 客隊票 + 和局票 <= 主隊票：majority 輸出主隊方向的推薦\n";
        $prompt .= "  - 客隊票 + 和局票 > 主隊票 且 主隊票 + 和局票 <= 客隊票：majority 輸出客隊方向的推薦\n";
        $prompt .= "  - 兩邊不敗都成立時：主隊直投多輸出主隊方向，客隊直投多輸出客隊方向\n";
        $prompt .= "  - 完全平手：majority 輸出「意見分歧」\n";
        $prompt .= "- 大小分：統計多數，majority 格式為「推 {$gameInfo['play_value']} 大分」或「推 {$gameInfo['play_value']} 小分」\n";
        $prompt .= "- 讓分：majority 格式為「推 讓分 {$home}{$gameInfo['play_value']}」或「推 讓分 {$away}正負號反轉」\n";
        $prompt .= "- 不讓分：majority 格式為「推 不讓分 {$home}」或「推 不讓分 {$away}」\n";
        $prompt .= "- 特殊玩法：majority 輸出「特殊玩法」\n\n";
        $prompt .= "- 讓分玩法平票且沒有和局票時：直接輸出「意見分歧」\n";
        $prompt .= "- 不敗邏輯範例：2主1和2客 → 主不敗=3>2成立，客不敗=3>2也成立，兩邊都成立且主客直投相同(2=2) → 輸出「意見分歧」\n";
        $prompt .= "- 兩邊不敗都成立且主客直投票數相同時：majority 輸出「意見分歧」\n";
        $prompt .= "- 大小分的 majority 若分析師輸入含「總分」，格式為「推 總分大小 {$gameInfo['play_value']} 大分」或「推 總分大小 {$gameInfo['play_value']} 小分」\n";
        $prompt .= "- 大小分的 majority 若分析師輸入不含「總分」，格式為「推 {$gameInfo['play_value']} 大分」或「推 {$gameInfo['play_value']} 小分」\n";
        $prompt .= "- 大小分 majority 格式必須包含數字基準，例如「推 總分大小 3.5 小分」，數字來自讓分/大小分基準「{$gameInfo['play_value']}」，不可省略\n";

        $prompt .= "【輸出格式】只輸出以下 JSON，不要任何說明：\n";
        $prompt .= '{"analyst1":{"recommend":"","recommend_pick":""},"analyst2":{"recommend":"","recommend_pick":""},"analyst3":{"recommend":"","recommend_pick":""},"analyst4":{"recommend":"","recommend_pick":""},"analyst5":{"recommend":"","recommend_pick":""},"majority":""}';
        return $prompt;
    }
}
