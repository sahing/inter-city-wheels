<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Notifications | {{ config('app.name', 'Intercity Wheels') }}</title>
    <meta name="description" content="Review and manage your Intercity Wheels notifications.">
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('css/styles.css') }}?v={{ @filemtime(public_path('css/styles.css')) ?: 1 }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,400,0,0">
</head>
<body class="notifications-standalone">
    <header class="main-header">
        <div class="header-container notifications-header-container">
            <a href="{{ route('home') }}" class="brand-link">
                <img src="{{ asset('assets/logo.jpg') }}" alt="Intercity Wheels" class="brand-logo-img">
                <span class="brand-fallback-title">
                    <span class="brand-name">INTERCITY WHEELS</span>
                    <span class="brand-tagline">Connecting Cities, Anytime</span>
                </span>
            </a>
            <div class="notifications-header-actions">
                <span>{{ Auth::user()->name }}</span>
                <a class="btn btn-outline" href="{{ route('home') }}">Back to home</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-outline" type="submit">Sign out</button>
                </form>
            </div>
        </div>
    </header>

    @yield('content')
</body>
</html>
