{{--
    A canvas exposes nothing to assistive technology, so every chart ships this
    structured equivalent of the exact plotted dataset.
--}}
@props([
    'caption',
    'labelHeading',
    'valueHeading',
    'labels' => [],
    'values' => [],
])

<div class="admin-dash-sr-only">
    <table>
        <caption>{{ $caption }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ $labelHeading }}</th>
                <th scope="col">{{ $valueHeading }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($labels as $index => $label)
                <tr>
                    <th scope="row">{{ $label }}</th>
                    <td>{{ $values[$index] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
