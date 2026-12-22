@props(['name', 'label', 'hint' => null, 'type' => 'text', 'id' => null])
@php $id ??= 'f-'.str_replace('.', '-', $name); @endphp
<div class="field" data-field="{{ $name }}">
  <label for="{{ $id }}" class="field-label">{{ $label }}</label>
  @if ($hint)<p id="{{ $id }}-hint" class="hint">{{ $hint }}</p>@endif
  <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" aria-describedby="{{ $hint ? $id.'-hint ' : '' }}{{ $id }}-error" {{ $attributes->merge(['class' => 'input tabular-nums']) }}>
  <p id="{{ $id }}-error" class="field-error" data-error hidden></p>
</div>
