<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ __('erp.brand_name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-standalone-body">
<a class="skip-link" href="#main-content">{{ __('erp.skip_to_content') }}</a>
<div class="auth-standalone-shell">
    <header class="auth-standalone-header">
        <a class="auth-standalone-brand" href="{{ \Illuminate\Support\Facades\Route::has('erp.login') ? route('erp.login') : '/' }}">
            <span class="brand-mark" aria-hidden="true">G<span>↗</span></span>
            <span>{{ __('erp.brand_name') }}<small>{{ __('erp.brand_tagline') }}</small></span>
        </a>
        <div class="lang-switcher" role="group" aria-label="{{ __('erp.lang_label') }}">
            <a href="{{ route('erp.locale.switch', ['locale' => 'en']) }}" @class(['lang-pill', 'is-active' => app()->getLocale() === 'en'])>{{ __('erp.lang_en') }}</a>
            <a href="{{ route('erp.locale.switch', ['locale' => 'bn']) }}" @class(['lang-pill', 'is-active' => app()->getLocale() === 'bn'])>{{ __('erp.lang_bn') }}</a>
        </div>
    </header>
    <main id="main-content" class="auth-standalone-main" tabindex="-1">
        @yield('workspace-notice')
        @yield('content')
    </main>
    <footer class="auth-standalone-footer">
        <span>{{ __('erp.brand_name') }}</span>
        <span>@yield('workspace-footer', __('erp.sign_in_footer'))</span>
    </footer>
</div>
</body>
</html>
