@props(['name', 'label', 'autocomplete' => 'current-password'])
<div x-data="passwordField">
    <label class="portal-label" for="{{ $name }}">{{ $label }}</label>
    <div class="mt-1 flex gap-2">
        <input id="{{ $name }}" name="{{ $name }}" type="password" x-bind:type="visible ? 'text' : 'password'"
               class="portal-input flex-1" autocomplete="{{ $autocomplete }}" required {{ $attributes }}>
        <button type="button" class="portal-control shrink-0" x-cloak x-on:click="toggle" x-bind:aria-pressed="visible"
                x-text="visible ? '隐藏' : '显示'" aria-controls="{{ $name }}" aria-label="{{ $label }}可见性">显示</button>
    </div>
</div>
