@props(['title', 'device' => '', 'format' => '', 'protocol' => '', 'node' => null])
<form class="flex flex-wrap gap-2" method="POST" action="{{ route('portal.subscription.link', [], false) }}" data-title="{{ $title }}" x-on:submit.prevent="reveal" x-cloak>
    @csrf
    @if ($device)<input type="hidden" name="device" value="{{ $device }}">@endif
    @if ($format)<input type="hidden" name="format" value="{{ $format }}">@endif
    @if ($protocol)<input type="hidden" name="protocol" value="{{ $protocol }}">@endif
    @if ($node)<input type="hidden" name="node_id" value="{{ $node }}">@endif
    <button type="submit" class="portal-control" value="view" x-bind:aria-disabled="busy">查看链接</button>
    <button type="submit" class="portal-control" value="copy" x-bind:aria-disabled="busy">复制链接</button>
    <button type="submit" class="portal-control" value="qr" x-bind:aria-disabled="busy">二维码</button>
    <button type="submit" class="portal-control" value="download" x-bind:aria-disabled="busy">下载 PNG</button>
    <output class="portal-action-status portal-muted basis-full text-sm" role="status"></output>
</form>
