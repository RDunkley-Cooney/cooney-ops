<?php
// Standard filter header and stats bar. Every page that uses includes/header.php builds these with the two helpers below, so the look
// (assets/ui.css) and the collapse arrow (assets/ui.js) are defined once. Do not write filter or stat markup by hand.
//
//   ui_filters([ ['Year', '<select ...class="unit-select">..</select>'], ['Search', ui_text('q', $q, 'driver...')], ['', ui_button('Show')] ], ['form' => 'piForm', 'method' => 'get', 'hidden' => ['tab' => 'x']]);
//   ui_stats([ ['Drivers', 12], ['Missing', 3, ['flag' => true]], ['Late', 5, ['tile' => 'late', 'on' => false]] ]);

/** Plain text input in the filter header. */
function ui_text(string $name, string $value = '', string $placeholder = '', int $width = 170, string $type = 'text'): string {
    return '<input type="' . h($type) . '" class="text-input" name="' . h($name) . '" value="' . h($value) . '" placeholder="' . h($placeholder) . '" style="width:' . $width . 'px">';
}
/** Small button in the filter header. */
function ui_button(string $label, string $type = 'submit', string $attrs = ''): string {
    return '<button type="' . h($type) . '" class="small-btn" ' . $attrs . '>' . h($label) . '</button>';
}
/** Select in the filter header. $opts = [value => label]; $sel = selected value. */
function ui_select(string $name, array $opts, string $sel = '', string $attrs = ''): string {
    $o = '';
    foreach ($opts as $v => $l) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === $sel ? ' selected' : '') . '>' . h((string)$l) . '</option>';
    return '<select class="unit-select" name="' . h($name) . '" ' . $attrs . '>' . $o . '</select>';
}
/**
 * The filter header. $groups = list of [label, innerHtml] (label '' gives a blank label so a button lines up). Pass 'form' => id to wrap it in
 * a GET form whose selects submit on change; 'hidden' => [name => value] adds hidden inputs.
 */
function ui_filters(array $groups, array $o = []): void {
    $form = $o['form'] ?? null;
    if ($form !== null) {
        echo '<form method="' . h($o['method'] ?? 'get') . '" id="' . h($form) . '"' . (isset($o['action']) ? ' action="' . h($o['action']) . '"' : '') . '>';
        foreach (($o['hidden'] ?? []) as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    }
    echo '<header class="ui-filters"' . (isset($o['id']) ? ' id="' . h($o['id']) . '"' : '') . '><button type="button" class="filters-toggle" title="Hide filters" aria-label="Hide filters"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button><div class="controls">';
    foreach ($groups as $g) {
        if ($g === null) continue;
        echo '<div class="control-group"><span class="control-group-label">' . ($g[0] === '' ? '&nbsp;' : h($g[0])) . '</span><div class="control-group-row">' . $g[1] . '</div></div>';
    }
    echo '</div></header>';
    if ($form !== null) {
        echo '</form>';
        if (!empty($o['autosubmit'])) echo '<script>Array.prototype.forEach.call(document.querySelectorAll("#' . h($form) . ' select"), function (s) { s.addEventListener("change", function () { s.form.submit(); }); });</script>';
    }
    echo "\n";
}
/** The stats bar. $tiles = list of [label, value, opts]; opts: flag (red value), tile (data-cat: makes it a clickable filter tile), on (selected), id (span id for the value). Values are escaped unless 'raw'. */
function ui_stats(array $tiles, string $id = ''): void {
    echo '<div class="ui-stats"' . ($id !== '' ? ' id="' . h($id) . '"' : '') . '>';
    foreach ($tiles as $t) {
        $o = $t[2] ?? [];
        $cls = 'stat' . (isset($o['tile']) ? ' tile' : '') . (!empty($o['on']) ? ' on' : '');
        echo '<div class="' . $cls . '"' . (isset($o['tile']) ? ' data-cat="' . h((string)$o['tile']) . '"' : '') . '><span class="k">' . h((string)$t[0]) . '</span><span class="v' . (!empty($o['flag']) ? ' flag' : '') . '"' . (isset($o['id']) ? ' id="' . h($o['id']) . '"' : '') . '>' . (!empty($o['raw']) ? (string)$t[1] : h((string)$t[1])) . '</span></div>';
    }
    echo '</div>' . "\n";
}
