@extends('portal.layout', ['title' => '公告'])

@section('content')
    <header class="portal-page-heading">
        <div>
            <p class="portal-kicker">ACCOUNT / NOTICE</p>
            <h1 class="portal-title">公告</h1>
            <p class="portal-muted mt-2 text-sm">查看面板已发布的通知。</p>
        </div>
    </header>
    <x-portal.feedback />
    @forelse ($notices['items'] as $notice)
        <article class="portal-card grid gap-3">
            <header>
                <h2 class="break-all text-lg font-semibold">{{ $notice['title'] }}</h2>
                <p class="portal-muted mt-1 text-sm">{{ App\Support\PortalDisplay::timestamp($notice['created_at']) }}</p>
            </header>
            @if ($notice['image'])
                <img class="max-h-80 max-w-full rounded-md object-contain object-left" src="{{ $notice['image'] }}"
                     alt="公告附图" loading="lazy" referrerpolicy="no-referrer">
            @endif
            <p class="break-words whitespace-pre-wrap">{{ $notice['content'] }}</p>
        </article>
    @empty
        <p class="portal-card portal-muted">暂无已发布的公告。</p>
    @endforelse
    <x-portal.pagination section="notices" :page="$notices['page']" :more="$notices['has_more']" key-name="current" />
@endsection
