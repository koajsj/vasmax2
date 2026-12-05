@props(['section', 'page', 'more', 'keyName' => 'page', 'query' => []])
@if ($page > 1 || $more)
    <nav class="flex flex-wrap items-center gap-3" aria-label="分页">
        @if ($page > 1)
            <a class="portal-control" href="{{ route('portal.account', $query + ['section' => $section, $keyName => $page - 1], false) }}">上一页</a>
        @endif
        <span class="portal-muted text-sm">第 {{ $page }} 页</span>
        @if ($more)
            <a class="portal-control" href="{{ route('portal.account', $query + ['section' => $section, $keyName => $page + 1], false) }}">下一页</a>
        @endif
    </nav>
@endif
