@props(['route', 'symbol', 'activePattern' => null])
<a href="{{ route($route) }}" @class(['nav-link', 'is-active' => request()->routeIs($activePattern ?? $route)]) @if(request()->routeIs($route)) aria-current="page" @endif>
    <span class="nav-symbol" aria-hidden="true">{{ $symbol }}</span><span>{{ $slot }}</span><span class="nav-arrow" aria-hidden="true">›</span>
</a>
