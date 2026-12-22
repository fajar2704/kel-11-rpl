@props(['name'])
<svg {{ $attributes->merge(['class' => 'h-5 w-5 shrink-0']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
@switch($name)
@case('camera')<path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3"/><path d="M8 8h3v3H8zM13 13h3v3h-3zM15 8h1v1M8 15h1v1"/>@break
@case('plus')<path d="M12 5v14M5 12h14"/>@break
@case('close')<path d="M6 6l12 12M18 6L6 18"/>@break
@case('back')<path d="M19 12H5M11 6l-6 6 6 6"/>@break
@case('download')<path d="M12 4v11M7 11l5 5 5-5M5 20h14"/>@break
@endswitch
</svg>
