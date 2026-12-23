@props([
    'id',
    'type' => 'line',
    'height' => 320,
    'series' => [],
    'options' => [],
])

<div
    wire:ignore
    id="{{ $id }}"
    data-apex-chart
    data-type="{{ $type }}"
    data-height="{{ $height }}"
    data-series="{{ json_encode($series, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
    data-options="{{ json_encode($options, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
    {{ $attributes->merge(['class' => 'w-full']) }}
></div>