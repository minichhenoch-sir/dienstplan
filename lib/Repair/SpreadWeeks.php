<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Repair;

use OCA\Dienstplan\BackgroundJob\SyncOnceJob;
use OCA\Dienstplan\Service\PlanService;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/** Nach dem Update auf 1.12.0: frühere Wochen-Einträge (Mo–So) auf die einzelnen Termine der Woche verteilen. */
class SpreadWeeks implements IRepairStep {
    public function __construct(private PlanService $plan, private IJobList $jobs, private LoggerInterface $logger) {
    }

    public function getName(): string {
        return 'Dienstplan: Wochen-Einträge auf die einzelnen Termine verteilen';
    }

    public function run(IOutput $output): void {
        try {
            $n = count($this->plan->spreadWeeks());
            if ($n) {
                $output->info($n . ' Wochen-Einträge verteilt');
                $this->jobs->add(SyncOnceJob::class);
            }
        } catch (\Throwable $e) {
            // das Update nicht aufhalten: Beim nächsten Öffnen des Plans wird es nachgeholt
            $this->logger->error('Wochen-Einträge nicht verteilt: ' . $e->getMessage(), ['app' => 'dienstplan', 'exception' => $e]);
        }
    }
}
