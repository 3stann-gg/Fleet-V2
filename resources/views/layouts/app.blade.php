<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="fleet-login-id" content="{{ session('fleet_login_id', '') }}">
    <title>@yield('title', 'HIMS Fleet')</title>
    <link rel="icon" href="{{ asset('assets/images/brand/favicon.svg') }}" type="image/svg+xml">
    <link
      href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" integrity="sha384-LN+7fdVzj6u52u30Kp6M/trliBMCMKTyK833zpbD+pXdCLuTusPj697FH4R/5mcr" crossorigin="anonymous"
      rel="stylesheet"
    />
    <link
        rel="stylesheet"
        href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous"
    />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/regular/style.css" integrity="sha384-6p9AefaqUhEVheRlj1mpAkbngHXy9mbYMrIdcIt4Jlc9lOLIablJq3bBsLOjGwZ7" crossorigin="anonymous" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.2/src/fill/style.css" integrity="sha384-pPVoXE8ft+zxKtxIDDI7SfTK6y95NHm4qa+hKEg/hs8VkjW5IP+9/dGOPCbDpUPl" crossorigin="anonymous" />
    <script src="{{ asset('assets/js/core/theme-boot.js') }}"></script>
    <!--
    <script src="{{ asset('assets/js/core/auth-boot.js') }}"></script>-->
    <link rel="stylesheet" href="{{ asset('assets/css/style.css') }}">
</head>

<body class="fleet-shell">

    <div class="app">

        @include('components.shared.sidebar')

        <div class="main-content">

            @include('components.shared.navbar')

            @yield('content')

        </div>

    </div>

    @include('components.shared.toast')
    @include('components.shared.confirmation')
    @include('components.shared.secure-export-modal')
    
    <!--
    <script src="{{ asset('assets/js/core/auth.js') }}"></script>-->
    <script src="{{ asset('assets/js/components/navbar.js') }}"></script>
    <script src="{{ asset('assets/js/core/toast.js') }}"></script>
    <script src="{{ asset('assets/js/core/confirmation.js') }}"></script>
    <script src="{{ asset('assets/js/core/pagination.js') }}"></script>
    <script src="{{ asset('assets/js/core/main.js') }}"></script>
    <script src="{{ asset('assets/js/core/session-security.js') }}"></script>
    <script src="{{ asset('assets/js/fleet-gps.js') }}"></script>
    <script>
        window.SECURE_EXPORT_AUTHORIZE_URL =
            @json(route('reports.export.authorize'));
        window.SECURE_EXPORT_CSV_URL =
            @json(route('reports.export.csv'));
        window.SECURE_EXPORT_PROTECTED_PDF_URL =
            @json(route('reports.export.protected-pdf'));
        window.SECURE_EXPORT_ALLOWED =
            @json(auth()->user()?->hasPermission('reports.export') === true);
    </script>
    <script src="{{ asset('assets/js/core/secure-export.js') }}"></script>
    
    @stack('scripts')

    
</body>
</html>
