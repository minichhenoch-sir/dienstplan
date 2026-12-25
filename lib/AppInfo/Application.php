<?php
declare(strict_types=1);

namespace OCA\Dienstplan\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
    public const APP_ID = 'dienstplan';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerNotifierService(\OCA\Dienstplan\Notification\Notifier::class);
        // Termine aus der Kalender-App übernehmen (Team- und gemeinsamer Kalender)
        foreach (array_keys(\OCA\Dienstplan\Listener\CalendarListener::EVENTS) as $class) {
            $context->registerEventListener($class, \OCA\Dienstplan\Listener\CalendarListener::class);
        }
        $context->registerEventListener(\OCP\User\Events\UserDeletedEvent::class, \OCA\Dienstplan\Listener\UserDeletedListener::class);
    }

    public function boot(IBootContext $context): void {
    }
}
