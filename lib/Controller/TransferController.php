<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Controller;

use OCA\Dienstplan\AppInfo\Application;
use OCA\Dienstplan\Service\PlanService;
use OCA\Dienstplan\Service\TransferService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Umzug auf eine andere Nextcloud – ohne #[NoAdminRequired], also nur für Nextcloud-Admins (Datei enthält alle Daten und Zugänge). */
class TransferController extends Controller {
    public function __construct(
        IRequest $request,
        private TransferService $transfer,
        private PlanService $plan,
        private LoggerInterface $logger,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    /** @param int $secrets 0 = ohne Passwörter und Zugänge */
    public function export(int $secrets = 1): JSONResponse {
        return new JSONResponse($this->transfer->export($secrets !== 0));
    }

    public function preview(array $file = []): JSONResponse {
        try {
            return new JSONResponse($this->transfer->preview($file));
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    public function import(array $file = [], array $map = []): JSONResponse {
        @set_time_limit(0);
        try {
            $r = $this->transfer->import($file, $map);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Umzug: Einlesen fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
            return new JSONResponse(['error' => 'Einlesen fehlgeschlagen, es wurde nichts geändert. Einzelheiten stehen im Nextcloud-Protokoll.'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        try {
            $this->plan->syncCalendars();
        } catch (\Throwable $e) {
            $this->logger->error('Kalenderabgleich fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
        }
        return new JSONResponse($r);
    }
}
