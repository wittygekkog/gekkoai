{{-- Agent detail sub-navigation. Persist active section via route match. --}}
@php
    $agentNav = [
        ['route' => 'admin.agents.show', 'label' => 'Overview', 'param' => $agent],
        ['route' => 'admin.agents.edit', 'label' => 'Edit', 'param' => $agent],
        ['route' => 'admin.agents.configuration', 'label' => 'Configuration', 'param' => $agent],
        ['route' => 'admin.agents.permissions', 'label' => 'Permissions', 'param' => $agent],
        ['route' => 'admin.agents.tools', 'label' => 'Tools', 'param' => $agent],
        ['route' => 'admin.agents.knowledge', 'label' => 'Knowledge', 'param' => $agent],
        ['route' => 'admin.agents.schedules', 'label' => 'Schedules', 'param' => $agent],
        ['route' => 'admin.agents.tasks', 'label' => 'Tasks', 'param' => $agent],
        ['route' => 'admin.agents.conversations', 'label' => 'Conversations', 'param' => $agent],
        ['route' => 'admin.agents.performance', 'label' => 'Performance', 'param' => $agent],
        ['route' => 'admin.agents.logs', 'label' => 'Logs', 'param' => $agent],
        ['route' => 'admin.agents.test', 'label' => 'Test', 'param' => $agent],
    ];
@endphp
<ul class="nav nav-tabs mb-3 flex-nowrap overflow-auto" role="tablist">
    @foreach ($agentNav as $item)
        <li class="nav-item">
            <a class="nav-link @if(request()->routeIs($item['route'])) active @endif"
               href="{{ route($item['route'], $item['param']) }}">{{ $item['label'] }}</a>
        </li>
    @endforeach
</ul>
