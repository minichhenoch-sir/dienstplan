<?php
declare(strict_types=1);

namespace OCA\Dienstplan\BackgroundJob;

use OCA\Dienstplan\Db\Store;
use OCA\Dienstplan\Service\NotifyService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Erinnerungen vor dem Dienst (läuft alle 10 Minuten, je nach Cron-Einstellung der Nextcloud). */
class ReminderJob extends TimedJob {
    public function __construct(ITimeFactory $time, private NotifyService $notify, private Store $store) {
        parent::__construct($time);
        $this->setInterval(600);
    }

    protected function run($argument): void {
        $this->notify->sendReminders(time());
        $this->store->cleanTold(time() - 30 * 86400);
    }
}
