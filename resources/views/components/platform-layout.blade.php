@props(['title' => null])
@php
    $branding = app(\App\Support\BrandIdentity::class);
    $brandName = $branding->platformName();
    $currentLocale = app()->getLocale();
    $direction = config('app.supported_locales.'.$currentLocale.'.direction', 'ltr');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $currentLocale) }}" dir="{{ $direction }}">
<head>
    @include('partials.head', [
        'title' => $title ?: $brandName,
        'metaDescription' => __('platform.login.description'),
        'metaImage' => $branding->platformLogoUrl(),
        'metaImageAlt' => $brandName,
        'faviconUrl' => $branding->platformIconUrl(),
        'themeColor' => '#0b3b31',
    ])
    @vite('resources/css/platform-workspace.css')
    @if(request()->routeIs('platform.dashboard', 'platform.tenants.index'))
        @vite('resources/css/platform-dashboard.css')
    @endif
    @if(request()->routeIs('platform.plans.*', 'platform.tenants.*', 'platform.settings.*', 'platform.subscription-settings.*', 'platform.support.*', 'platform.enquiries.*', 'platform.billing.*', 'platform.vouchers.*', 'platform.backups.*', 'platform.storage.*', 'platform.metrics', 'platform.access.*', 'platform.landing.*', 'platform.report-library.*'))
        @vite('resources/css/platform-management.css')
    @endif
    @fluxAppearance
</head>
<body class="app-body platform-body platform-console">
<div class="app-shell flex min-h-screen">
    <flux:sidebar sticky stashable class="app-sidebar-shell border-e">
        <flux:sidebar.toggle class="lg:hidden" icon="x-mark"/>
        <x-platform-navigation />
    </flux:sidebar>
    <main class="app-main flex-1">
        <div class="platform-console-bar">
            <div class="platform-console-mobile-brand">
                <x-platform-brand variant="icon" class="size-9 shrink-0 rounded-lg object-cover" />
                <span><strong>{{ $brandName }}</strong><small>{{ __('platform.brand.administration') }}</small></span>
            </div>
            <flux:sidebar.toggle icon="bars-2" class="platform-console-menu rounded-lg border lg:hidden"/>
            <nav class="platform-workspace-breadcrumbs" aria-label="{{ __('platform-workspace.breadcrumbs') }}">
                @if($title && ! request()->routeIs('platform.dashboard') && auth('platform')->user()->hasPlatformPermission('view.dashboard'))
                    <a href="{{ route('platform.dashboard') }}">{{ __('platform-workspace.destinations.overview') }}</a>
                @else
                    <span>{{ $brandName }}</span>
                @endif
                @if($title)
                    <span aria-hidden="true">/</span>
                    @if(request()->routeIs('platform.support.settings.*', 'platform.subscription-settings.*'))
                        <a href="{{ route('platform.settings.index') }}">{{ __('platform-workspace.destinations.settings') }}</a><span aria-hidden="true">/</span>
                    @endif
                    <span aria-current="page">{{ $title }}</span>
                @endif
            </nav>
        </div>
        <div class="app-main-inner platform-console-sheet space-y-6">
        @if ($errors->any())<div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900" role="alert"><p class="font-semibold">{{ __('platform.ui.validation_heading') }}</p><ul class="mt-2 list-disc space-y-1 ps-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @if (session('status'))<div class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-900" role="status">{{ session('status') }}</div>@endif
        {{ $slot }}
    </div></main>
</div>
@fluxScripts
</body>
</html>
