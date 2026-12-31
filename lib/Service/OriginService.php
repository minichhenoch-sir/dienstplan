<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** Woher kommt eine Einteilung und warum? Gespeichert je Platz (dp_assign.origin/reason/set_by/set_at). */
class OriginService {
    public const LABELS = [
        'hand' => 'von Hand gesetzt',
        'turn' => 'feste Reihenfolge',
        'fair' => 'gleichmäßig verteilt',
        'rhythm' => 'Rhythmus',
        'sub' => 'Ersatz',
        'rise' => 'aufgerückt',
        'week' => 'ganze Woche',
        'swap' => 'automatisch getauscht',
        'member' => 'Tausch unter Mitgliedern',
        'reserve' => 'Reserve',
        'spread' => 'umverteilt',
    ];

    /** @param ?array $i wie Store::origins() @param bool $manual von Hand gesetzt @param bool $due laut gemerkter Reihenfolge dran */
    public static function label(?array $i, bool $manual, bool $due = false): string {
        return self::LABELS[$i['origin'] ?? ''] ?? ($manual ? self::LABELS['hand'] : ($due ? self::LABELS['turn'] : 'von der App eingeteilt'));
    }

    public static function reason(?array $i, bool $manual, bool $due = false): string {
        if ($i !== null && $i['origin'] !== '') {
            return $i['reason'];
        }
        return $manual ? '' : ($due ? 'War laut Reihenfolge dran.' : 'Vor Version 1.13.0 eingeteilt, der Grund wurde noch nicht gespeichert.');
    }
}
