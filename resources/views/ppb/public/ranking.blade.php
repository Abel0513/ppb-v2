<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>分析師戰績表</title>
<style>body{font-family:system-ui,sans-serif;background:#f4f6fa;color:#23334d;margin:0;padding:24px}main{max-width:1200px;margin:auto}nav{display:flex;gap:10px;flex-wrap:wrap;margin:20px 0}nav a{padding:8px;background:white;border-radius:6px;color:#234}table{border-collapse:collapse;width:100%;background:white}th,td{padding:14px;text-align:center;border-bottom:1px solid #ddd;white-space:nowrap}button{border:0;background:none;font:inherit;cursor:pointer}.rate{padding:5px 10px;border-radius:6px}.green{background:#dcfce7;color:#166534}.yellow{background:#fef3c7;color:#92400e}.red{background:#fee2e2;color:#991b1b}.banner{display:block;width:100%;height:auto}.scroll{overflow:auto}</style></head><body><main>@if(is_file(public_path('Public/ui/images/analyst_performance.jpg')))<img class="banner" src="{{ asset('Public/ui/images/analyst_performance.jpg') }}" alt="分析師戰績表">@endif<nav>
@foreach($months as $month)<a href="{{ route('ppb.public.ranking',['month'=>$month]) }}" @if($selected===$month) aria-current="page" @endif>{{ \Carbon\CarbonImmutable::parse($month.'-01')->format('Y/n').'月' }}</a>@endforeach
</nav><div class="scroll"><table id="results"><thead><tr>@foreach(['分析師','本月戰績','本月勝敗','近10場勝率','近10場勝敗','BONUS勝敗','BONUS勝率'] as $label)<th>@if($loop->first){{ $label }}@else<button type="button" data-sort="{{ $loop->index }}">{{ $label }}</button>@endif</th>@endforeach</tr></thead><tbody>
@foreach($analysts as $analyst)<tr><td data-value="{{ $analyst['name'] }}">{{ $analyst['name'] }}</td>
@foreach([['month','rate'],['month','record'],['recent','rate'],['recent','record'],['bonus','record'],['bonus','rate']] as [$group,$field])
@php($v=$analyst[$group])<td data-value="{{ $field==='rate'?$v['rate']:$v['wins'] }}" data-loss="{{ $v['losses'] }}">
@if($v['rate']===null){{ $group==='recent'?'未達10場':'未分析' }}
@elseif($field==='rate')<span class="rate {{ $v['rate']>=55?'green':($v['rate']>=45?'yellow':'red') }}">{{ $v['rate'] }}%</span>
@else{{ $v['wins'] }} - {{ $v['losses'] }}@endif</td>@endforeach</tr>@endforeach
</tbody></table></div></main><script>
const table=document.querySelector('#results'),directions=new Map([[1,'desc']]);
for(const button of table.querySelectorAll('[data-sort]'))button.addEventListener('click',()=>{const col=Number(button.dataset.sort);if(col===0)return;const direction=directions.get(col)==='desc'?'asc':'desc';directions.set(col,direction);
const rows=Array.from(table.tBodies[0].rows);rows.sort((a,b)=>{const x=a.cells[col].dataset.value,y=b.cells[col].dataset.value;if(x==='')return y===''?0:1;if(y==='')return -1;const d=Number(x)-Number(y);return direction==='asc'?d:-d});for(const row of rows)table.tBodies[0].append(row);});
</script></body></html>
