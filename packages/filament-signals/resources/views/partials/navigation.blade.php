<nav aria-label="Signals workspace" class="signals-workspace">
    @foreach ($groups as $group => $links)
        <x-filament::dropdown placement="bottom-start" width="xs" teleport>
            <x-slot name="trigger">
                <x-filament::button size="sm" :color="$activeGroup === $group ? 'primary' : 'gray'" :outlined="$activeGroup !== $group" icon="heroicon-m-chevron-down" icon-position="after">
                    {{ $group }}
                </x-filament::button>
            </x-slot>
            <x-filament::dropdown.list>
                @foreach ($links as $link)
                    <x-filament::dropdown.list.item tag="a" :href="$link['url']" :icon="$link['icon']" :color="$link['active'] ? 'primary' : 'gray'" :aria-current="$link['active'] ? 'page' : null">
                        {{ $link['label'] }}
                    </x-filament::dropdown.list.item>
                @endforeach
            </x-filament::dropdown.list>
        </x-filament::dropdown>
    @endforeach
    @if ($shortcuts)
        <div class="signals-shortcuts">
            @foreach ($shortcuts as $label => $url)
                <x-filament::button tag="a" :href="$url" icon="heroicon-m-plus" size="sm" outlined>{{ $label }}</x-filament::button>
            @endforeach
        </div>
    @endif
</nav>
