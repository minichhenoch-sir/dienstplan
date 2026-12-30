<?php
declare(strict_types=1);

namespace OCA\Dienstplan\BackgroundJob;

use OCA\Dienstplan\Service\PlanService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Kalender regelmäßig abgleichen (falls ein Abgleich direkt nach einer Änderung ausfiel). */
class SyncJob extends TimedJob {
    public function __construct(ITimeFactory $time, private PlanService $plan) {
        parent::__construct($time);
        $this->setInterval(6 * 3600);
    }

    protected function run($argument): void {
        $this->plan->spreadWeeks();
        $this->plan->syncCalendars();
    }
}
