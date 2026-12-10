# Hand-written, minimal per-rule cases. NOT website text. Expected blocks exclude the generated header/signature.
import json
T='運彩分析解盤》NBA 12/11 丹佛金塊 @ 金州勇士 By子乃花'
P='這是一段正常的長篇分析文字，用來確保這一行超過四十五個字元所以一定會被當作內文段落，不會被誤認成標題行或其他東西。'
P2='第二段也是正常內文，同樣超過四十五個字元，內容只是為了測試規則本身而不是任何真實文章的文字，請放心。'
def c(id,rule,desc,inp,blocks,dropped=(),title=T,name='子乃花',flags=None):
    return dict(id=id,rule=rule,desc=desc,name=name,input=inp,expect=dict(title=title,blocks=blocks,dropped=list(dropped)))
B=lambda t:['BODY',t]; H=lambda t:['HEADING',t]; R=lambda t:['RECOMMEND',t]; S=lambda t:['SECTION',t]
cs=[]
# --- title
cs+= [
 c('T1','T-1','title anchored at start',T+'\n'+P,[B(P)]),
 c('T2','T-1','preface line before title is kept as body, title still found','【草稿】\n'+T+'\n'+P,[H('【草稿】'),B(P)]),
 c('T3','T-1','keyword mid-line is NOT a title','請看運彩分析解盤》以下內容\n'+P,[H('請看運彩分析解盤》以下內容'),B(P)],title='運彩分析解盤'),
 c('T4','T-2','legacy 《每日名家解盤》 title converted, line removed from body','《每日名家解盤》NBA 12/11 丹佛金塊 vs 金州勇士 By子乃花\n'+P,[B(P)],title='運彩分析解盤》NBA 12/11 丹佛金塊 vs 金州勇士 By子乃花'),
 c('T5','T-4','no title at all: generic title, first line stays in body',P+'\n'+P2,[B(P),B(P2)],title='運彩分析解盤'),
]
# --- header meta (F-3 / F-1)
cs+= [
 c('M1','M-*','335-style header lines dropped (placeholder number, full-width colon in time)',T+'\n運彩編號—-｜ 丹佛金塊@金州勇士\n賽事時間：12月11日 11：00\n文／子乃花\n\n'+P,[B(P)],['M-NUM','M-TIME','M-AUTHOR']),
 c('M2','M-*','header with real number and half-width forms',T+'\n運彩編號335| 丹佛金塊 @ 金州勇士\n賽事時間:12/11 11:00\n文/子乃花\n'+P,[B(P)],['M-NUM','M-TIME','M-AUTHOR']),
 c('M3','M-MERGED','time and author merged on one line',T+'\n賽事時間：12月11日 11:00　文／子乃花\n'+P,[B(P)],['M-MERGED']),
 c('M4','M-TIME','sentence containing 賽..時..間 is kept',T+'\n比賽進入第四節，雙方在最後的時間內仍纏鬥，這是一句沒有任何作者行的正常分析內文。\n'+P,[B('比賽進入第四節，雙方在最後的時間內仍纏鬥，這是一句沒有任何作者行的正常分析內文。'),B(P)]),
 c('M5','M-NUM','sentence containing 編號 is kept',T+'\n球衣編號23號的詹皇本季出賽表現亮眼，這是一句超過三十字的正常分析內文，不應被刪除。\n'+P,[B('球衣編號23號的詹皇本季出賽表現亮眼，這是一句超過三十字的正常分析內文，不應被刪除。'),B(P)]),
 c('M6','M-MATCHUP','sentence containing @ is kept',T+'\n官方推特 @NBA 公布傷兵名單，詹皇確定缺陣，這是一句超過三十字的正常分析內文不應被刪除。\n'+P,[B('官方推特 @NBA 公布傷兵名單，詹皇確定缺陣，這是一句超過三十字的正常分析內文不應被刪除。'),B(P)]),
 c('M7','M-AUTHOR','sentence containing 文／ is kept',T+'\n這場是文／武雙全的對決，雙方教練都很擅長調整，這是一句超過三十字的正常分析內文不應被刪除。\n'+P,[B('這場是文／武雙全的對決，雙方教練都很擅長調整，這是一句超過三十字的正常分析內文不應被刪除。'),B(P)]),
 c('M8','M-*','one-giant-line manuscript containing 賽..時..間 keeps everything',T+'\n'+('比賽的時間很短，'+P)*3,[B(('比賽的時間很短，'+P)*3)]),
 c('M9','M-*','meta-looking line AFTER the header run is body (window ends at first non-meta)',T+'\n'+P+'\n文／武雙全\n'+P2,[B(P),H('文／武雙全'),B(P2)]),
 c('M10','M-TIME','time line followed by content on same line is NOT dropped',T+'\n賽事時間：12月11日 11:00 金塊近況不佳，這句話後面還有一整句正常分析內文不能被刪掉。\n'+P,[B('賽事時間：12月11日 11:00 金塊近況不佳，這句話後面還有一整句正常分析內文不能被刪掉。'),B(P)]),
]
# --- dashes / separators (F-2)
cs+= [
 c('D1','D-1','line starting with － is body',T+'\n－勇士近10場客場2勝8負，是本季最差的客場隊伍之一，這一行是內文要保留，不是分隔線喔。\n'+P,[B('－勇士近10場客場2勝8負，是本季最差的客場隊伍之一，這一行是內文要保留，不是分隔線喔。'),B(P)]),
 c('D2','D-1','line starting with — is body',T+'\n'+P+'\n— 引述自 ESPN 記者的報導內容，金塊主力將復出，這一行是內文要保留下來不能被刪掉。\n'+P2,[B(P),B('— 引述自 ESPN 記者的報導內容，金塊主力將復出，這一行是內文要保留下來不能被刪掉。'),B(P2)]),
 c('D3','D-1','pure symbol separator lines (any dash family) are dropped, logged',T+'\n'+P+'\n──────\n'+P2,[B(P),B(P2)],['D-1']),
]
# --- signature (F-4)
sig=lambda s:c('S-'+s[:3],'S-1','signature variant: '+s,T+'\n'+P+'\n\n'+s,[B(P)],['S-1'])
for i,s in enumerate(['子乃花~中華民國運動彩券發展協會','子乃花～中華民國運動彩券發展協會','子乃花 ~ 中華民國運動彩券發展協會','子乃花 ～中華民國運動彩券發展協會','子乃花 中華民國運動彩券發展協會','子乃花　中華民國運動彩券發展協會','中華民國運動彩券發展協會','子乃花〜中華民國運動彩券發展協會']):
    d=sig(s); d['id']='S1.%d'%i; cs.append(d)
cs+= [
 c('S2','S-3','signature glued to last paragraph: paragraph kept, tail cut','' +T+'\n'+P+'\n最後一段結論：看好勇士過盤。子乃花 ~中華民國運動彩券發展協會',[B(P),B('最後一段結論：看好勇士過盤。')],['S-3']),
 c('S3','S-3','glued with full-width tilde and no space',T+'\n'+P+'\n最後一段結論：看好勇士過盤。子乃花～中華民國運動彩券發展協會',[B(P),B('最後一段結論：看好勇士過盤。')],['S-3']),
 c('S4','S-1','association name in mid-body is untouched',T+'\n'+P+'\n本文資料部分引用自中華民國運動彩券發展協會公布的數據，這一行是內文要保留下來，不能刪。\n'+P2,[B(P),B('本文資料部分引用自中華民國運動彩券發展協會公布的數據，這一行是內文要保留下來，不能刪。'),B(P2)]),
 c('S5','S-1','tilde-signature NOT in last 3 lines is body',T+'\n子乃花~中華民國運動彩券發展協會\n'+P+'\n'+P+'\n'+P2+'\n'+P,[H('子乃花~中華民國運動彩券發展協會'),B(P),B(P),B(P2),B(P)]),
 c('S6','S-1','two signature lines at the end both dropped',T+'\n'+P+'\n子乃花~中華民國運動彩券發展協會\n中華民國運動彩券發展協會',[B(P)],['S-1','S-1']),
]
# --- recommend (F-6)
cs+= [
 c('R1','R-1','mid-sentence 本場推薦 stays grey body; only real marker goes red',T+'\n本場推薦的重點在於防守端，這個段落只是一般內文而已並非最終推薦，請保持灰色。\n'+P+'\n本場推薦: 【大231.5】',[B('本場推薦的重點在於防守端，這個段落只是一般內文而已並非最終推薦，請保持灰色。'),B(P),R('本場推薦: 【大231.5】')]),
 c('R2','R-1','full-width colon marker + bracket-without-colon marker',T+'\n'+P+'\n本場推薦：【大231.5】\n'+'本場推薦【勇士+1.5】',[B(P),R('本場推薦：【大231.5】'),R('本場推薦【勇士+1.5】')]),
 c('R3','R-2','recommend block longer than 6 lines reverts to body',T+'\n'+P+'\n本場推薦:【A】\n'+'\n'.join('補充說明第%d行'%i for i in range(8)),[B(P),R('本場推薦:【A】')]+[R('補充說明第%d行'%i) for i in range(6)]+[H('補充說明第6行'),H('補充說明第7行')]),
 c('R4','R-1','marker earlier than last 12 non-blank lines is body',T+'\n本場推薦: 【早期提到】\n'+'\n'.join([P]*13),[H('本場推薦: 【早期提到】')]+[B(P)]*13),
]
# --- section / hash (F-7, F-11)
cs+= [
 c('H1','H-1','▍ at line start is a section heading',T+'\n▍ 第一節\n'+P,[S('▍ 第一節'),B(P)]),
 c('H2','H-1','▍ mid-sentence stays body',T+'\n這一段文字裡面剛好用了符號▍來分隔重點，其實它只是一般內文並不是小標題，請保持內文。\n'+P,[B('這一段文字裡面剛好用了符號▍來分隔重點，其實它只是一般內文並不是小標題，請保持內文。'),B(P)]),
]
# --- heading classification (F-10)
cs+= [
 c('B1','B-1','short heading (<=29) is a heading',T+'\n西區最老雙雄同陷掙扎\n'+P,[H('西區最老雙雄同陷掙扎'),B(P)]),
 c('B2','B-1','short full sentence ending 。 is body, not a blue heading',T+'\n勇士今天主力全員健康。\n'+P,[B('勇士今天主力全員健康。'),B(P)]),
 c('B3','B-2','30-char heading with commas and quotes followed by long paragraph is a heading',T+'\n近五戰對決4大1小，柯瑞回歸定錨「三年最低門檻」反成大分利多\n'+P,[H('近五戰對決4大1小，柯瑞回歸定錨「三年最低門檻」反成大分利多'),B(P)]),
 c('B4','B-2','45-char heading is a heading; 46-char line is body',T+'\n'+'標'*45+'\n'+P+'\n'+'標'*46+'\n'+P2,[H('標'*45),B(P),B('標'*46),B(P2)]),
 c('B5','B-2','30+ char line ending with 。 is body',T+'\n勇士近十場主場七勝三負，防守效率聯盟前五，攻守兩端都穩定。\n'+P,[B('勇士近十場主場七勝三負，防守效率聯盟前五，攻守兩端都穩定。'),B(P)]),
 c('B6','B-2','30+ char line ending with comma is body (fragment)',T+'\n近況與分組形勢會逼出不同的比賽內容，日本8比0泰國這件事不能忽視，\n'+P,[B('近況與分組形勢會逼出不同的比賽內容，日本8比0泰國這件事不能忽視，'),B(P)]),
 c('B7','B-2','30+ char no-punct line that is LAST line is body (no paragraph follows)',T+'\n'+P+'\n'+'標'*32,[B(P),B('標'*32)]),
 c('B8','B-2','English: ≤29 chars heading; long English sentence ending with period is body',T+'\nMatch Preview\n'+P+'\nSpain beat England in the final again with a late goal.\n'+P2,[H('Match Preview'),B(P),B('Spain beat England in the final again with a late goal.'),B(P2)]),
 c('B9','B-1','length counted after trimming indentation (3 ideographic spaces + 28 chars)',T+'\n　　　勇士主力全員健康傷兵名單乾淨體能狀態極佳攻守俱佳\n'+P,[H('勇士主力全員健康傷兵名單乾淨體能狀態極佳攻守俱佳'),B(P)]),
 c('B10','F-11','# hash line stays body',T+'\n#1 關鍵球員：柯瑞回歸後三分命中率從百分之三十八提升到百分之四十二，進攻效率明顯提高。\n'+P,[B('#1 關鍵球員：柯瑞回歸後三分命中率從百分之三十八提升到百分之四十二，進攻效率明顯提高。'),B(P)]),
]
# --- blank lines / gaps (F-0/F-1)
cs+= [
 c('G1','F-0','ideographic-space-only and nbsp-only lines are blank, not empty blue lines',T+'\n'+P+'\n　\n\u00a0\n'+P2,[B(P),B(P2)]),
 c('G2','F-0','CRLF input',(T+'\n\n'+P+'\n\n'+P2).replace('\n','\r\n'),[B(P),B(P2)]),
 c('G3','F-0','many blank lines produce no gap divs (checked separately: gap count = 0)',T+'\n'+P+'\n\n\n\n\n'+P2,[B(P),B(P2)]),
]
# --- tags (F-5)
cs+= [c('X1','F-5','<b>, **x**, <strong class> removed; text kept',T+'\n<b>粗體</b> **雙星粗體** <strong class="x">屬性粗體</strong> <strong>純粗體</strong> 一般文字讓這一行超過四十五個字元所以是內文。\n'+P,[B('粗體 雙星粗體 屬性粗體 純粗體 一般文字讓這一行超過四十五個字元所以是內文。'),B(P)])]
# --- escaping (E-1)
cs+= [c('E1','E-1','literal HTML and CSS are shown as text, never emitted raw',T+'\n<script>alert(1)</script> .yl-post-card { color:red } 這一行超過四十五個字元所以是內文段落，請原樣顯示。\n'+P,[B('<script>alert(1)</script> .yl-post-card { color:red } 這一行超過四十五個字元所以是內文段落，請原樣顯示。'),B(P)])]
# --- signature name with space (F-13): checked via html in runner (name pink whole)
cs+= [c('N1','F-13','analyst name with space stays whole',T+'\n'+P,[B(P)],name='Chen Yu')]
# --- 335 true original as the only end-to-end fixture
raw=open('zinaihua-335.txt',encoding='utf-8').read()
body=[l for l in raw.split('\n') if l.strip()]
exp=[H(body[4]),B(body[5]),H(body[6]),B(body[7]),H(body[8]),B(body[9]),H(body[10]),B(body[11]),R(body[12])]
cs.append(dict(id='E2E-335',rule='all',desc='子乃花 335 true original (analyst original, full-width colon, placeholder number, ~ signature, 30-char heading)',name='子乃花',input=raw,expect=dict(title=body[0],blocks=exp,dropped=['M-NUM','M-TIME','M-AUTHOR','S-1'])))
json.dump(cs,open('cases.json','w'),ensure_ascii=False,indent=0)
print(len(cs))
