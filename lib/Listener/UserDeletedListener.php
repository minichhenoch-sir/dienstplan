<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Listener;

use OCA\Dienstplan\Db\Store;
use OCA\Dienstplan\Service\NotifyService;
use OCA\Dienstplan\Service\PlanService;
use OCA\Dienstplan\Service\Settings;
use OCA\Dienstplan\Service\TeamService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Nextcloud-Konto gelöscht: künftige Plätze der Person frei machen, sie aus Diensten und Gruppen nehmen
 * und die Verantwortlichen informieren.
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
    public function __construct(
        private Store $store,
        private TeamService $teams,
        private PlanService $plan,
        private NotifyService $notify,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof UserDeletedEvent) {
            return;
        }
        $uid = $event->getUser()->getUID();
        $name = $event->getUser()->getDisplayName();
        try {
            $this->teams->reset();
            $freed = $this->plan->freeSlots($uid, null, '');
            $lostCalendars = $this->store->forgetUser($uid);
            $this->teams->reset();
            $to = [];
            foreach ($freed as $f) {
                if ($f['published']) {
                    foreach ($this->teams->notifyManagers($f['sid']) as $m) {
                        $to[$m][] = $this->notify->slot($f['ev'], $f['sid'], $f['pos']);
                    }
                }
            }
            foreach ($lostCalendars as $sid => $svc) {
                foreach ($this->teams->notifyManagers($sid) as $m) {
                    $to[$m][] = 'Der Teamkalender „' . $svc . '“ gehörte diesem Konto und ist weg – bei Bedarf unter Dienste → Einstellungen neu einschalten.';
                }
            }
            foreach ($to as $m => $lines) {
                if ((string)$m !== $uid) {
                    $this->notify->send((string)$m, 'deleted', 'Das Konto von ' . $name . ' wurde gelöscht – bitte im Dienstplan nachsehen.',
                        implode("\n", $lines), 'deleted', $uid);
                }
            }
            $this->plan->syncCalendars();
        } catch (\Throwable $e) {
            $this->logger->error('Dienstplan: Aufräumen nach dem Löschen von ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP, 'exception' => $e]);
        }
    }
}
