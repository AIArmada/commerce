<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Widgets\Widget;
use LogicException;

final class FilamentEventsPlugin implements Plugin
{
    public static function make(): static
    {
        return app(self::class);
    }

    public static function get(): static
    {
        $plugin = filament(app(self::class)->getId());

        if (! $plugin instanceof static) {
            throw new LogicException('The registered filament-events plugin has an unexpected type.');
        }

        return $plugin;
    }

    public function getId(): string
    {
        return 'filament-events';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->resources($this->getResources())
            ->pages($this->getPages())
            ->widgets($this->getWidgets());
    }

    public function boot(Panel $panel): void {}

    /** @return list<class-string> */
    private function getPages(): array
    {
        return [
            Pages\CheckInConsole::class,
            Pages\ApprovalQueue::class,
            Pages\EventPublicPreview::class,
        ];
    }

    /** @return list<class-string> */
    private function getResources(): array
    {
        $e = config('filament-events.resources.enabled', []);
        $r = [];

        if ($e['event'] ?? true) {
            $r[] = Resources\EventResource::class;
        }
        if ($e['occurrence'] ?? true) {
            $r[] = Resources\EventOccurrenceResource::class;
        }
        if ($e['session'] ?? true) {
            $r[] = Resources\EventSessionResource::class;
        }
        if ($e['venue'] ?? true) {
            $r[] = Resources\VenueResource::class;
        }
        if ($e['venue_space'] ?? true) {
            $r[] = Resources\VenueSpaceResource::class;
        }
        if ($e['registration'] ?? true) {
            $r[] = Resources\EventRegistrationResource::class;
        }
        if ($e['registration_participant'] ?? true) {
            $r[] = Resources\EventRegistrationParticipantResource::class;
        }
        if ($e['attendance'] ?? true) {
            $r[] = Resources\EventAttendanceResource::class;
        }
        if ($e['change_log'] ?? true) {
            $r[] = Resources\EventChangeLogResource::class;
        }
        if ($e['event_template'] ?? true) {
            $r[] = Resources\EventTemplateResource::class;
        }
        if ($e['event_taxonomy'] ?? true) {
            $r[] = Resources\EventTaxonomyResource::class;
        }
        if ($e['event_term'] ?? true) {
            $r[] = Resources\EventTermResource::class;
        }

        return $r;
    }

    /** @return list<class-string<Widget>> */
    private function getWidgets(): array
    {
        return [
            Widgets\EventStatsWidget::class,
        ];
    }
}
