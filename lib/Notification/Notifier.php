<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Notification;

use OCA\Dienstplan\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/** Nachrichten werden beim Senden fertig auf Deutsch formuliert und hier nur angezeigt. */
class Notifier implements INotifier {
    public function __construct(private IURLGenerator $url) {
    }

    public function getID(): string {
        return Application::APP_ID;
    }

    public function getName(): string {
        return 'Dienstplan';
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== Application::APP_ID) {
            throw new UnknownNotificationException();
        }
        $p = $notification->getSubjectParameters();
        $notification->setParsedSubject((string)($p['text'] ?? 'Dienstplan'));
        if (!empty($p['long'])) {
            $notification->setParsedMessage((string)$p['long']);
        }
        $notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
        return $notification;
    }
}
