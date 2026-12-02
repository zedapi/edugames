@php($adsenseClientId = \App\Support\AdsVisibility::adsenseClientId())

@if ($adsenseClientId !== '')
    <script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client={{ $adsenseClientId }}" crossorigin="anonymous"></script>
@endif
