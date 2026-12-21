<?php

/**
 * "Dreh den Nils" — Glücksrad in der Spieltags-Zusammenfassung. Wer für einen Spieltag mehr als 1 Lukate für seine
 * Einträge bekommen hat (Buchung entries:{matchday_id}), darf in der Zusammenfassung einmal am Rad drehen: das Feld
 * vervielfacht diesen Betrag (×0,75 bis ×3), die Differenz wird sofort gebucht (lukaten_transaction source 'wheel',
 * Schlüssel wheel:{matchday_id}). Standardmäßig aus — ein Admin schaltet das Rad je Spieltag und Liga frei
 * (Tabelle matchday_wheel, Schalter auf /daten/ratings).
 *
 * Gedreht wird nur hier (random_int über die Felder). Je Manager und Spieltag höchstens ein Dreh
 * (matchday_wheel_spin, UNIQUE) — auch wer in mehreren Ligen spielt: die Lukaten für Einträge stehen nur in der
 * Zusammenfassung der ersten Liga (MatchdaySummaryTrait::createMatchdaySummaries()), also nur dort das Rad.
 * Wer die Zusammenfassung schließt, ohne zu drehen, kann über die Benachrichtigung zum Spieltag später noch drehen.
 */
trait MatchdayWheelTrait
{
    /** Felder des Rads und Bedingungen — hier an einer Stelle. */
    protected function matchdayWheelConfig(): array
    {
        return [
            // 10 Felder im Uhrzeigersinn: 5× ×1, 3× ×2, 1× ×3, 1× ×0,75 — Erwartungswert ×1,475.
            // ×3 und ×0,75 nicht nebeneinander, die ×2 verteilt.
            'segments' => [1, 2, 1, 3, 1, 2, 1, 0.75, 1, 2],
            'min_base' => 2, // drehen nur, wer mehr als 1 Lukate für Einträge bekommen hat
        ];
    }

    private ?bool $matchdayWheelReadyCache = null;

    /** Tabellen vorhanden? (Migration 2026-12-18_matchday_wheel.sql) — je Request einmal geprüft. */
    private function matchdayWheelReady(): bool
    {
        if ($this->matchdayWheelReadyCache !== null) return $this->matchdayWheelReadyCache;
        if (!$this->lukatenLedgerReady()) return $this->matchdayWheelReadyCache = false;
        try {
            $this->con->query("SELECT 1 FROM matchday_wheel LIMIT 1");
            $this->con->query("SELECT 1 FROM matchday_wheel_spin LIMIT 1");
            return $this->matchdayWheelReadyCache = true;
        } catch (\Throwable $e) {
            return $this->matchdayWheelReadyCache = false;
        }
    }

    private function matchdayWheelEnabled(?string $leagueId, ?string $matchdayId): bool
    {
        if (!$leagueId || !$matchdayId || !$this->matchdayWheelReady()) return false;
        $q = $this->con->prepare("SELECT 1 FROM matchday_wheel WHERE league_id = ? AND matchday_id = ?");
        $q->execute([$leagueId, $matchdayId]);
        return (bool) $q->fetchColumn();
    }

    /** Bisheriger Dreh des Managers an diesem Spieltag (Anzeige) oder null. */
    private function matchdayWheelSpin(string $managerId, string $matchdayId): ?array
    {
        $q = $this->con->prepare(
            "SELECT segment, multiplier, base, bonus, created_at FROM matchday_wheel_spin WHERE manager_id = ? AND matchday_id = ?"
        );
        $q->execute([$managerId, $matchdayId]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? [
            'segment'    => (int) $r['segment'],
            'multiplier' => (float) $r['multiplier'],
            'base'       => (float) $r['base'],
            'bonus'      => (float) $r['bonus'],
            'total'      => round((float) $r['base'] + (float) $r['bonus'], 2),
            'created_at' => $r['created_at'],
        ] : null;
    }

    /** Das Rad in einer Zusammenfassung: {segments, spin} — oder null (aus, nicht eingerichtet, zu wenig Lukaten). */
    private function matchdayWheelFor(array $summary, string $managerId): ?array
    {
        $matchdayId = $summary['matchday']['id'] ?? null;
        $base = (float) ($summary['extras']['lukaten_entries']['amount'] ?? 0);
        if (!$matchdayId || !$this->matchdayWheelReady()) return null;
        $spin = $this->matchdayWheelSpin($managerId, $matchdayId);
        // ein schon gedrehtes Rad bleibt sichtbar, auch wenn ein Admin es danach wieder ausschaltet
        if ($spin === null && ($base < $this->matchdayWheelConfig()['min_base']
            || !$this->matchdayWheelEnabled($summary['league']['id'] ?? null, $matchdayId))) {
            return null;
        }
        return ['segments' => $this->matchdayWheelConfig()['segments'], 'spin' => $spin];
    }

    /** Zusammenfassung um das Rad ergänzen (Feld wheel, null = keins). */
    private function withMatchdayWheel(array $summary, string $managerId): array
    {
        $summary['wheel'] = $this->matchdayWheelFor($summary, $managerId);
        return $summary;
    }

    /**
     * Für die Vorschau der Verwaltung: das Rad, wie es der Manager sähe, sobald es freigeschaltet ist — die Webapp
     * dreht dort nur im Browser. Null bei zu wenig Lukaten für Einträge.
     */
    private function matchdayWheelPreview(array $summary): ?array
    {
        $base = (float) ($summary['extras']['lukaten_entries']['amount'] ?? 0);
        if ($base < $this->matchdayWheelConfig()['min_base']) return null;
        return ['segments' => $this->matchdayWheelConfig()['segments'], 'spin' => null];
    }

    /**
     * GET /matchday_summary/wheel?matchday_id (Admin) — Schalter für die Liga des Requests und was daraus wurde:
     * {ready, enabled, league, spins:[…], totals}. spins = jeder, der an diesem Spieltag in dieser Liga das Rad
     * bekommt (Zusammenfassung mit mind. min_base Lukaten für Einträge) oder schon gedreht hat — mit Dreh oder
     * spin null (noch nicht gedreht); leer, solange der Spieltag nicht abgeschlossen ist.
     */
    public function getMatchdayWheelSetting(string $matchdayId): array
    {
        $league = $this->matchdaySummaryLeague();
        $ready = $this->matchdayWheelReady();
        $result = [
            'ready'   => $ready,
            'enabled' => $ready && $this->matchdayWheelEnabled($league['id'], $matchdayId),
            'league'  => $league,
            'spins'   => [],
            'totals'  => ['eligible' => 0, 'spun' => 0, 'base' => 0.0, 'bonus' => 0.0],
        ];
        if (!$ready || !$league['id']) return $result;

        $rows = []; // manager_id => Zeile
        if ($this->matchdaySummaryReady()) {
            $q = $this->con->prepare("SELECT manager_id, payload, seen_at FROM matchday_summary WHERE league_id = ? AND matchday_id = ?");
            $q->execute([$league['id'], $matchdayId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $payload = json_decode((string) $r['payload'], true) ?: [];
                $base = (float) ($payload['extras']['lukaten_entries']['amount'] ?? 0);
                if ($base < $this->matchdayWheelConfig()['min_base']) continue;
                $rows[$r['manager_id']] = ['manager_id' => $r['manager_id'], 'entries' => $base, 'seen' => $r['seen_at'] !== null, 'spin' => null];
            }
        }
        $sq = $this->con->prepare(
            "SELECT manager_id, segment, multiplier, base, bonus, created_at FROM matchday_wheel_spin WHERE league_id = ? AND matchday_id = ?"
        );
        $sq->execute([$league['id'], $matchdayId]);
        foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $rows[$s['manager_id']] ??= ['manager_id' => $s['manager_id'], 'entries' => (float) $s['base'], 'seen' => true, 'spin' => null];
            $rows[$s['manager_id']]['spin'] = [
                'multiplier' => (float) $s['multiplier'],
                'base'       => (float) $s['base'],
                'bonus'      => (float) $s['bonus'],
                'total'      => round((float) $s['base'] + (float) $s['bonus'], 2),
                'created_at' => $s['created_at'],
            ];
        }
        if (!$rows) return $result;

        $ids = array_keys($rows);
        $nq = $this->con->prepare('SELECT id, manager_name FROM manager WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $nq->execute($ids);
        $names = $nq->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as $id => &$row) {
            $row = ['manager_id' => $id, 'manager_name' => $names[$id] ?? '?'] + $row;
            $result['totals']['eligible']++;
            if ($row['spin']) {
                $result['totals']['spun']++;
                $result['totals']['base']  += $row['spin']['base'];
                $result['totals']['bonus'] += $row['spin']['bonus'];
            }
        }
        unset($row);
        // gedreht zuerst (neueste oben), dann die noch offenen nach Name
        usort($rows, fn($a, $b) => ($b['spin'] !== null) <=> ($a['spin'] !== null)
            ?: strcmp((string) ($b['spin']['created_at'] ?? ''), (string) ($a['spin']['created_at'] ?? ''))
            ?: strcmp($a['manager_name'], $b['manager_name']));
        $result['spins'] = array_values($rows);
        return $result;
    }

    /**
     * PATCH /matchday_summary/wheel (Admin) — das Rad für einen Spieltag in der Liga des Requests an- oder ausschalten.
     * Ausschalten verhindert nur neue Drehs, schon gedrehte bleiben gebucht.
     */
    public function setMatchdayWheel(string $matchdayId, bool $enabled, string $adminId): array
    {
        if (!$this->matchdayWheelReady()) return ['error' => 409, 'message' => 'Das Glücksrad ist noch nicht eingerichtet'];
        $league = $this->matchdaySummaryLeague();
        if (!$league['id']) return ['error' => 409, 'message' => 'Keine Liga'];
        $mq = $this->con->prepare("SELECT 1 FROM matchday WHERE id = ?");
        $mq->execute([$matchdayId]);
        if (!$mq->fetchColumn()) return ['error' => 404, 'message' => 'Spieltag nicht gefunden'];

        if ($enabled) {
            $this->con->prepare("INSERT IGNORE INTO matchday_wheel (league_id, matchday_id, enabled_by) VALUES (?, ?, ?)")
                ->execute([$league['id'], $matchdayId, $adminId]);
        } else {
            $this->con->prepare("DELETE FROM matchday_wheel WHERE league_id = ? AND matchday_id = ?")
                ->execute([$league['id'], $matchdayId]);
        }
        return ['enabled' => $enabled];
    }

    /**
     * POST /matchday_summary/:id/wheel — einmal drehen, aus der eigenen Zusammenfassung heraus. Feld würfeln, Dreh
     * festhalten und Differenz buchen in einer Transaktion, unter dem Lukaten-Lock je Manager.
     * Rückgabe ['error' => HTTP-Code, 'message'] oder {segment, multiplier, base, bonus, total, balance}.
     */
    public function spinMatchdayWheel(string $summaryId, string $managerId): array
    {
        if (!$this->matchdayWheelReady() || !$this->matchdaySummaryReady()) {
            return ['error' => 409, 'message' => 'Das Glücksrad ist noch nicht eingerichtet'];
        }
        $q = $this->con->prepare("SELECT league_id, matchday_id, payload FROM matchday_summary WHERE id = ? AND manager_id = ?");
        $q->execute([$summaryId, $managerId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['error' => 404, 'message' => 'Zusammenfassung nicht gefunden'];

        $payload = json_decode((string) $row['payload'], true) ?: [];
        $base = (float) ($payload['extras']['lukaten_entries']['amount'] ?? 0);
        $matchdayId = $row['matchday_id'];
        if ($base < $this->matchdayWheelConfig()['min_base']) {
            return ['error' => 422, 'message' => 'Drehen geht erst ab 2 Lukaten für Einträge'];
        }
        if (!$this->matchdayWheelEnabled($row['league_id'], $matchdayId)) {
            return ['error' => 403, 'message' => 'Für diesen Spieltag gibt es kein Glücksrad'];
        }

        return $this->withLukatenLock($managerId, function () use ($managerId, $matchdayId, $row, $base, $payload) {
            if ($this->matchdayWheelSpin($managerId, $matchdayId) !== null) {
                return ['error' => 409, 'message' => 'Du hast für diesen Spieltag schon gedreht'];
            }
            $segments = $this->matchdayWheelConfig()['segments'];
            // Die Lukaten für Einträge sind beim Abschluss schon gebucht und können vor dem Dreh ausgegeben sein.
            // Damit ×0,75 das Konto nicht ins Minus zieht, muss das Guthaben den schlechtesten Fall decken — geprüft
            // vor dem Würfeln, damit niemand nur dann weiterkommt, wenn er gewinnt.
            $worstLoss = $base - round($base * min($segments));
            if ($worstLoss > 0 && $this->getLukatenBalance($managerId) < $worstLoss) {
                return ['error' => 422, 'message' => 'Zum Drehen brauchst du noch mindestens '
                    . number_format($worstLoss, 0, ',', '.') . ' Lukaten auf dem Konto — falls das Rad auf ×0,75 hält'];
            }
            $segment    = random_int(0, count($segments) - 1);
            $multiplier = (float) $segments[$segment];
            $bonus      = round($base * $multiplier) - $base; // auf ganze Lukaten

            $this->con->beginTransaction();
            try {
                $this->con->prepare(
                    "INSERT INTO matchday_wheel_spin (manager_id, matchday_id, league_id, segment, multiplier, base, bonus)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                )->execute([$managerId, $matchdayId, $row['league_id'], $segment, $multiplier, $base, $bonus]);
                // ×1 ändert nichts — dann keine Buchung (der Dreh steht trotzdem fest)
                if ($bonus != 0 && !$this->bookLukaten($managerId, $bonus, 'wheel', "wheel:$matchdayId", $payload['matchday']['season_id'] ?? null)) {
                    throw new \RuntimeException('Lukaten-Buchung wurde nicht angelegt');
                }
                $this->con->commit();
            } catch (\Throwable $e) {
                if ($this->con->inTransaction()) $this->con->rollBack();
                error_log('spinMatchdayWheel: ' . $e->getMessage());
                return ['error' => 409, 'message' => 'Der Dreh konnte nicht gebucht werden'];
            }

            return [
                'segment'    => $segment,
                'multiplier' => $multiplier,
                'base'       => $base,
                'bonus'      => $bonus,
                'total'      => $base + $bonus,
                'balance'    => $this->getLukatenBalance($managerId),
            ];
        });
    }
}
