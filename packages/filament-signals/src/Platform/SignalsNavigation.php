<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Platform;

use Filament\Navigation\NavigationItem;
use Illuminate\Support\HtmlString;
use UnitEnum;

final class SignalsNavigation
{
    public const string OVERVIEW = 'Overview';

    public const string AUDIENCE = 'Audience';

    public const string BEHAVIOR = 'Behavior';

    public const string CONVERSION = 'Conversion';

    public const string OPERATIONS = 'Operations';

    public const string TRACKING = 'Tracking';

    /** @var array<string, string> */
    private const array SECTIONS = [
        self::OVERVIEW => 'heroicon-o-squares-2x2',
        self::AUDIENCE => 'heroicon-o-users',
        self::BEHAVIOR => 'heroicon-o-eye',
        self::CONVERSION => 'heroicon-o-funnel',
        self::OPERATIONS => 'heroicon-o-cog-6-tooth',
        self::TRACKING => 'heroicon-o-signal',
    ];

    /** @return list<NavigationItem> */
    public static function parentItems(): array
    {
        $group = config('filament-signals.navigation.group');
        $group = is_string($group) || $group instanceof UnitEnum ? $group : null;

        $items = [];
        $sort = 0;

        foreach (self::SECTIONS as $label => $icon) {
            $items[] = NavigationItem::make($label)
                ->key('signals-parent-' . mb_strtolower($label))
                ->group($group)
                ->icon($icon)
                ->extraAttributes(['data-signals-nav-parent' => mb_strtolower($label)])
                ->sort($sort);
            $sort += 100;
        }

        return $items;
    }

    public static function topNavigationSubmenuMarkup(): HtmlString
    {
        return new HtmlString(<<<'HTML'
<style data-signals-submenu>
    .fi-dropdown-panel:has(.signals-submenu-list) {
        overflow: visible !important;
    }

    .signals-submenu-list {
        position: relative;
        border-top: 0 !important;
        padding-top: 0.25rem;
        padding-bottom: 0.25rem;
    }

    .signals-submenu-trigger {
        display: flex !important;
        align-items: center;
        cursor: pointer;
    }

    .signals-submenu-trigger > .signals-submenu-chevron {
        margin-inline-start: auto;
        width: 1rem;
        height: 1rem;
        opacity: 0.6;
        flex-shrink: 0;
    }

    .signals-submenu-panel {
        display: none;
        position: absolute;
        top: -0.25rem;
        inset-inline-start: calc(100% + 0.25rem);
        min-width: 14rem;
        padding: 0.25rem;
        z-index: 60;
        border-radius: 0.5rem;
        background-color: #ffffff;
        box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1), 0 0 0 1px rgb(15 23 42 / 0.06);
    }

    .dark .signals-submenu-panel {
        background-color: rgb(24 24 27);
        box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.4), 0 4px 6px -4px rgb(0 0 0 / 0.3), 0 0 0 1px rgb(255 255 255 / 0.1);
    }

    .signals-submenu-panel::before {
        content: '';
        position: absolute;
        top: 0;
        bottom: 0;
        inset-inline-start: -0.5rem;
        width: 0.5rem;
    }

    .signals-submenu-list.signals-submenu-left > .signals-submenu-panel {
        inset-inline-start: auto;
        inset-inline-end: calc(100% + 0.25rem);
    }

    .signals-submenu-list.signals-submenu-left > .signals-submenu-panel::before {
        inset-inline-start: auto;
        inset-inline-end: -0.5rem;
    }

    .signals-submenu-list:hover > .signals-submenu-panel,
    .signals-submenu-list:focus-within > .signals-submenu-panel,
    .signals-submenu-list.signals-submenu-open > .signals-submenu-panel {
        display: flex;
        flex-direction: column;
    }

    .signals-submenu-list:hover > .signals-submenu-trigger,
    .signals-submenu-list.signals-submenu-open > .signals-submenu-trigger {
        background-color: rgb(15 23 42 / 0.04);
    }

    .dark .signals-submenu-list:hover > .signals-submenu-trigger,
    .dark .signals-submenu-list.signals-submenu-open > .signals-submenu-trigger {
        background-color: rgb(255 255 255 / 0.06);
    }
</style>
<script data-signals-submenu>
(() => {
    if (window.__signalsSubmenuInit) return;
    window.__signalsSubmenuInit = true;

    const chevronSvg = '<svg class="signals-submenu-chevron" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>';

    const closeAll = (except) => {
        document.querySelectorAll('.signals-submenu-list.signals-submenu-open').forEach((openList) => {
            if (openList === except) return;
            openList.classList.remove('signals-submenu-open');
            openList.querySelector(':scope > [data-signals-nav-parent]')?.setAttribute('aria-expanded', 'false');
        });
    };

    const enhance = (root) => {
        if (!root || !root.querySelectorAll) return;

        root.querySelectorAll('.fi-dropdown-list').forEach((list) => {
            if (list.dataset.signalsSubmenuReady === '1') return;

            const trigger = list.querySelector(':scope > [data-signals-nav-parent]');
            if (!trigger) return;

            const items = Array.from(list.querySelectorAll(':scope > .fi-dropdown-list-item')).filter((el) => el !== trigger);
            if (!items.length) return;

            list.dataset.signalsSubmenuReady = '1';
            list.classList.add('signals-submenu-list');
            trigger.classList.add('signals-submenu-trigger');
            trigger.setAttribute('aria-haspopup', 'menu');
            trigger.setAttribute('aria-expanded', 'false');
            trigger.insertAdjacentHTML('beforeend', chevronSvg);

            const submenu = document.createElement('div');
            submenu.className = 'signals-submenu-panel';
            submenu.setAttribute('role', 'menu');
            items.forEach((item) => submenu.appendChild(item));
            list.appendChild(submenu);

            const updatePosition = () => {
                list.classList.remove('signals-submenu-left');
                const listRect = list.getBoundingClientRect();
                if (listRect.right + 232 > window.innerWidth) {
                    list.classList.add('signals-submenu-left');
                }
            };

            list.addEventListener('mouseenter', () => {
                updatePosition();
                trigger.setAttribute('aria-expanded', 'true');
            });

            list.addEventListener('mouseleave', () => {
                trigger.setAttribute('aria-expanded', 'false');
                list.classList.remove('signals-submenu-open');
            });

            trigger.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                updatePosition();
                closeAll(list);
                const isOpen = list.classList.toggle('signals-submenu-open');
                trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });
        });
    };

    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            for (const node of mutation.addedNodes) {
                if (node.nodeType === 1) {
                    enhance(node);
                }
            }
        }
    });

    const start = () => {
        enhance(document);
        observer.observe(document.body, { childList: true, subtree: true });
    };

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeAll(null);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    document.addEventListener('livewire:navigated', () => enhance(document));
})();
</script>
HTML);
    }
}
