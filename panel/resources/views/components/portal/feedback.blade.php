@if (session('status'))
    <p class="portal-feedback" role="status">{{ session('status') }}</p>
@endif
@if ($errors->any())
    <ul class="portal-feedback portal-feedback-error" role="alert">
        @foreach ($errors->all() as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
