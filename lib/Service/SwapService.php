<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * Tauschen und Abgeben von Diensten (ein Platz = Termin + Dienst + Platznummer).
 * - ask:   A bittet B, seinen Dienst zu übernehmen (B stimmt zu)
 * - trade: A bietet B einen Tausch an (A übernimmt dafür einen Dienst von B)
 * - open:  A kann nicht – der Platz wird frei. Hat der Dienst eine Reserveliste, wird einer nach dem anderen gefragt (to = wer
 *          gerade gefragt ist); erst wenn niemand zusagt (oder ohne Reserve) kann jedes passende Mitglied übernehmen
 */
class SwapService {
    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private PlanService $plan,
        private CalendarService $calendar,
        private NotifyService $notify,
        private ChangeService $changes,
        private CastService $cast,
    ) {
    }

    private function name(?string $uid): string {
        return $uid ? $this->settings->displayName($uid) : '';
    }

    private static function inList(array $slot, array $list): bool {
        return in_array($slot, $list, true);
    }

    /**
     * Was spricht dagegen, dass $uid den Platz übernimmt?
     * @param array $ignore Plätze, die im selben Vorgang frei werden: [[eventId, serviceId, pos], …]
     * @return string[]
     */
    public function problems(string $uid, array $ev, int $sid, int $pos, array $ignore = []): array {
        $group = $this->plan->weekGroup($ev, $sid);
        if (count($group) <= 1) {
            return $this->problemsOne($uid, $ev, $sid, $pos, $ignore);
        }
        // Wochendienst: die Person übernimmt alle Termine der Woche – alle prüfen
        foreach ($group as $g) {
            $ignore[] = [$g['id'], $sid, $pos];
        }
        foreach ($group as $g) {
            if ($p = $this->problemsOne($uid, $g, $sid, $pos, $ignore)) {
                return array_map(fn ($x) => $x . ' (' . (new \DateTimeImmutable('@' . $g['start']))->setTimezone($this->settings->timezone())->format('d.m.') . ')', $p);
            }
        }
        return [];
    }

    /** Platz setzen – bei Wochendiensten für alle Termine der Woche, die noch dieselbe Person haben. */
    private function setSlot(int $eventId, int $sid, int $pos, ?string $uid, string $origin = 'member', string $reason = '', string $by = ''): void {
        $ev = $this->store->event($eventId);
        $before = $this->assigned($eventId, $sid, $pos);
        foreach ($ev ? $this->plan->weekGroup($ev, $sid) : [] as $g) {
            if ($g['id'] === $eventId || $this->assigned($g['id'], $sid, $pos) === $before) {
                $this->store->setAssignment($g['id'], $sid, $pos, $uid, false, $origin, $reason, $by);
            }
        }
        if (!$ev) {
            $this->store->setAssignment($eventId, $sid, $pos, $uid, false, $origin, $reason, $by);
        }
    }

    /** Die Beteiligten wissen durch den Tausch schon Bescheid – nicht noch einmal als Änderung melden. */
    private function settle(array $uids, int $eventId, int $sid): void {
        $ev = $this->store->event($eventId);
        $ids = $ev ? array_column($this->plan->weekGroup($ev, $sid), 'id') : [$eventId];
        foreach ($uids as $u) {
            $this->changes->settle($u, $ids);
        }
    }

    private function problemsOne(string $uid, array $ev, int $sid, int $pos, array $ignore = []): array {
        $members = $this->teams->members($sid);
        $svc = $this->teams->service($sid);
        if (!$svc || !array_key_exists($sid, $ev['svc'])) {
            return ['Dieser Dienst wird bei dem Termin nicht gebraucht.'];
        }
        if (!isset($members[$uid])) {
            return [$this->name($uid) . ' gehört nicht zum Dienst „' . $svc['name'] . '“.'];
        }
        if (!$members[$uid]['active'] && $members[$uid]['reserve'] === null) {
            return [$this->name($uid) . ' wird zurzeit nicht eingeteilt.'];
        }
        if (!$this->teams->memberAt($uid, $sid, $ev)) {
            return [$this->name($uid) . ' ist an diesem Tag nicht (mehr) dabei.'];
        }
        if ($ev['cancelled']) {
            return ['Der Termin ist abgesagt.'];
        }
        $p = [];
        $avail = new Availability($this->store->absences($uid), $this->settings->timezone(),
            $this->calendar->busy([$uid], $ev['start'] - 3600, $ev['end'] + 3600), $this->cast->busy($ev['start'] - 3600, $ev['end'] + 3600));
        if ($b = $avail->blockingFor($uid, $ev)) {
            $p[] = isset($b['cast']) ? $this->name($uid) . ' ' . $b['cast'] . '.' : $this->name($uid) . (!empty($b['calendar']) ? ' hat laut Kalender einen anderen Termin.' : ' ist abgemeldet' . ($b['note'] ? ' (' . $b['note'] . ')' : '') . '.');
        }
        // anderer Dienst zur selben Zeit (auch ein anderer Dienst desselben Termins)
        $near = $this->store->events($ev['start'] - 86400, $ev['end'] + 86400);
        $na = $this->store->assignments(array_column($near, 'id'));
        foreach ($near as $o) {
            if ($o['cancelled'] || $o['start'] >= $ev['end'] || $o['end'] <= $ev['start'] || $o['allweek'] !== !empty($ev['allweek'])) {
                continue;
            }
            foreach ($na[$o['id']] ?? [] as $osid => $a) {
                foreach ($a as $op => $ou) {
                    if ($o['id'] === $ev['id'] && $this->teams->combine()->mode((int)$osid, (int)$op, $sid, $pos) !== '') {
                        continue; // diese beiden Plätze darf eine Person zusammen übernehmen
                    }
                    if ($ou === $uid && !self::inList([$o['id'], $osid, $op], $ignore) && !($o['id'] === $ev['id'] && $osid === $sid && $op === $pos)) {
                        $p[] = $this->name($uid) . ' hat zur selben Zeit schon einen Dienst.';
                        break 3;
                    }
                }
            }
        }
        // Regeln mit den anderen Plätzen dieses Dienstes
        $set = $na[$ev['id']][$sid] ?? ($this->store->assignments([$ev['id']])[$ev['id']][$sid] ?? []);
        foreach (array_keys($set) as $op) {
            if (self::inList([$ev['id'], $sid, $op], $ignore)) {
                unset($set[$op]);
            }
        }
        $set[$pos] = $uid;
        $people = $this->teams->usableMembers($sid);
        $checker = new Planner($svc, $people, $this->store->pairs($sid), new Availability([], $this->settings->timezone()), new PlanContext($this->teams->combine()));
        foreach ($checker->ruleViolations($set, fn ($u) => $this->name($u)) as $v) {
            $p[] = $v;
        }
        return $p;
    }

    private function assigned(int $eventId, int $sid, int $pos): ?string {
        return $this->store->slot($eventId, $sid, $pos);
    }

    /** Tausch zwischen zwei verschiedenen Plätzen desselben Dienstes, obwohl dessen Plätze fest sind? */
    private function placeMismatch(int $sid, int $pos, int $osid, int $op): bool {
        if ($sid !== $osid || $pos === $op) {
            return false;
        }
        $svc = $this->teams->service($sid);
        return !empty($svc['fixedPositions']) && ($svc['kind'][$pos - 1] ?? 0) !== ($svc['kind'][$op - 1] ?? -1);
    }

    /** Möglichkeiten für A, einen eigenen Dienst abzugeben bzw. zu tauschen. */
    public function options(string $uidA, int $eventId, int $sid, int $pos): array {
        $ev = $this->store->event($eventId);
        if (!$ev || $this->assigned($eventId, $sid, $pos) !== $uidA) {
            return [];
        }
        $out = [];
        $future = array_filter($this->store->eventsOverlapping(time(), time() + 120 * 86400), fn ($e) => !$e['cancelled'] && $e['id'] !== $eventId);
        $fa = $this->store->assignments(array_column($future, 'id'));
        foreach ($this->teams->members($sid) as $uid => $m) {
            $uid = (string)$uid;
            if ($uid === $uidA || !empty($m['external'])) {
                continue; // Personen ohne Konto können Anfragen nicht beantworten
            }
            $prob = $this->problems($uid, $ev, $sid, $pos, [[$eventId, $sid, $pos]]);
            $trades = [];
            if (!$prob) {
                foreach ($future as $o) {
                    foreach ($fa[$o['id']] ?? [] as $osid => $a) {
                        if (empty($o['svc'][$osid])) {
                            continue; // nur freigegebene Dienste tauschen
                        }
                        foreach ($a as $op => $ou) {
                            // A übernimmt dafür B's Dienst (bei festen Plätzen nur derselbe Platz)
                            if ($ou === $uid && !$this->placeMismatch($sid, $pos, $osid, $op) && !$this->problems($uidA, $o, $osid, $op, [[$o['id'], $osid, $op], [$eventId, $sid, $pos]])) {
                                $trades[] = ['eventId' => $o['id'], 'serviceId' => $osid, 'position' => $op, 'title' => $o['title'], 'start' => $o['start'], 'label' => $this->teams->slotLabel($osid, $op)];
                            }
                        }
                    }
                }
            }
            $out[] = ['uid' => $uid, 'name' => $m['name'], 'problems' => $prob, 'trades' => $trades];
        }
        usort($out, fn ($a, $b) => count($a['problems']) <=> count($b['problems']) ?: strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** @throws \InvalidArgumentException */
    public function request(string $actor, int $eventId, int $sid, int $pos, string $kind, ?string $to, ?int $otherEvent, ?int $otherSid, ?int $otherPos, ?string $note): array {
        $ev = $this->store->event($eventId);
        if (!$ev || empty($ev['svc'][$sid]) || $ev['cancelled']) {
            throw new \InvalidArgumentException('Dieser Dienst ist nicht freigegeben.');
        }
        if ($ev['end'] < time()) {
            throw new \InvalidArgumentException('Der Termin ist schon vorbei.');
        }
        $manager = $this->teams->canManage($actor, $sid);
        $from = $this->assigned($eventId, $sid, $pos);
        if ($from === null || ($from !== $actor && !$manager)) {
            throw new \InvalidArgumentException('Das ist nicht dein Dienst.');
        }
        foreach ($this->store->openSwapsForSlot($eventId, $sid, $pos) as $s) {
            if ($s['kind'] === 'open' || $s['to'] === $to) {
                throw new \InvalidArgumentException('Für diesen Dienst gibt es schon eine offene Anfrage.');
            }
        }
        if ($to !== null && Settings::isExternal($to)) {
            throw new \InvalidArgumentException('Personen ohne Nextcloud-Konto können keine Anfrage beantworten – bitte von Verantwortlichen direkt einteilen lassen.');
        }
        $slot = $this->notify->slot($ev, $sid, $pos);
        if ($kind === 'open') {
            $this->setSlot($eventId, $sid, $pos, null);
            $id = $this->store->addSwap(['eventId' => $eventId, 'serviceId' => $sid, 'position' => $pos, 'from' => $from, 'to' => null,
                'otherEventId' => null, 'otherServiceId' => null, 'otherPosition' => null, 'kind' => 'open', 'note' => $note]);
            if ($actor === $from) {
                $this->settle([$from], $eventId, $sid);
            }
            $this->plan->syncCalendars();
            $this->askNext($this->store->swap($id), 'Abgegeben von ' . $this->name($from) . '.', [$from, $actor]);
            return $this->store->swap($id);
        }
        if (!$to || $to === $from) {
            throw new \InvalidArgumentException('Bitte eine Person wählen.');
        }
        if ($prob = $this->problems($to, $ev, $sid, $pos, [[$eventId, $sid, $pos]])) {
            throw new \InvalidArgumentException(implode(' ', $prob));
        }
        if ($kind === 'trade') {
            $o = $otherEvent ? $this->store->event($otherEvent) : null;
            if (!$o || !$otherSid || !$otherPos || $this->assigned($otherEvent, $otherSid, $otherPos) !== $to) {
                throw new \InvalidArgumentException('Dieser Dienst gehört nicht der gewählten Person.');
            }
            if ($this->placeMismatch($sid, $pos, $otherSid, $otherPos)) {
                throw new \InvalidArgumentException('Bei diesem Dienst sind die Plätze fest – tauschen nur gegen denselben Platz.');
            }
            if ($prob = $this->problems($from, $o, $otherSid, $otherPos, [[$otherEvent, $otherSid, $otherPos], [$eventId, $sid, $pos]])) {
                throw new \InvalidArgumentException(implode(' ', $prob));
            }
        } else {
            $kind = 'ask';
            $otherEvent = $otherSid = $otherPos = null;
        }
        $id = $this->store->addSwap(['eventId' => $eventId, 'serviceId' => $sid, 'position' => $pos, 'from' => $from, 'to' => $to,
            'otherEventId' => $otherEvent, 'otherServiceId' => $otherSid, 'otherPosition' => $otherPos, 'kind' => $kind, 'note' => $note]);
        $text = $kind === 'trade'
            ? $this->name($from) . ' möchte mit dir tauschen: ' . $slot
            : $this->name($from) . ' fragt, ob du übernimmst: ' . $slot;
        $long = ($kind === 'trade' ? 'Dafür übernimmt ' . $this->name($from) . ' deinen Dienst: ' . $this->notify->slot($this->store->event($otherEvent), $otherSid, $otherPos) . "\n" : '')
            . ($note ? '„' . $note . '“' . "\n" : '') . 'Bitte im Dienstplan annehmen oder ablehnen.';
        $this->notify->send($to, 'request', $text, $long, 'swap', (string)$id);
        return $this->store->swap($id);
    }

    /** Kann die Person selbst im Dienstplan antworten? (Konto oder benutzbarer Dienstplan-Zugang) */
    public function canAnswer(string $uid): bool {
        $p = $this->settings->person($uid);
        return !Settings::isExternal($uid) || ($p && $p['login'] && $p['hasPassword'] && !$p['loginOff']);
    }

    /**
     * Abgegebener Dienst: den Nächsten auf der Reserveliste fragen, der kann. Ist niemand mehr übrig, erfahren es alle Passenden.
     * @param string $why was gerade passiert ist @param string[] $know wissen es schon
     */
    private function askNext(array $s, string $why, array $know = []): void {
        $ev = $this->store->event($s['eventId']);
        if (!$ev) {
            return;
        }
        [$sid, $pos, $id] = [$s['serviceId'], $s['position'], (string)$s['id']];
        $text = 'Ersatz gesucht: ' . $this->notify->slot($ev, $sid, $pos);
        $note = $s['note'] ? "\n„" . $s['note'] . '“' : '';
        $asked = $s['asked'];
        $list = $this->teams->reserves($sid);
        foreach ($list as $u) {
            if ($u === $s['from'] || in_array($u, $asked, true) || $this->problems($u, $ev, $sid, $pos)) {
                continue;
            }
            $asked[] = $u;
            if (!$this->store->askSwap($s['id'], $s['to'], $u, $asked)) {
                return; // inzwischen erledigt oder weitergefragt
            }
            $can = $this->canAnswer($u);
            $this->notify->send($u, 'request', 'Du bist Reserve. Kannst du einspringen? ' . $this->notify->slot($ev, $sid, $pos), 'Abgegeben von ' . $this->name($s['from']) . '.' . $note . "\n"
                . ($can ? 'Bitte im Dienstplan annehmen oder ablehnen.' : 'Bitte gib den Verantwortlichen Bescheid.'), 'swap', $id);
            $this->notify->toManagers($sid, 'open', $text, $why . $note . "\nGefragt ist jetzt: " . $this->name($u) . ' (Reserve).'
                . ($can ? '' : ' Die Person kann nicht selbst antworten. Bitte fragen und die Antwort unter „Anfragen“ eintragen.'), array_merge($know, [$u]));
            return;
        }
        if (!$this->store->askSwap($s['id'], $s['to'], null, $asked)) {
            return;
        }
        $sent = array_merge($know, [$s['from']]);
        foreach (TeamService::uids($this->teams->members($sid)) as $uid) {
            // wer als Reserve schon abgesagt hat, wird nicht noch einmal gefragt
            if (!in_array($uid, $sent, true) && !in_array($uid, $asked, true) && !$this->problems($uid, $ev, $sid, $pos)) {
                $this->notify->send($uid, 'open', $text . ' – kannst du übernehmen?', $why . $note, 'swap', $id);
                $sent[] = $uid;
            }
        }
        $this->notify->toManagers($sid, 'open', $text, $why . $note . ($list ? "\nVon der Reserve kann niemand – jetzt sind alle Passenden gefragt." : ''), $sent);
    }

    /** B nimmt an / lehnt ab. Bei der Reserve dürfen auch Verantwortliche die Antwort eintragen (z. B. nach einem Anruf). */
    public function answer(string $actor, int $id, bool $accept): array {
        $s = $this->store->swap($id);
        if ($s && $s['kind'] === 'open' && $s['status'] === 'open' && $s['to'] !== null && ($s['to'] === $actor || $this->teams->canManage($actor, $s['serviceId']))) {
            if ($accept) {
                return $this->fill($s, $s['to'], $actor);
            }
            $this->notify->dismiss('swap', (string)$id, $s['to']);
            $this->askNext($s, $this->name($s['to']) . ' (Reserve) kann nicht.', [$actor]);
            return $this->store->swap($id);
        }
        if (!$s || $s['status'] !== 'open' || $s['to'] !== $actor) {
            throw new \InvalidArgumentException('Diese Anfrage ist nicht (mehr) offen.');
        }
        $this->notify->dismiss('swap', (string)$id, $actor);
        $ev = $this->store->event($s['eventId']);
        if (!$accept) {
            $this->store->closeSwap($id, 'declined', $actor);
            if ($ev) {
                $this->notify->send($s['from'], 'answer', $this->name($actor) . ' hat abgelehnt: ' . $this->notify->slot($ev, $s['serviceId'], $s['position']));
            }
            return $this->store->swap($id);
        }
        if (!$ev || $this->assigned($s['eventId'], $s['serviceId'], $s['position']) !== $s['from']) {
            $this->store->closeSwap($id, 'void', $actor);
            throw new \InvalidArgumentException('Der Dienst hat sich inzwischen geändert – Anfrage ist hinfällig.');
        }
        if ($ev['end'] < time()) {
            throw new \InvalidArgumentException('Der Termin ist schon vorbei.');
        }
        $ignore = [[$s['eventId'], $s['serviceId'], $s['position']]];
        if ($s['kind'] === 'trade') {
            $ignore[] = [$s['otherEventId'], $s['otherServiceId'], $s['otherPosition']];
            if ($this->assigned($s['otherEventId'], $s['otherServiceId'], $s['otherPosition']) !== $s['to']) {
                $this->store->closeSwap($id, 'void', $actor);
                throw new \InvalidArgumentException('Dein Dienst hat sich inzwischen geändert – Anfrage ist hinfällig.');
            }
        }
        if ($prob = $this->problems($s['to'], $ev, $s['serviceId'], $s['position'], $ignore)) {
            throw new \InvalidArgumentException(implode(' ', $prob));
        }
        if ($s['kind'] === 'trade') {
            $o = $this->store->event($s['otherEventId']);
            if ($prob = $this->problems($s['from'], $o, $s['otherServiceId'], $s['otherPosition'], $ignore)) {
                throw new \InvalidArgumentException(implode(' ', $prob));
            }
        }
        if (!$this->store->claimSwap($id, 'done', $actor)) {
            throw new \InvalidArgumentException('Diese Anfrage ist nicht (mehr) offen.');
        }
        if ($s['kind'] === 'trade') {
            $this->setSlot($s['otherEventId'], $s['otherServiceId'], $s['otherPosition'], $s['from'], 'member', 'Getauscht mit ' . $this->name($s['to']) . '.', $actor);
        }
        $this->setSlot($s['eventId'], $s['serviceId'], $s['position'], $s['to'], 'member', ($s['kind'] === 'trade' ? 'Getauscht mit ' : 'Übernommen von ') . $this->name($s['from']) . '.', $actor);
        $this->closeOthers($s['eventId'], $s['serviceId'], $s['position'], $id, $actor);
        $this->settle([$s['from'], $s['to']], $s['eventId'], $s['serviceId']);
        if ($s['kind'] === 'trade') {
            $this->settle([$s['from'], $s['to']], $s['otherEventId'], $s['otherServiceId']);
        }
        $this->plan->syncCalendars();
        $slot = $this->notify->slot($ev, $s['serviceId'], $s['position']);
        $text = $this->name($actor) . ($s['kind'] === 'trade' ? ' hat dem Tausch zugestimmt: ' : ' übernimmt: ') . $slot;
        $long = $s['kind'] === 'trade' ? 'Im Gegenzug: ' . $this->name($s['from']) . ' – ' . $this->notify->slot($this->store->event($s['otherEventId']), $s['otherServiceId'], $s['otherPosition']) : '';
        $this->notify->send($s['from'], 'answer', $text, $long);
        $this->notify->toManagers($s['serviceId'], 'answer', $this->name($s['from']) . ' → ' . $this->name($actor) . ': ' . $slot, $long, [$s['from'], $actor]);
        return $this->store->swap($id);
    }

    /** Offenen (abgegebenen) Dienst übernehmen. */
    public function take(string $actor, int $id): array {
        $s = $this->store->swap($id);
        if (!$s || $s['status'] !== 'open' || $s['kind'] !== 'open') {
            throw new \InvalidArgumentException('Dieser Dienst ist nicht mehr offen.');
        }
        if ($s['to'] !== null && $s['to'] !== $actor) {
            throw new \InvalidArgumentException('Gerade ist ' . $this->name($s['to']) . ' (Reserve) gefragt. Erst wenn von der Reserve niemand kann, können andere übernehmen.');
        }
        if ($actor === $s['from']) {
            throw new \InvalidArgumentException('Du hast diesen Dienst selbst abgegeben – „Zurückziehen“ nutzen.');
        }
        return $this->fill($s, $actor, $actor);
    }

    /** $uid übernimmt den abgegebenen Dienst; eingetragen von $actor. */
    private function fill(array $s, string $uid, string $actor): array {
        $id = $s['id'];
        if ($this->assigned($s['eventId'], $s['serviceId'], $s['position']) !== null) {
            $this->store->closeSwap($id, 'void', $actor);
            throw new \InvalidArgumentException('Der Platz ist inzwischen besetzt.');
        }
        $ev = $this->store->event($s['eventId']);
        if (!$ev || $ev['end'] < time()) {
            throw new \InvalidArgumentException('Der Termin ist schon vorbei.');
        }
        if ($prob = $this->problems($uid, $ev, $s['serviceId'], $s['position'])) {
            throw new \InvalidArgumentException(implode(' ', $prob));
        }
        if (!$this->store->claimSwap($id, 'done', $uid)) {
            throw new \InvalidArgumentException('Jemand anders war schneller – dieser Dienst ist schon vergeben.');
        }
        $reserve = $s['to'] === $uid;
        $this->setSlot($s['eventId'], $s['serviceId'], $s['position'], $uid, $reserve ? 'reserve' : 'member', ($reserve ? 'Als Reserve eingesprungen für ' : 'Übernommen von ') . $this->name($s['from']) . '.', $actor);
        // wer selbst zugesagt hat, weiß Bescheid; hat es jemand anders eingetragen, bleibt es als Änderung zum Mitteilen offen
        $this->settle($actor === $uid ? [$s['from'], $uid] : [$s['from']], $s['eventId'], $s['serviceId']);
        $this->plan->syncCalendars();
        $this->notify->dismiss('swap', (string)$id);
        $text = $this->name($uid) . ($reserve ? ' (Reserve)' : '') . ' übernimmt: ' . $this->notify->slot($ev, $s['serviceId'], $s['position']);
        $this->notify->send($s['from'], 'taken', $text);
        $this->notify->toManagers($s['serviceId'], 'taken', $text, 'Abgegeben von ' . $this->name($s['from']) . '.', [$s['from'], $uid, $actor]);
        return $this->store->swap($id);
    }

    /** Anfrage zurückziehen (abgegebener Dienst geht zurück, falls noch frei). */
    public function cancel(string $actor, int $id): array {
        $s = $this->store->swap($id);
        if (!$s || $s['status'] !== 'open' || ($s['from'] !== $actor && !$this->teams->canManage($actor, $s['serviceId']))) {
            throw new \InvalidArgumentException('Diese Anfrage kann nicht zurückgezogen werden.');
        }
        if (!$this->store->claimSwap($id, 'cancelled', $actor)) {
            throw new \InvalidArgumentException('Diese Anfrage ist nicht (mehr) offen.');
        }
        if ($s['kind'] === 'open' && $this->assigned($s['eventId'], $s['serviceId'], $s['position']) === null) {
            $this->setSlot($s['eventId'], $s['serviceId'], $s['position'], $s['from'], 'member', 'Abgabe zurückgezogen.', $actor);
            if ($actor === $s['from']) {
                $this->settle([$actor], $s['eventId'], $s['serviceId']);
            }
            $this->plan->syncCalendars();
        }
        $this->notify->dismiss('swap', (string)$id);
        return $this->store->swap($id);
    }

    /** Wenn ein Verantwortlicher einen Platz direkt umbesetzt, werden offene Anfragen dazu hinfällig. */
    public function slotChangedByManager(int $eventId, int $sid, int $pos, string $actor): void {
        foreach ($this->store->openSwapsForSlot($eventId, $sid, $pos) as $s) {
            $this->store->closeSwap($s['id'], 'void', $actor);
        }
    }

    private function closeOthers(int $eventId, int $sid, int $pos, int $except, string $actor): void {
        foreach ($this->store->openSwapsForSlot($eventId, $sid, $pos) as $s) {
            if ($s['id'] !== $except) {
                $this->store->closeSwap($s['id'], 'void', $actor);
            }
        }
    }

    /** Übersicht für eine Person (und für Verantwortliche ihrer Dienste). */
    public function overview(string $uid): array {
        $list = $this->store->swaps(time() - 14 * 86400);
        $ids = array_unique(array_filter(array_merge(array_column($list, 'eventId'), array_column($list, 'otherEventId'))));
        $events = [];
        $full = [];
        foreach ($ids as $id) {
            if ($e = $this->store->event((int)$id)) {
                $full[$id] = $e;
                $events[$id] = ['id' => $e['id'], 'title' => $e['title'], 'start' => $e['start'], 'end' => $e['end']];
            }
        }
        $deco = function ($s) use ($events) {
            $s['event'] = $events[$s['eventId']] ?? null;
            $s['otherEvent'] = $s['otherEventId'] ? ($events[$s['otherEventId']] ?? null) : null;
            $s['fromName'] = $this->name($s['from']);
            $s['toName'] = $this->name($s['to']);
            $s['decidedByName'] = $this->name($s['decidedBy']);
            $s['label'] = $this->teams->slotLabel($s['serviceId'], $s['position']);
            $s['toCanAnswer'] = $s['to'] === null || $this->canAnswer($s['to']);
            $s['otherLabel'] = $s['otherServiceId'] ? $this->teams->slotLabel($s['otherServiceId'], (int)$s['otherPosition']) : null;
            return $s;
        };
        $list = array_values(array_filter(array_map($deco, $list), fn ($s) => $s['event'] !== null && $this->teams->service($s['serviceId'])));
        $now = time();
        $openForMe = [];
        foreach ($list as $s) {
            if ($s['kind'] === 'open' && $s['status'] === 'open' && $s['to'] === null && $s['from'] !== $uid && $s['event']['end'] > $now && $this->teams->isMember($uid, $s['serviceId'])) {
                $s['problems'] = $this->problems($uid, $full[$s['eventId']], $s['serviceId'], $s['position']);
                $openForMe[] = $s;
            }
        }
        $managed = array_flip($this->teams->managedServices($uid));
        return [
            'incoming' => array_values(array_filter($list, fn ($s) => $s['status'] === 'open' && $s['to'] === $uid)),
            'outgoing' => array_values(array_filter($list, fn ($s) => $s['status'] === 'open' && $s['from'] === $uid)),
            'openSlots' => $openForMe,
            'all' => array_values(array_filter($list, fn ($s) => isset($managed[$s['serviceId']]))),
        ];
    }
}
