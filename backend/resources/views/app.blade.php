<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }} — Residential proxy API for data collection</title>
    <meta name="description" content="{{ config('app.name') }}: residential exit IPs with a simple request API for web scraping and data collection. Pay in BTC by the gigabyte.">
    @vite(['resources/css/app.css', 'resources/js/client.js'])
</head>
<body class="h-full">
    <div id="app" class="h-full"></div>
</body>
</html>
