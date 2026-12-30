<?php
declare(strict_types=1);

namespace OCA\Dienstplan\BackgroundJob;

use OCA\Dienstplan\Service\PlanService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Kalender einmal abgleichen, sobald der nächste Hintergrundlauf kommt (nach einem Update). */
class SyncOnceJob extends QueuedJob {
    public function __construct(ITimeFactory $time, private PlanService $plan) {
        parent::__construct($time);
    }

    protected function run($argument): void {
        $this->plan->syncCalendars();
    }
}
