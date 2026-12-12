<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>出缺勤紀錄</title>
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

        .page-title {
            font-size: 22px;
            font-weight: 800;
            color: #1e3a7a;
            margin-bottom: 20px;
        }

        .table-container {
            background: #fff;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 6px 18px rgba(0,0,0,.04);
        }

        .thead {
            display: flex;
            align-items: center;
            background: #f1f5f9;
            border-bottom: 2px solid #e2e8f0;
            padding: 12px 8px;
            gap: 8px;
        }

        .thead span {
            font-size: 0.9rem;
            font-weight: 700;
            color: #475569;
            text-align: center;
        }

        .row {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 10px 8px;
            border-bottom: 1px solid #f1f5f9;
            transition: background 0.15s;
        }

        .row:last-child { border-bottom: none; }
        .row:hover { background: #f8fafc; }

        .c-action  { flex: 0 0 36px; display: flex; justify-content: center; }
        .c-game    { flex: 0 0 60px; display: flex; justify-content: center; }
        .c-analyst { flex: 0 0 140px; display: flex; justify-content: center; }
        .c-matchup { flex: 0 0 340px; font-size: 14px; font-weight: 600; color: #1f2937; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .c-status  { flex: 0 0 80px; display: flex; justify-content: center; }

        .tag {
            color: #fff;
            border-radius: 4px;
            padding: 3px 8px;
            font-size: 13px;
            font-weight: 700;
            display: inline-block;
        }
        .tag-g { background: #4A6EDB; }
        .tag-e { background: #E5533D; }

        .analyst-tag {
            display: inline-block;
            width: 120px;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 13px;
            font-weight: 700;
            text-align: center;
        }

        .status-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }
        .status-late   { background: #fef3c7; color: #92400e; }
        .status-absent { background: #fee2e2; color: #991b1b; }

        .btn-delete {
            width: 34px;
            height: 34px;
            border-radius: 6px;
            border: 1px solid #e5e7eb;
            background: #f8fafc;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all .15s ease;
            font-size: 16px;
            color: #64748b;
        }
        .btn-delete:hover { background: #fef2f2; border-color: #fecaca; color: #991b1b; }

        .empty-hint { padding: 50px; text-align: center; color: #9ca3af; font-size: 15px; }

        .pagination-bar {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 12px;
            margin: 20px 0 0;
            padding-bottom: 10px;
        }

        .pagination-info {
            display: inline-flex;
            align-items: center;
            height: 40px;
            padding: 0 14px;
            font-size: 15px;
            font-weight: 600;
            color: #445;
            background: #fff;
            border: 1px solid #e3e6ea;
            border-radius: 8px;
            white-space: nowrap;
        }

        .pagination-wrap { display: flex; align-items: center; gap: 10px; height: 40px; }
        .pagination-wrap a,
        .pagination-wrap span {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 44px;
            height: 40px;
            padding: 0 14px;
            border-radius: 8px;
            border: 1px solid #e3e6ea;
            background: #fff;
            color: #445;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
        }
        .pagination-wrap span.current { background: #2f66c9; color: #fff; border-color: #2f66c9; }

        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        .modal-overlay.show { display: flex; }
        
        .modal-box {
            background: #fff;
            border-radius: 16px;
            padding: 24px 22px 20px;
            width: 260px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.2);
            text-align: center;
            animation: popIn 0.2s ease;
        }
        @keyframes popIn {
            from { transform: scale(0.85); opacity: 0; }
            to   { transform: scale(1);    opacity: 1; }
        }
        
        .modal-icon { font-size: 48px; margin-bottom: 12px; }
        
        .modal-title {
            font-size: 17px;
            font-weight: 800;
            color: #991b1b;
            margin-bottom: 8px;
        }
        
        .modal-desc {
            font-size: 14px;
            color: #1f2937;
            margin-bottom: 24px;
            line-height: 1.6;
        }
        
        .modal-btns {
            display: flex;
            gap: 10px;
            justify-content: center;
        }
        
        .btn-cancel {
            flex: 1;
            height: 42px;
            border-radius: 8px;
            border: 1px solid #e5e7eb;
            background: #f9fafb;
            color: #374151;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s;
        }
        .btn-cancel:hover { background: #f3f4f6; }
        
        .btn-confirm {
            flex: 1;
            height: 42px;
            border-radius: 8px;
            border: none;
            background: #dc2626;
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s;
        }
        .btn-confirm:hover { background: #b91c1c; }


        @media (max-width: 640px) {
            .container { padding: 12px; }
            .thead { display: none; }
            .c-matchup { flex: 0 0 180px; }
            .c-analyst { flex: 0 0 100px; }
            .analyst-tag { width: 90px; font-size: 11px; }
            .pagination-bar { flex-direction: column; align-items: center; gap: 8px; }
        }
        
    </style>
</head>
<body>
@php
  $legacyColors = config('ppb_legacy_colors', []);
  $analysts = \App\Models\PpbAnalyst::whereIn('id', $attendance->pluck('native_id')->filter()->unique()->all())->get()->keyBy('id');
@endphp
<div class="container">
<div class="page-title"><span class="page-title-month">{{ $month }}</span> 出缺勤紀錄</div>
<div class="table-container">
  <div class="thead">
    <span class="c-action"></span>
    <span class="c-game">賽事</span>
    <span class="c-analyst">分析師</span>
    <span class="c-matchup">對戰組合</span>
    <span class="c-status">狀態</span>
  </div>
  @forelse($attendance as $row)
    @php
      $deleteTarget = $row['source'] === 'legacy'
        ? ['source' => 'legacy', 'legacy_record_id' => (string) $row['legacy_record_id']]
        : ['source' => 'v2', 'subject_type' => $row['subject_type'], 'subject_id' => (string) $row['subject_id'], 'game_id' => (string) $row['gid']];
      $game = $row['game'];
      $absent = (int)$row['attendance_status'] !== 1;
      $code = (string) $row['code'];
      $analyst = $row['native_id'] ? $analysts->get($row['native_id']) : null;
      $colors = $analyst?->scheduleColors($legacyColors[(int) $analyst->id] ?? null);
      $style = 'background:'.($colors['background']??'#e8f1ff').';color:'.($colors['color']??'#1e4fa3');
    @endphp
    <div class="row">
      <div class="c-action">
        @if($canCorrect)
          <button class="btn-delete" type="button" data-attendance-delete="{{ json_encode($deleteTarget, JSON_THROW_ON_ERROR) }}" title="刪除" aria-label="刪除此筆出缺勤紀錄">🗑️</button>
        @endif

      </div>
      <div class="c-game"><span class="tag {{ str_starts_with($code, 'G') ? 'tag-g' : 'tag-e' }}">{{ $code }}</span></div>
      <div class="c-analyst"><span class="analyst-tag"@if($style !== '') style="{{ $style }}"@endif>{{ $row['name'] }}</span></div>
      <div class="c-matchup">@if($game)@include('ppb.legacy-admin.matchup')@else-@endif</div>
      <div class="c-status"><span class="status-badge {{ $absent ? 'status-absent' : 'status-late' }}">{{ $absent ? '曠職' : '遲到' }}</span></div>
    </div>
  @empty
    <div class="empty-hint">本月無出缺勤紀錄</div>
  @endforelse
</div>
<div class="pagination-bar">
  <div class="pagination-info">共 {{ $pager->total() }} 個月 / 第 {{ $pager->currentPage() }} 頁</div>
  @php $window=(new \App\Services\Ppb\PublicPages\ThinkPageWindow)->build($pager->lastPage(),$pager->currentPage(),$pager->total()>0); @endphp
  <div class="pagination-wrap">
  @foreach(['first'=>'«','previous'=>'‹'] as $key=>$label)@if($window[$key])<a href="{{ $pager->url($window[$key]) }}">{{ $label }}</a>@endif @endforeach
  @foreach($window['numbers'] as $n)@if($n===$window['current'])<span class="current">{{ $n }}</span>@else<a href="{{ $pager->url($n) }}">{{ $n }}</a>@endif @endforeach
  @foreach(['next'=>'›','last'=>'»'] as $key=>$label)@if($window[$key])<a href="{{ $pager->url($window[$key]) }}">{{ $label }}</a>@endif @endforeach
  </div>
</div>
@if($canCorrect)
  <div class="modal-overlay" id="deleteModal" data-url="{{ route('ppb.schedule.attendance.delete') }}" data-csrf="{{ csrf_token() }}">
    <div class="modal-box"><div class="modal-icon">⚠️</div><div class="modal-title">刪除後無法復原</div><div class="modal-desc">確定要刪除此筆紀錄？</div>
    <div class="modal-btns"><button class="btn-cancel" data-cancel>取消</button><button class="btn-confirm" data-confirm>確定刪除</button></div></div>
  </div>
@endif
</div>
@if($canCorrect)<script src="{{ asset('assets/ppb/ppb-attendance.js') }}" defer></script>@endif
</body></html>
