<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/**
 * Was darf eine Person am selben Termin zusammen übernehmen? Eine Regel verbindet zwei Seiten; jede Seite ist ein ganzer
 * Dienst (Platz 0) oder ein Platz eines Dienstes (Nummer des ersten Platzes dieser Aufgabe, siehe Store::kinds()).
 * mode: 'need' = nur wenn sonst niemand kann · 'together' = möglichst dieselbe Person.
 */
class Combine {
    /** @var array<int,array{a:array{0:int,1:int},b:array{0:int,1:int},mode:string}> */
    private array $rules = [];
    /** @var array<int,int[]> Dienst => Aufgabe je Platz */
    private array $kind = [];

    /**
     * @param array $rules wie gespeichert; auch das alte Format [Dienst, Dienst]
     * @param array<int,array> $services id => Dienst (mit 'kind')
     */
    public function __construct(array $rules = [], array $services = []) {
        foreach ($services as $id => $s) {
            $this->kind[(int)$id] = array_values($s['kind'] ?? [1]);
        }
        foreach ($rules as $r) {
            $r = self::normal($r);
            if (!$r || !$this->known($r['a']) || !$this->known($r['b'])) {
                continue;
            }
            // im selben Dienst nur zwei verschiedene Plätze
            if ($r['a'][0] === $r['b'][0] && (!$r['a'][1] || !$r['b'][1] || $r['a'][1] === $r['b'][1])) {
                continue;
            }
            $this->rules[json_encode([$r['a'], $r['b']])] = $r;
        }
        $this->rules = array_values($this->rules);
    }

    /** Eine Regel in einheitlicher Form (kleinere Nummer zuerst); null = unbrauchbar */
    private static function normal($r): ?array {
        if (!is_array($r)) {
            return null;
        }
        if (isset($r[0], $r[1]) && !is_array($r[0]) && !is_array($r[1])) {
            $r = ['a' => [$r[0], 0], 'b' => [$r[1], 0]]; // bis 1.10.2: zwei ganze Dienste
        }
        if (!is_array($r['a'] ?? null) || !is_array($r['b'] ?? null)) {
            return null;
        }
        $a = [(int)($r['a'][0] ?? 0), (int)($r['a'][1] ?? 0)];
        $b = [(int)($r['b'][0] ?? 0), (int)($r['b'][1] ?? 0)];
        return ['a' => min($a, $b), 'b' => max($a, $b), 'mode' => ($r['mode'] ?? '') === 'together' ? 'together' : 'need'];
    }

    private function known(array $side): bool {
        return isset($this->kind[$side[0]]) && ($side[1] === 0 || in_array($side[1], $this->kind[$side[0]], true));
    }

    public function rules(): array {
        return $this->rules;
    }

    public function isEmpty(): bool {
        return !$this->rules;
    }

    private function hits(array $side, int $sid, int $pos): bool {
        return $side[0] === $sid && ($side[1] === 0 || $side[1] === ($this->kind[$sid][$pos - 1] ?? 0));
    }

    /** '' = nicht erlaubt, sonst 'need' oder 'together' (Platz $pos1 in Dienst $s1 und Platz $pos2 in Dienst $s2, selber Termin) */
    public function mode(int $s1, int $pos1, int $s2, int $pos2): string {
        if ($s1 === $s2 && ($this->kind[$s1][$pos1 - 1] ?? $pos1) === ($this->kind[$s2][$pos2 - 1] ?? $pos2)) {
            return ''; // zweimal dieselbe Aufgabe geht nie
        }
        $out = '';
        foreach ($this->rules as $r) {
            if (($this->hits($r['a'], $s1, $pos1) && $this->hits($r['b'], $s2, $pos2)) || ($this->hits($r['a'], $s2, $pos2) && $this->hits($r['b'], $s1, $pos1))) {
                if ($r['mode'] === 'together') {
                    return 'together';
                }
                $out = 'need';
            }
        }
        return $out;
    }

    /** Plätze eines Dienstes, die eine Person zusammen übernehmen darf – nur „möglichst zusammen“ oder ($all) alle. @return array<int,array{0:int,1:int}> */
    public function within(int $sid, bool $all = false): array {
        $out = [];
        foreach ($this->rules as $r) {
            if (($all || $r['mode'] === 'together') && $r['a'][0] === $sid && $r['b'][0] === $sid) {
                $out[] = [$r['a'][1], $r['b'][1]];
            }
        }
        return $out;
    }

    /**
     * Plätze eines Dienstes wurden umgebaut: Regeln auf die neuen Nummern umstellen, Regeln zu weggefallenen Plätzen entfallen.
     * @param int[] $oldKind @param int[] $newKind @param int[] $from je neuem Platz die bisherige Nummer (0 = neu)
     */
    public static function remap(array $rules, int $sid, array $oldKind, array $newKind, array $from): array {
        $map = [];
        foreach ($from as $i => $old) {
            if ($old > 0 && isset($oldKind[$old - 1])) {
                $map[$oldKind[$old - 1]] ??= $newKind[$i];
            }
        }
        $out = [];
        foreach ($rules as $r) {
            if (!($r = self::normal($r))) {
                continue;
            }
            foreach (['a', 'b'] as $k) {
                if ($r[$k][0] === $sid && $r[$k][1] > 0) {
                    if (!isset($map[$r[$k][1]])) {
                        continue 2;
                    }
                    $r[$k][1] = $map[$r[$k][1]];
                }
            }
            $out[] = self::normal($r);
        }
        return $out;
    }
}
