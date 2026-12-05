@extends('portal.layout', ['title' => '请求过于频繁'])

@section('content')
    <section class="portal-card grid gap-3">
        <h1 class="portal-title">请求过于频繁</h1>
        <p class="portal-muted">请等待 {{ $seconds }} 秒后重试。</p>
        <a class="portal-control w-fit" href="{{ route('portal.account', [], false) }}">返回用户中心</a>
    </section>
@endsection
