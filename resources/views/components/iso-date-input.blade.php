@props([
    'placeholder' => 'YYYY-mm-dd',
])

<input
    type="text"
    inputmode="numeric"
    autocomplete="off"
    maxlength="10"
    placeholder="{{ $placeholder }}"
    {{ $attributes }}
/>
