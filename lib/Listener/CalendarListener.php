<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Listener;

use OCA\Dienstplan\Service\CalendarImport;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Änderungen in der Kalender-App (Teamkalender und gemeinsamer Kalender des Dienstplans) übernehmen.
 * Nextcloud 32+: OCP\Calendar\Events\…, Nextcloud 30/31: OCA\DAV\Events\… (gleiche Methoden).
 * @template-implements IEventListener<Event>
 */
class CalendarListener implements IEventListener {
    public const EVENTS = [
        'OCP\Calendar\Events\CalendarObjectCreatedEvent' => 'created',
        'OCP\Calendar\Events\CalendarObjectUpdatedEvent' => 'updated',
        'OCP\Calendar\Events\CalendarObjectDeletedEvent' => 'deleted',
        'OCP\Calendar\Events\CalendarObjectMovedToTrashEvent' => 'deleted',
        'OCP\Calendar\Events\CalendarObjectMovedEvent' => 'moved',
        'OCA\DAV\Events\CalendarObjectCreatedEvent' => 'created',
        'OCA\DAV\Events\CalendarObjectUpdatedEvent' => 'updated',
        'OCA\DAV\Events\CalendarObjectDeletedEvent' => 'deleted',
        'OCA\DAV\Events\CalendarObjectMovedToTrashEvent' => 'deleted',
        'OCA\DAV\Events\CalendarObjectMovedEvent' => 'moved',
    ];

    public function __construct(private CalendarImport $import) {
    }

    public function handle(Event $event): void {
        $type = self::EVENTS[get_class($event)] ?? null;
        if ($type === null) {
            return;
        }
        if ($type === 'moved') {
            // in einen anderen Kalender verschoben: dort neu, hier weg
            $obj = $event->getObjectData();
            $this->import->handle('deleted', $event->getSourceCalendarId(), $event->getSourceCalendarData(), $obj);
            $this->import->handle('created', $event->getTargetCalendarId(), $event->getTargetCalendarData(), $obj);
            return;
        }
        $this->import->handle($type, $event->getCalendarId(), $event->getCalendarData(), $event->getObjectData());
    }
}
