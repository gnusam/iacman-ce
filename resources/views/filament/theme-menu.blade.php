{{--
    The "Theme" entry of the user menu: one POST form per theme, with a preview of its
    colors. Inline styles on purpose: an arbitrary Tailwind class is not in the Filament CSS.
--}}
<div role="group" aria-labelledby="fi-theme-menu-heading">
    <p
        id="fi-theme-menu-heading"
        style="padding: 0.5rem 0.75rem 0.25rem; font-size: 0.75rem; font-weight: 600; opacity: 0.7"
    >
        {{ __('core.theme.menu') }}
    </p>

    @foreach ($themes as $theme)
        <x-filament::dropdown.list.item
            tag="form"
            method="post"
            :action="route('theme.update', $theme['key'])"
            :icon="$theme['active'] ? 'heroicon-o-check' : 'heroicon-o-swatch'"
            :aria-current="$theme['active'] ? 'true' : null"
        >
            <span style="display: inline-flex; align-items: center; gap: 0.5rem">
                <span aria-hidden="true" style="display: inline-flex">
                    @foreach ($theme['swatches'] as $color)
                        <span
                            style="display: inline-block; width: 0.75rem; height: 0.75rem; border-radius: 9999px; box-shadow: 0 0 0 1px rgb(128 128 128 / 0.5); background: {{ $color }}; margin-inline-end: -0.125rem"
                        ></span>
                    @endforeach
                </span>
                {{ $theme['label'] }}
            </span>
        </x-filament::dropdown.list.item>
    @endforeach
</div>
