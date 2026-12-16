@php
    // Owner sidebar-spec: keep existing permissions, change navigation only.
    $ppbUser = auth('ppb')->user();
    $ppbCanSchedules = $ppbUser?->hasPpbPermission('schedules.view');
    $ppbCanEvaluate = $ppbUser?->hasPpbPermission('evaluations.view');
    // Only a real active owner role may see System Settings; permissions alone are insufficient.
    $ppbIsOwner = $ppbUser && $ppbUser->is_active
        && $ppbUser->roles()->where('ppb_roles.code', 'owner')->exists();
    $ppbHome = route('ppb.games.index');
    // Same LIFF source as the seventh /help button; no legacy URL fallback.
    $ppbWorkbenchId = app(\App\Services\Ppb\Line\LinePolicy::class)->liffId('analyst');
@endphp
<aside class="admin-sidebar" id="adminSidebar" aria-label="後台主選單">
  <div class="admin-sidebar-brand">
    <a class="admin-sidebar-brand-link" href="{{ $ppbHome }}">
      <img class="admin-sidebar-brand-logo" src="{{ asset('assets/ppb/robot.webp') }}" alt="皮皮寶機器人" width="44" height="44">
      <div class="admin-sidebar-brand-text">
        <div class="admin-sidebar-brand-name-row"><p class="admin-sidebar-brand-title">皮皮寶管理後台</p></div>
      </div>
    </a>
    <button class="admin-sidebar-collapse-button" id="adminSidebarCollapseButton" type="button" aria-label="隱藏側欄">‹</button>
  </div>
  <nav class="admin-sidebar-menu" aria-label="主選單">
    <p class="admin-sidebar-label">MAIN</p>
    @if($ppbCanSchedules)
    {{-- Legacy ADM::shift (authenticated management); V2 ppb.games.index, not the public overview. --}}
    <a class="admin-menu-item {{ request()->routeIs('ppb.games.*', 'ppb.dashboard') ? 'active' : '' }}" href="{{ $ppbHome }}">
      <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M9 3v5M15 3v5M8 15h3M14 15h3"/></svg></span><span>首頁</span>
    </a>
    <div class="admin-menu-group" data-admin-menu-group="operations">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M9 3v5M15 3v5M8 15h3M14 15h3"/></svg></span><span>排班管理</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.overview') ? 'active' : '' }}" href="{{ route('ppb.schedule.overview') }}">賽事排班總覽</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.articles') ? 'active' : '' }}" href="{{ route('ppb.schedule.articles') }}">分析文排班總覽</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.videos*') ? 'active' : '' }}" href="{{ route('ppb.schedule.videos') }}">影音排班</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.attendance*') ? 'active' : '' }}" href="{{ route('ppb.schedule.attendance') }}">出缺勤紀錄表</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.analyst-list*', 'ppb.analysts.*') ? 'active' : '' }}" href="{{ route('ppb.analyst-list') }}">分析師列表</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.performance*') ? 'active' : '' }}" href="{{ route('ppb.performance') }}">戰績排行榜</a>
      </div>
    </div>
    <div class="admin-menu-group" data-admin-menu-group="analyst-pages">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 4v16h16M8 16v-4m5 4V8m5 8V5"/></svg></span><span>分析師頁面</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.public.rotation') ? 'active' : '' }}" href="{{ route('ppb.public.rotation') }}">分析師輪值表</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.performance*') ? 'active' : '' }}" href="{{ route('ppb.performance') }}">戰績排行榜</a>
      </div>
    </div>
    @endif
    @if($ppbCanEvaluate)
    <div class="admin-menu-group" data-admin-menu-group="rating">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 7h6m-6 5h6m-6 5h4"/></svg></span><span>薪資評級</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.index*') ? 'active' : '' }}" href="{{ route('ppb.rating.index') }}">薪資/評級異動</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.salary*') ? 'active' : '' }}" href="{{ route('ppb.rating.salary') }}">分析師薪資</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.change*') ? 'active' : '' }}" href="{{ route('ppb.rating.change') }}">分析師評級異動</a>
      </div>
    </div>
    @endif
    {{-- Owner 2026-12-16: 稿件管理 needs schedules.manage (its route), 分析師管理 needs schedules.view. --}}
    @if($ppbUser?->hasPpbPermission('schedules.manage'))
    <a class="admin-menu-item {{ request()->routeIs('ppb.manuscripts.*') ? 'active' : '' }}" href="{{ route('ppb.manuscripts.index') }}">
      <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 12h6M9 16h6"/></svg></span><span>稿件管理</span>
    </a>
    @endif
    @if($ppbCanSchedules)
    <a class="admin-menu-item {{ request()->routeIs('ppb.analysts.*') ? 'active' : '' }}" href="{{ route('ppb.analysts.index') }}">
      <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-2a5 5 0 0 1 5-5h2a5 5 0 0 1 5 5v2"/><path d="M16 5a3 3 0 0 1 0 6M21 20v-2a5 5 0 0 0-3-4.6"/></svg></span><span>分析師管理</span>
    </a>
    @endif
    @if($ppbCanSchedules && $ppbWorkbenchId !== '')
    <a class="admin-menu-item" href="{{ 'https://liff.line.me/'.rawurlencode($ppbWorkbenchId) }}" target="_blank" rel="noopener noreferrer">
      <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3"/><path d="M5 20v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2"/></svg></span><span>分析師工作台</span>
    </a>
    @endif
    {{-- PPB_UI3_20261104 | Owner-only menu; AccountController/RoleController also enforce owner server-side. --}}
    @if($ppbIsOwner)
    <div class="admin-menu-group" data-admin-menu-group="system">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/></svg></span><span>系統設定</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.accounts.*') ? 'active' : '' }}" href="{{ route('ppb.accounts.index') }}">帳號管理</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.roles.*') ? 'active' : '' }}" href="{{ route('ppb.roles.index') }}">角色與權限</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.line-analysts.*') ? 'active' : '' }}" href="{{ route('ppb.line-analysts.index') }}">分析師 LINE 管理</a>
      </div>
    </div>
    @endif
  </nav>
</aside>
<button class="admin-sidebar-reopen-button" id="adminSidebarReopenButton" type="button" aria-label="顯示側欄">☰</button>
<div class="admin-sidebar-overlay" id="adminSidebarOverlay"></div>
