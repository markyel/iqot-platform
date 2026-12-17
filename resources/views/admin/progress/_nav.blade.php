<div class="progress-nav" style="margin-bottom: var(--space-5); display: flex; gap: var(--space-2); flex-wrap: wrap;">
    <a href="{{ route('admin.emails.campaigns') }}" class="btn btn-sm {{ request()->routeIs('admin.emails.campaigns', 'admin.progress.request') ? 'btn-primary' : '' }}">Заявки</a>
    <a href="{{ route('admin.progress.api') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.api') ? 'btn-primary' : '' }}">API-заявки</a>
    <a href="{{ route('admin.progress.monitoring') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.monitoring') ? 'btn-primary' : '' }}">Мониторинг цен</a>
    <a href="{{ route('admin.progress.coverage') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.coverage') ? 'btn-primary' : '' }}">Охват поставщиков</a>
    <a href="{{ route('admin.progress.resources') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.resources') ? 'btn-primary' : '' }}">Ресурсы системы</a>
    <a href="{{ route('admin.progress.mailboxes') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.mailboxes', 'admin.progress.mailbox') ? 'btn-primary' : '' }}">Ящики</a>
    <a href="{{ route('admin.progress.mail-routes') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.mail-routes') ? 'btn-primary' : '' }}">Почтовые службы</a>
    <a href="{{ route('admin.progress.alias') }}" class="btn btn-sm {{ request()->routeIs('admin.progress.alias') ? 'btn-primary' : '' }}">Эксперимент: ящик на батч</a>
</div>

@once
@push('styles')
<style>
/* Цвета бейджей вкладок (в токенах есть только статусы заявок). */
.badge-success { background: var(--success-100); color: var(--success-700); }
.badge-error { background: var(--error-100); color: var(--error-700); }
.badge-warning { background: var(--warning-100); color: var(--warning-700); }
.badge-info { background: var(--info-100); color: var(--info-700); }
.badge-secondary { background: var(--neutral-100); color: var(--neutral-600); }
/* «Ход выполнения» на телефоне: общий стиль .table превращает строки в карточки с подписями из data-label;
   у таблиц вкладок подписей нет — оставляем обычную таблицу с прокруткой вбок. Карточки — только .table-cards. */
@media (max-width: 768px) {
  .progress-nav ~ * .table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; }
  .progress-nav ~ * .table:not(.table-cards) { display: table; min-width: 100%; }
  .progress-nav ~ * .table:not(.table-cards) thead { display: table-header-group; }
  .progress-nav ~ * .table:not(.table-cards) tbody { display: table-row-group; }
  .progress-nav ~ * .table:not(.table-cards) tr { display: table-row; border: 0; padding: 0; border-radius: 0; background: none; }
  .progress-nav ~ * .table:not(.table-cards) td { display: table-cell; padding: var(--space-2); border-bottom: 1px solid var(--neutral-100); }
  .progress-nav ~ * .table:not(.table-cards) th { padding: var(--space-2); white-space: nowrap; }
  .progress-nav ~ * .table:not(.table-cards) td::before { content: none; }
  .progress-nav ~ * .table:not(.table-cards) td { white-space: nowrap; }
  .progress-nav ~ * .table.table-kv td { white-space: normal; overflow-wrap: anywhere; }
  .progress-nav ~ * .table:not(.table-cards) td.wrap { white-space: normal; min-width: 220px; }
  .progress-nav ~ * .table.table-cards { display: block; }
  .progress-nav ~ * .table-cards td:last-child { justify-content: space-between; }
  .progress-nav ~ * .table-cards td::before { text-align: left; }
  .progress-nav ~ * .table-cards td:last-child::before { display: block; }
  .progress-nav ~ * .table-cards td > .cell { text-align: right; min-width: 0; overflow-wrap: anywhere; }
}
</style>
@endpush
@endonce
