@php
    // PPB_UI3_20261104 | Actual authenticated V2 navigation (no public preview paths).
    $ppbUser = auth('ppb')->user();
    $ppbCanSchedules = $ppbUser?->hasPpbPermission('schedules.view');
    $ppbCanEvaluate = $ppbUser?->hasPpbPermission('evaluations.view');
    // Only a real active owner role may see System Settings; permissions alone are insufficient.
    $ppbIsOwner = $ppbUser && $ppbUser->is_active
        && $ppbUser->roles()->where('ppb_roles.code', 'owner')->exists();
    $ppbHome = route('ppb.games.index');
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
    <div class="admin-menu-group" data-admin-menu-group="operations">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M9 3v5M15 3v5M8 15h3M14 15h3"/></svg></span><span>作業管理</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.games.index', 'ppb.games.show', 'ppb.games.create', 'ppb.games.edit', 'ppb.dashboard') ? 'active' : '' }}" href="{{ route('ppb.games.index') }}">排班管理</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.games.readonly') ? 'active' : '' }}" href="{{ route('ppb.games.readonly') }}">賽事排班（唯讀）</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.overview') ? 'active' : '' }}" href="{{ route('ppb.schedule.overview') }}">排班總覽</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.articles') ? 'active' : '' }}" href="{{ route('ppb.schedule.articles') }}">分析文排班</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.videos') ? 'active' : '' }}" href="{{ route('ppb.schedule.videos') }}">影音排班</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.schedule.attendance') ? 'active' : '' }}" href="{{ route('ppb.schedule.attendance') }}">出缺勤紀錄表</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.analyst-list', 'ppb.analysts.*') ? 'active' : '' }}" href="{{ route('ppb.analyst-list') }}">分析師列表</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.performance') ? 'active' : '' }}" href="{{ route('ppb.performance') }}">戰績排行榜</a>
      </div>
    </div>
    <div class="admin-menu-group" data-admin-menu-group="reports">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 4v16h16M8 16v-4m5 4V8m5 8V5"/></svg></span><span>報表</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.performance') ? 'active' : '' }}" href="{{ route('ppb.performance') }}">戰績排行榜</a>
      </div>
    </div>
    @endif
    @if($ppbCanEvaluate)
    <a class="admin-menu-item {{ request()->routeIs('ppb.evaluations.*') ? 'active' : '' }}" href="{{ route('ppb.evaluations.index') }}">
      <span class="admin-menu-icon" aria-hidden="true">▤</span><span>月評鑑與薪酬</span>
    </a>
    <div class="admin-menu-group" data-admin-menu-group="rating">
      <button class="admin-menu-group-title" type="button" data-admin-menu-group-toggle="1" aria-expanded="true">
        <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 7h6m-6 5h6m-6 5h4"/></svg></span><span>薪資與評級</span><span class="admin-menu-group-arrow">›</span>
      </button>
      <div class="admin-submenu">
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.index') ? 'active' : '' }}" href="{{ route('ppb.rating.index') }}">薪資／評級異動</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.salary') ? 'active' : '' }}" href="{{ route('ppb.rating.salary') }}">分析師薪資</a>
        <a class="admin-submenu-item {{ request()->routeIs('ppb.rating.change') ? 'active' : '' }}" href="{{ route('ppb.rating.change') }}">分析師評級異動</a>
      </div>
    </div>
    @endif
    {{-- PPB EVALPREVIEW | Owner-only GET preview, not the unpublished assessment writer. --}}
    @if($ppbIsOwner && $ppbUser->hasPpbPermission('accounts.manage'))
    <a class="admin-menu-item {{ request()->routeIs('ppb.evalpreview.*') ? 'active' : '' }}" href="{{ route('ppb.evalpreview.index') }}">
      <span class="admin-menu-icon" aria-hidden="true">▤</span><span>月評鑑預覽（唯讀）</span>
    </a>
    @endif
    @if($ppbCanSchedules)
    <a class="admin-menu-item {{ request()->routeIs('ppb.csda.users') ? 'active' : '' }}" href="{{ route('ppb.csda.users') }}">
      <span class="admin-menu-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3"/><path d="M5 20v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2"/></svg></span><span>CSDA 用戶（唯讀）</span>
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
      </div>
    </div>
    @endif
  </nav>
</aside>
<button class="admin-sidebar-reopen-button" id="adminSidebarReopenButton" type="button" aria-label="顯示側欄">☰</button>
<div class="admin-sidebar-overlay" id="adminSidebarOverlay"></div>
