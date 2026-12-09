<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Controller;

use OCA\Dienstplan\AppInfo\Application;
use OCA\Dienstplan\Service\AccessService;
use OCA\Dienstplan\Service\Settings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Feste Anmeldeseite des Dienstplans (Benutzername + Passwort) für Personen ohne Nextcloud-Konto
 * und Einladungsseite zum Festlegen des Passworts. Wer ein Nextcloud-Konto hat, meldet sich bei Nextcloud an.
 */
class AccessController extends Controller {
    public function __construct(
        IRequest $request,
        private AccessService $access,
        private Settings $settings,
        private IURLGenerator $url,
        private IAppManager $apps,
        private Defaults $defaults,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    private function page(string $mode, array $extra = [], int $status = 200): TemplateResponse {
        $v = $this->apps->getAppVersion(Application::APP_ID);
        $c = (string)$this->defaults->getColorPrimary();
        $primary = preg_match('/^#?[0-9a-fA-F]{6}$/', $c) ? '#' . ltrim($c, '#') : '#0082c9';
        [$cr, $cg, $cb] = array_map('hexdec', str_split(ltrim($primary, '#'), 2));
        $primaryText = (0.299 * $cr + 0.587 * $cg + 0.114 * $cb) / 255 > 0.6 ? '#000000' : '#ffffff';
        $r = new TemplateResponse(Application::APP_ID, 'access', [
            'mode' => $mode,
            'css' => $this->url->linkTo(Application::APP_ID, 'css/app.css') . '?v=' . $v,
            'manifest' => $this->url->linkToRoute(Application::APP_ID . '.page.manifest'),
            'icon' => $this->url->linkToRoute(Application::APP_ID . '.page.icon', ['kind' => 'apple', 'size' => 180]),
            'primary' => $primary, 'primaryText' => $primaryText,
            'token' => \OCP\Util::callRegister(),
            'action' => $this->request->getRequestUri(),
            'ncLogin' => $this->url->linkToRoute('core.login.showLoginForm', ['redirect_url' => $this->url->linkToRoute(Application::APP_ID . '.page.app')]),
            'loginUrl' => $this->url->linkToRoute(Application::APP_ID . '.access.login'),
        ] + $extra + ['error' => '', 'login' => '', 'name' => ''], TemplateResponse::RENDER_AS_BLANK);
        $r->setStatus($status);
        return $r;
    }

    private function toApp(?array $cookie): RedirectResponse {
        $r = new RedirectResponse($this->url->linkToRoute(Application::APP_ID . '.page.app'));
        if ($cookie) {
            $r->addCookie(AccessService::COOKIE, $cookie['value'], $cookie['expires'], 'Lax');
        } else {
            $r->invalidateCookie(AccessService::COOKIE);
        }
        return $r;
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function login(): Response {
        if ($this->access->uid() !== '') {
            return new RedirectResponse($this->url->linkToRoute(Application::APP_ID . '.page.app'));
        }
        return $this->page('login');
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'dienstplan_login')]
    public function doLogin(string $user = '', string $password = '', string $remember = ''): Response {
        $res = $this->access->login($user, $password, $remember !== '');
        if ($res === null) {
            $r = $this->page('login', ['error' => 'Benutzername oder Passwort stimmt nicht.', 'login' => $user], 403);
            $r->throttle(['user' => AccessService::normalizeLogin($user)]);
            return $r;
        }
        return $this->toApp($res['cookie']);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'dienstplan_invite')]
    public function invite(string $token): Response {
        $row = $this->access->invited($token);
        if (!$row) {
            $r = $this->page('expired', [], 404);
            $r->throttle();
            return $r;
        }
        return $this->page('invite', ['login' => $row['login'], 'name' => $row['name']]);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'dienstplan_invite')]
    public function doInvite(string $token, string $password = '', string $password2 = '', string $remember = ''): Response {
        $row = $this->access->invited($token);
        if (!$row) {
            $r = $this->page('expired', [], 404);
            $r->throttle();
            return $r;
        }
        if ($password !== $password2) {
            return $this->page('invite', ['login' => $row['login'], 'name' => $row['name'], 'error' => 'Die beiden Passwörter stimmen nicht überein.'], 400);
        }
        $res = $this->access->acceptInvite($token, $password, $remember !== '');
        if (is_string($res)) {
            return $this->page('invite', ['login' => $row['login'], 'name' => $row['name'], 'error' => $res], 400);
        }
        return $this->toApp($res['cookie']);
    }

    #[PublicPage]
    public function logout(): Response {
        $this->access->logout();
        $r = new RedirectResponse($this->url->linkToRoute(Application::APP_ID . '.access.login'));
        $r->invalidateCookie(AccessService::COOKIE);
        return $r;
    }
}
