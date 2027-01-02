@php
    $text = fn (string $key): string => __("lessons.present.ink.{$key}");
    $tools = [['pen', 'pen', 'P'], ['mark', 'highlighter', 'H'], ['rub', 'eraser', 'E'], ['laser', 'laser', 'L']];
    $colours = ['pen' => ['ink', 'red', 'blue', 'green'], 'mark' => ['yellow', 'green', 'pink']];
@endphp
<div id="lesson-tray" class="lesson-tray" role="group" aria-label="{{ $text('tray') }}" tabindex="-1" data-part="tray" data-kind="pen" data-words="{{ json_encode(__('lessons.present.ink.said')) }}" hidden>
    <button type="button" class="lesson-button lesson-done" title="{{ $text('done') }} (Esc)" aria-keyshortcuts="Escape" data-ink="done"><x-menu.icon name="check" aria-hidden="true" /><x-menu.icon name="x" aria-hidden="true" /><span>{{ $text('done') }}</span></button>
    <div class="lesson-tools">
        @foreach ($tools as [$tool, $icon, $key])
            <button type="button" class="lesson-tool" aria-pressed="false" aria-label="{{ $text("tool.{$tool}") }}" title="{{ $text("tool.{$tool}") }} ({{ $key }})" aria-keyshortcuts="{{ $key }}" data-tool="{{ $tool }}"><x-menu.icon :name="$icon" aria-hidden="true" /></button>
        @endforeach
    </div>
    <div class="lesson-mid">
        <div class="lesson-options">
            @foreach ($colours as $of => $names)
                <div class="lesson-colours lesson-colours-{{ $of }}">
                    @foreach ($names as $name)
                        <button type="button" class="lesson-tool lesson-colour" aria-pressed="false" aria-label="{{ $text("colour.{$name}") }}" title="{{ $text("colour.{$name}") }}" data-of="{{ $of }}" data-colour="{{ $name }}"><i></i></button>
                    @endforeach
                </div>
            @endforeach
            <div class="lesson-widths">
                @foreach (['thin', 'middle', 'thick'] as $width)
                    <button type="button" class="lesson-tool lesson-width" aria-pressed="false" aria-label="{{ $text("width.{$width}") }}" title="{{ $text("width.{$width}") }}" data-width="{{ $width }}"><i></i></button>
                @endforeach
            </div>
        </div>
        <div class="lesson-rest">
            <button type="button" class="lesson-tool lesson-colour lesson-palette" aria-expanded="false" aria-label="{{ $text('palette') }}" title="{{ $text('palette') }}" data-ink="palette"><i></i></button>
            <button type="button" class="lesson-tool" aria-label="{{ $text('undo') }}" title="{{ $text('undo') }} (Z)" aria-keyshortcuts="Z" data-ink="undo"><x-menu.icon name="undo" aria-hidden="true" /></button>
            <button type="button" class="lesson-tool" aria-label="{{ $text('redo') }}" title="{{ $text('redo') }} (Shift+Z)" aria-keyshortcuts="Shift+Z" data-ink="redo"><x-menu.icon name="redo" aria-hidden="true" /></button>
            <button type="button" class="lesson-tool" aria-label="{{ $text('clear') }}" title="{{ $text('clear') }} (Delete)" aria-keyshortcuts="Delete" data-ink="clear"><x-menu.icon name="trash" aria-hidden="true" /></button>
            <button type="button" class="lesson-tool" aria-pressed="false" aria-label="{{ $text('board') }}" title="{{ $text('board') }} (D)" aria-keyshortcuts="D" data-ink="board"><x-menu.icon name="blank-board" aria-hidden="true" /></button>
            <button type="button" class="lesson-tool" aria-pressed="false" aria-label="{{ $text('curtain') }}" title="{{ $text('curtain') }} (C)" aria-keyshortcuts="C" data-ink="curtain"><x-menu.icon name="curtain" aria-hidden="true" /></button>
        </div>
    </div>
    <div class="lesson-ways"></div>
</div>
