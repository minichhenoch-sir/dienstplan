<?php
declare(strict_types=1);

namespace OCA\Dienstplan\BackgroundJob;

use OCA\Dienstplan\Service\HolidayService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Schulferien aller Bundesländer wöchentlich von openholidaysapi.org holen. */
class HolidayJob extends TimedJob {
    public function __construct(ITimeFactory $time, private HolidayService $holidays) {
        parent::__construct($time);
        $this->setInterval(7 * 86400);
    }

    protected function run($argument): void {
        $this->holidays->refresh();
    }
}
