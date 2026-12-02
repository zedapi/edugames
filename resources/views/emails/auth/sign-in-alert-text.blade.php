{!! $headline !!}

{!! $greeting !!}

{!! $intro !!}
@foreach ($rows as $row)
@continue(trim((string) $row['value']) === '')
{!! $row['label'] !!}: {!! $row['value'] !!}
@endforeach

{!! $recognizedText !!}

{!! $securityNotice !!}

{!! $ctaText !!}: {!! $ctaUrl !!}
