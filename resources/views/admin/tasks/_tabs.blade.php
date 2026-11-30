@php
    $tabs = [
        ['route' => 'admin.tasks.index', 'label' => 'All'],
        ['route' => 'admin.tasks.running', 'label' => 'Running'],
        ['route' => 'admin.tasks.pending', 'label' => 'Pending'],
        ['route' => 'admin.tasks.failed', 'label' => 'Failed'],
        ['route' => 'admin.tasks.escalated', 'label' => 'Escalated'],
    ];
@endphp
<ul class="nav nav-tabs mb-3" role="tablist">
    @foreach ($tabs as $tab)
        <li class="nav-item">
            <a class="nav-link @if(request()->routeIs($tab['route'])) active @endif" href="{{ route($tab['route']) }}">{{ $tab['label'] }}</a>
        </li>
    @endforeach
</ul>
<script>
(() => {
    const key = 'gk-admin-tasks-tab';
    const active = document.querySelector('.nav-tabs .nav-link.active');
    if (active) localStorage.setItem(key, active.getAttribute('href') || '');
})();
</script>
