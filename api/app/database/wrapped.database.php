<?php

/**
 * Wrapped — der persönliche Jahresrückblick in der Weihnachtszeit: Slides auf /wrapped, die das Kalenderjahr
 * (zweite Hälfte der einen + erste Hälfte der nächsten Saison) zusammenfassen, jeweils im Vergleich zum Durchschnitt
 * der Manager der eigenen Liga (Liga des Requests, aus dem JWT).
 *
 * Verfügbar nur im Zeitfenster aus wrappedConfig(); beworben über ein großes Banner, das jeder Manager genau einmal
 * sieht — egal ob er das Wrapped ansieht oder überspringt (wrapped_view.banner_dismissed_at, je Konto). Ansehen geht
 * im Zeitfenster beliebig oft (view_count). Ohne die Tabelle (Migration 2026-12-09_wrapped_view.sql) läuft alles,
 * nur merkt sich die API nichts (die Webapp merkt sich das Banner dann je Gerät).
 *
 * Die Statistiken sind generisch: jede Kategorie liefert eine Map manager_id => Wert für alle Manager der
 * Vergleichsgruppe, wrappedStat() macht daraus Wert, Durchschnitt, Platz, Minimum und Maximum.
 */
trait WrappedTrait
{
    protected function wrappedConfig(): array
    {
        return [
            'year'      => 2026,
            'timezone'  => 'Europe/Berlin',
            'starts_at' => '2026-12-14 06:00:00', // ab dann Banner + Seite
            'ends_at'   => '2027-01-05 00:00:00', // der 4.1. noch ganz
        ];
    }

    private ?bool $wrappedViewReadyCache = null;

    /** Tabelle wrapped_view vorhanden? (Migration) — je Request einmal geprüft. */
    private function wrappedViewReady(): bool
    {
        if ($this->wrappedViewReadyCache !== null) return $this->wrappedViewReadyCache;
        try {
            $this->con->query("SELECT 1 FROM wrapped_view LIMIT 1");
            return $this->wrappedViewReadyCache = true;
        } catch (\Throwable $e) {
            return $this->wrappedViewReadyCache = false;
        }
    }

    /** Zeitfenster → {year, available, starts_at, ends_at} (ISO 8601, deutsche Zeit). */
    public function wrappedWindow(): array
    {
        $cfg   = $this->wrappedConfig();
        $tz    = new DateTimeZone($cfg['timezone']);
        $now   = new DateTimeImmutable('now', $tz);
        $start = new DateTimeImmutable($cfg['starts_at'], $tz);
        $end   = new DateTimeImmutable($cfg['ends_at'], $tz);
        return [
            'year'      => $cfg['year'],
            'available' => $now >= $start && $now < $end,
            'starts_at' => $start->format(DATE_ATOM),
            'ends_at'   => $end->format(DATE_ATOM),
        ];
    }

    /**
     * GET /wrapped/status — leichtgewichtig, beim App-Start: {ready, year, available, starts_at, ends_at,
     * banner_seen, view_count, has_data}. has_data = der Manager hat im Jahr in dieser Liga mindestens einen
     * gewerteten Spieltag (nur im Zeitfenster berechnet, sonst false — dann wird ohnehin nichts angeboten).
     */
    public function getWrappedStatus(string $managerId): array
    {
        $window = $this->wrappedWindow();
        $ready  = $this->wrappedViewReady();
        $view   = $ready ? $this->wrappedViewRow($managerId, $window['year']) : null;

        $hasData = false;
        if ($window['available']) {
            $hasData = isset($this->wrappedRatingTotals()[$managerId]);
        }

        return $window + [
            'ready'       => $ready,
            'banner_seen' => $view !== null && $view['banner_dismissed_at'] !== null,
            'view_count'  => $view !== null ? (int) $view['view_count'] : 0,
            'has_data'    => $hasData,
        ];
    }

    /**
     * GET /wrapped — das Wrapped eines Managers: {year, league:{id,name}, manager:{id,manager_name},
     * teams:[{id,team_name,color,season_id}], managers_count, matchdays, stats:{key:{value,average,rank,count,min,max}}}.
     * Liest nur. null, wenn der Manager im Jahr in dieser Liga keinen gewerteten Spieltag hat.
     */
    public function getWrapped(string $managerId): ?array
    {
        $cfg    = $this->wrappedConfig();
        $totals = $this->wrappedRatingTotals();
        if (!isset($totals[$managerId])) return null;

        $mq = $this->con->prepare("SELECT id, manager_name FROM manager WHERE id = ?");
        $mq->execute([$managerId]);
        $manager = $mq->fetch(PDO::FETCH_ASSOC) ?: ['id' => $managerId, 'manager_name' => null];

        // Teams des Managers in den Saisons des Jahres (älteste zuerst)
        $tq = $this->con_league->prepare(
            "SELECT t.id, t.team_name, t.color_primary AS color, t.season_id
             FROM team t WHERE t.manager_id = ? ORDER BY t.created_at"
        );
        $tq->execute([$managerId]);
        $seasonIds = $this->wrappedSeasonIds();
        $teams = [];
        foreach ($tq->fetchAll(PDO::FETCH_ASSOC) as $t) {
            if (!in_array($t['season_id'], $seasonIds, true)) continue;
            $t['color'] = $this->resolveColor($t['color']);
            $teams[] = $t;
        }

        $stats = [];
        foreach ($this->wrappedCategories($totals) as $key => $values) {
            $stats[$key] = $this->wrappedStat($values, $managerId);
        }

        $league = $this->matchdaySummaryLeague();
        return [
            'year'           => $cfg['year'],
            'league'         => $league,
            'manager'        => $manager,
            'teams'          => $teams,
            'managers_count' => count($totals),
            'matchdays'      => (int) $totals[$managerId]['matchdays'],
            'stats'          => $stats,
        ];
    }

    /**
     * Die Kategorien: key => [manager_id => Wert] für alle Manager der Vergleichsgruppe. Neue Kategorien kommen hier
     * dazu — Titel und Texte stehen in der Webapp (wrapped/wrapped-slides.ts).
     */
    private function wrappedCategories(array $totals): array
    {
        $pick = fn(string $field) => array_map(fn($t) => (float) $t[$field], $totals);
        return [
            'points'           => $pick('points'),
            'goals'            => $pick('goals'),
            'assists'          => $pick('assists'),
            'clean_sheets'     => $pick('clean_sheets'),
            'sds'              => $pick('sds'),
            'red_cards'        => $pick('red_cards'),
            'yellow_red_cards' => $pick('yellow_red_cards'),
        ];
    }

    /** Wert eines Managers im Vergleich: {value, average, rank (Wettkampf-Rang, 1 = höchster Wert), count, min, max}. */
    private function wrappedStat(array $values, string $managerId): array
    {
        $value = (float) ($values[$managerId] ?? 0);
        $count = count($values);
        return [
            'value'   => $value,
            'average' => $count ? round(array_sum($values) / $count, 2) : 0.0,
            'rank'    => 1 + count(array_filter($values, fn($v) => $v > $value)),
            'count'   => $count,
            'min'     => $count ? (float) min($values) : 0.0,
            'max'     => $count ? (float) max($values) : 0.0,
        ];
    }

    /** IDs der abgeschlossenen Spieltage der Liga-Division mit Anpfiff im Jahr. */
    private function wrappedMatchdayIds(): array
    {
        $year = $this->wrappedConfig()['year'];
        $from = sprintf('%d-01-01 00:00:00', $year);
        $to   = sprintf('%d-01-01 00:00:00', $year + 1);

        $divisionId = $this->getLeagueDivisionId();
        if ($divisionId !== null) {
            $q = $this->con->prepare(
                "SELECT id FROM matchday WHERE division_id = ? AND completed = 1 AND kickoff_date >= ? AND kickoff_date < ?"
            );
            $q->execute([$divisionId, $from, $to]);
        } else {
            $q = $this->con->prepare(
                "SELECT m.id FROM matchday m JOIN division d ON d.id = m.division_id
                 WHERE d.level = 1 AND LOWER(d.country_id) = 'de' AND m.completed = 1
                   AND m.kickoff_date >= ? AND m.kickoff_date < ?"
            );
            $q->execute([$from, $to]);
        }
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Saisons, die Spieltage im Jahr haben. */
    private function wrappedSeasonIds(): array
    {
        $ids = $this->wrappedMatchdayIds();
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->con->prepare("SELECT DISTINCT season_id FROM matchday WHERE id IN ($ph)");
        $q->execute($ids);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    private ?array $wrappedRatingTotalsCache = null;

    /**
     * Summen aus team_rating je Manager über alle Spieltage des Jahres (beide Saisons zusammen) in dieser Liga:
     * [manager_id => {matchdays, points, goals, assists, clean_sheets, sds, red_cards, yellow_red_cards}].
     * Vergleichsgruppe = alle Manager mit mindestens einem gewerteten Spieltag im Jahr.
     */
    private function wrappedRatingTotals(): array
    {
        if ($this->wrappedRatingTotalsCache !== null) return $this->wrappedRatingTotalsCache;
        $ids = $this->wrappedMatchdayIds();
        if (!$ids) return $this->wrappedRatingTotalsCache = [];

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->con_league->prepare(
            "SELECT t.manager_id,
                    SUM(tr.invalid = 0)                    AS matchdays,
                    COALESCE(SUM(tr.points), 0)            AS points,
                    COALESCE(SUM(tr.goals), 0)             AS goals,
                    COALESCE(SUM(tr.assists), 0)           AS assists,
                    COALESCE(SUM(tr.clean_sheet), 0)       AS clean_sheets,
                    COALESCE(SUM(tr.sds), 0)               AS sds,
                    COALESCE(SUM(tr.red_cards), 0)         AS red_cards,
                    COALESCE(SUM(tr.yellow_red_cards), 0)  AS yellow_red_cards
             FROM team_rating tr
             JOIN team t ON t.id = tr.team_id
             WHERE tr.matchday_id IN ($ph)
             GROUP BY t.manager_id
             HAVING SUM(tr.invalid = 0) > 0"
        );
        $q->execute($ids);
        $totals = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $totals[$r['manager_id']] = $r;
        return $this->wrappedRatingTotalsCache = $totals;
    }

    private function wrappedViewRow(string $managerId, int $year): ?array
    {
        $q = $this->con->prepare("SELECT banner_dismissed_at, view_count FROM wrapped_view WHERE manager_id = ? AND year = ?");
        $q->execute([$managerId, $year]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** PATCH /wrapped/banner — Banner gesehen (angesehen oder übersprungen); bleibt beim ersten Zeitpunkt. */
    public function markWrappedBanner(string $managerId): bool
    {
        if (!$this->wrappedViewReady()) return false;
        $q = $this->con->prepare(
            "INSERT INTO wrapped_view (manager_id, year, banner_dismissed_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE banner_dismissed_at = COALESCE(banner_dismissed_at, NOW())"
        );
        return $q->execute([$managerId, $this->wrappedConfig()['year']]);
    }

    /** DELETE /wrapped/banner — eigene Banner-Markierung zurücksetzen (Admin, UI-Test). */
    public function resetWrappedBanner(string $managerId): bool
    {
        if (!$this->wrappedViewReady()) return false;
        $q = $this->con->prepare("UPDATE wrapped_view SET banner_dismissed_at = NULL WHERE manager_id = ? AND year = ?");
        return $q->execute([$managerId, $this->wrappedConfig()['year']]);
    }

    /** PATCH /wrapped/viewed — einmal angesehen (Zähler + erster/letzter Zeitpunkt). */
    public function markWrappedViewed(string $managerId): bool
    {
        if (!$this->wrappedViewReady()) return false;
        $q = $this->con->prepare(
            "INSERT INTO wrapped_view (manager_id, year, first_viewed_at, last_viewed_at, view_count) VALUES (?, ?, NOW(), NOW(), 1)
             ON DUPLICATE KEY UPDATE first_viewed_at = COALESCE(first_viewed_at, NOW()), last_viewed_at = NOW(),
                                     view_count = view_count + 1"
        );
        return $q->execute([$managerId, $this->wrappedConfig()['year']]);
    }
}
