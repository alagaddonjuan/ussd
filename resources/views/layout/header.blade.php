<!DOCTYPE html>
<html dir="ltr" lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <link rel="icon" type="image/png" href="{{ asset('assets/images/q4-favicon.png') }}" />
    <link rel="shortcut icon" href="{{ asset('assets/images/q4-favicon.png') }}" type="image/png" />
    <link rel="apple-touch-icon" href="{{ asset('assets/images/q4-favicon.png') }}" />

    @vite(['resources/css/app.css'])

    <title>@yield('title', config('app.name') . ' — USSD & Communications Platform')</title>
</head>

<body class="vertical bg-secondary/5">
