@props(['caption', 'rows', 'head' => null, 'hideCaption' => false])
<table class="maths-table">
    <caption @class(['sr-only' => $hideCaption])><x-maths.text :value="$caption" /></caption>
    @if ($head !== null)
        <thead>
            <tr>
                @foreach ($head as $cell)
                    <th scope="col">{{ $cell }}</th>
                @endforeach
            </tr>
        </thead>
    @endif
    <tbody>
        @foreach ($rows as $row)
            <tr>
                @foreach ($row as $cell)
                    @if ($loop->first)
                        <th scope="row">{{ $cell }}</th>
                    @else
                        <td>{{ $cell }}</td>
                    @endif
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
