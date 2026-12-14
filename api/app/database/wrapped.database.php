<?php

/**
 * Wrapped — der persönliche Jahresrückblick in der Weihnachtszeit: Slides auf /wrapped, die das Kalenderjahr
 * (zweite Hälfte der einen + erste Hälfte der nächsten Saison) zusammenfassen, jeweils im Vergleich zum Durchschnitt
 * der Manager der Liga. Es gibt das Wrapped nur für eine Liga (wrappedConfig() → league, league.slug) — unabhängig
 * davon, in welche Liga der Manager gerade eingeloggt ist (eigene Verbindung zu deren DB, wie beim Kegel-Pack).
 * Angeboten wird es aktiven Mitgliedern dieser Liga mit mindestens einem gewerteten Spieltag im Jahr.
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
            'starts_at' => '2026-12-14 12:00:00', // ab dann Banner + Seite
            'ends_at'   => '2027-01-05 00:00:00', // der 4.1. noch ganz
            'league'    => 'die-bestesten',       // league.slug — nur für diese Liga
            'bets_min'  => 5,                     // Trefferquote erst ab so vielen ausgewerteten Tipps im Vergleich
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

    private ?array $wrappedLeagueCache = null;
    private ?\PDO $wrappedConCache = null;

    /** Die Liga des Wrapped ({id, name, db_name, division_id}) — null, wenn es sie nicht gibt. */
    private function wrappedLeague(): ?array
    {
        if ($this->wrappedLeagueCache !== null) return $this->wrappedLeagueCache ?: null;
        $q = $this->con->prepare(
            "SELECT id, name, db_name, division_id FROM league WHERE slug = ? AND db_name IS NOT NULL AND db_name != '' LIMIT 1"
        );
        $q->execute([$this->wrappedConfig()['league']]);
        $this->wrappedLeagueCache = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        return $this->wrappedLeagueCache ?: null;
    }

    /** Verbindung zur DB dieser Liga — die des Requests, wenn der Manager gerade in ihr eingeloggt ist. */
    private function wrappedCon(array $league): \PDO
    {
        if ($this->wrappedConCache !== null) return $this->wrappedConCache;
        return $this->wrappedConCache = ($this->con_league && ($GLOBALS['auth_league_id'] ?? null) === $league['id'])
            ? $this->con_league
            : $this->createConnection($_ENV['DB_HOST'], $league['db_name'], $_ENV['DB_USER'], $_ENV['DB_PASSWORD']);
    }

    /** Aktives Mitglied der Liga des Wrapped? */
    private function wrappedIsMember(string $managerId, array $league): bool
    {
        $q = $this->con->prepare("SELECT 1 FROM manager_league WHERE manager_id = ? AND league_id = ? AND status = 'active' LIMIT 1");
        $q->execute([$managerId, $league['id']]);
        return (bool) $q->fetchColumn();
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
     * banner_seen, view_count, has_data}. has_data = aktives Mitglied der Liga des Wrapped mit mindestens einem
     * gewerteten Spieltag dort im Jahr (nur im Zeitfenster berechnet, sonst false — dann wird ohnehin nichts angeboten).
     */
    public function getWrappedStatus(string $managerId): array
    {
        $window = $this->wrappedWindow();
        $ready  = $this->wrappedViewReady();
        $view   = $ready ? $this->wrappedViewRow($managerId, $window['year']) : null;

        $hasData = false;
        $league  = $this->wrappedLeague();
        if ($window['available'] && $league && $this->wrappedIsMember($managerId, $league)) {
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
     * Liest nur. null, wenn der Manager im Jahr in der Liga keinen gewerteten Spieltag hat oder (ohne $preview)
     * kein aktives Mitglied ist. $preview = Admin-Vorschau eines beliebigen Managers.
     */
    public function getWrapped(string $managerId, bool $preview = false): ?array
    {
        $cfg    = $this->wrappedConfig();
        $league = $this->wrappedLeague();
        if (!$league) return null;
        if (!$preview && !$this->wrappedIsMember($managerId, $league)) return null;
        $totals = $this->wrappedRatingTotals();
        if (!isset($totals[$managerId])) return null;

        $mq = $this->con->prepare("SELECT id, manager_name FROM manager WHERE id = ?");
        $mq->execute([$managerId]);
        $manager = $mq->fetch(PDO::FETCH_ASSOC) ?: ['id' => $managerId, 'manager_name' => null];

        // Teams des Managers in den Saisons des Jahres (älteste zuerst)
        $tq = $this->wrappedCon($league)->prepare(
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
            // Kategorien nur für einen Teil der Manager (z.B. Tipps): ohne eigenen Wert keine Slide
            if (!array_key_exists($managerId, $values)) continue;
            $stats[$key] = $this->wrappedStat($values, $managerId);
        }
        // welcher Spieltag der beste bzw. schlechteste war
        foreach ($this->wrappedExtremeMatchdays($managerId, $league) as $key => $md) {
            if (isset($stats[$key])) $stats[$key]['matchday'] = $md;
        }
        // Käufe: dazu Verkäufe, Summen und der teuerste Kauf
        $market = $this->wrappedTransfers()[$managerId] ?? null;
        if (isset($stats['purchases']) && $market) {
            $stats['purchases']['market'] = [
                'sales'   => $market['sales'],
                'spent'   => $market['spent'],
                'earned'  => $market['earned'],
                'top_buy' => $market['top_buy'],
            ];
        }
        // Tipps: zu wenige für den Vergleich → die eigene Quote ohne Vergleich (count 0, tier 0); dazu Anzahl,
        // Einsätze und Gewinne
        $bets = $this->wrappedBets()[$managerId] ?? null;
        if (!isset($stats['bets']) && $bets && $bets['evaluated'] > 0) {
            $stats['bets'] = [
                'value' => $this->wrappedHitRate($bets), 'average' => 0.0, 'rank' => 0, 'count' => 0,
                'min' => 0.0, 'max' => 0.0, 'above' => 0, 'tier' => 0,
            ];
        }
        if (isset($stats['bets']) && $bets) $stats['bets']['betting'] = $bets;
        // Körbe in der Tauschbörse: dazu wie viele Angebote und wer am häufigsten abgelehnt hat
        $trades = $this->wrappedTradeOffers()[$managerId] ?? null;
        if (isset($stats['trade_rejections']) && $trades) {
            $stats['trade_rejections']['trading'] = [
                'offers' => $trades['offers'], 'declined' => $trades['declined'], 'top_decliners' => $trades['top_decliners'],
            ];
        }
        // Einträge: aufgeteilt nach Art
        $entries = $this->wrappedEntries()[$managerId] ?? null;
        if (isset($stats['entries']) && $entries) {
            $stats['entries']['entries'] = [
                'participation' => $entries['participation'], 'note' => $entries['note'], 'stats' => $entries['stats'],
            ];
        }
        return [
            'year'           => $cfg['year'],
            'league'         => ['id' => $league['id'], 'name' => $league['name']],
            'manager'        => $manager,
            'teams'          => $teams,
            'managers_count' => count($totals),
            'matchdays'      => (int) $totals[$managerId]['matchdays'],
            'stats'          => $stats,
            // persönliches Best-of, ohne Vergleich: die punktbesten Spieler (aufgestellt, für ihn)
            'top_players'    => $this->wrappedTopPlayers($managerId),
            // und daraus die beste gültige Elf des Jahres
            'best_xi'        => $this->wrappedBestXi($managerId),
            // Bieterduelle: wen er am häufigsten überboten hat und wer ihn
            'rivals'         => $this->wrappedRivals($managerId),
        ];
    }

    /**
     * Die Kategorien: key => [manager_id => Wert] für alle Manager der Vergleichsgruppe. Neue Kategorien kommen hier
     * dazu — Titel und Texte stehen in der Webapp (wrapped/wrapped-slides.ts).
     */
    private function wrappedCategories(array $totals): array
    {
        $pick   = fn(string $field) => array_map(fn($t) => (float) $t[$field], $totals);
        $places = $this->wrappedMatchdayPlaces(array_keys($totals));
        $data   = $this->wrappedPlayerData();
        return [
            'points'           => $pick('points'),
            // bester / schlechtester gewerteter Spieltag (Punkte)
            'best_matchday'    => $pick('best_matchday'),
            'worst_matchday'   => $pick('worst_matchday'),
            // Spieltagssiege / letzter Platz am Spieltag (unter den gewerteten Teams, Gleichstand zählt für alle)
            'matchday_wins'    => $places['matchday_wins'],
            'matchday_last'    => $places['matchday_last'],
            'goals'            => $pick('goals'),
            'assists'          => $pick('assists'),
            'clean_sheets'     => $pick('clean_sheets'),
            'sds'              => $pick('sds'),
            'red_cards'        => $pick('red_cards'),
            'yellow_red_cards' => $pick('yellow_red_cards'),
            // Platzverweise = Rote + Gelb-Rote Karten zusammen
            'sending_offs'     => array_map(fn($t) => (float) $t['red_cards'] + (float) $t['yellow_red_cards'], $totals),
            // Bank = im Kader, an dem Spieltag aber nicht aufgestellt
            'bench_points'     => $data['bench_points'],
            'bench_goals'      => $data['bench_goals'],
            // gekaufte Spieler (Gebot, Sofortkauf, Direktangebot — ohne Zulosung und Tausch)
            'purchases'        => array_map(fn($t) => (float) $t['purchases'], $this->wrappedTransfers()),
            // Trefferquote im Bestico (richtige Tipps in % der ausgewerteten) — verglichen nur unter Managern mit
            // mindestens bets_min ausgewerteten Tipps (wer weniger hat, sieht seine Quote ohne Vergleich, getWrapped())
            'bets'             => array_map(
                fn($b) => $this->wrappedHitRate($b),
                array_filter($this->wrappedBets(), fn($b) => $b['evaluated'] >= $this->wrappedConfig()['bets_min'])
            ),
            // Körbe: eigene Tauschangebote, die abgelehnt wurden — nur wer im Jahr mindestens eins verschickt hat
            'trade_rejections' => array_map(fn($t) => (float) $t['declined'], $this->wrappedTradeOffers()),
            // Einträge auf /daten/ratings (Einsatz, Note, Statistik)
            'entries'          => array_map(fn($e) => (float) $e['total'], $this->wrappedEntries()),
            // Beste 11 ("Was wäre, wenn …"): Punkte der besten Elf, je Spieler sein bester Spieltag — nur wer eine
            // volle Elf zusammenbekommt
            'best_xi'          => array_filter(array_map(
                fn($m) => ($xi = $this->wrappedBestXi((string) $m)) ? (float) $xi['points'] : null,
                array_combine(array_keys($totals), array_keys($totals))
            ), fn($v) => $v !== null),
        ];
    }

    private ?array $wrappedEntriesCache = null;

    /**
     * Einträge auf /daten/ratings an Spieltagen mit Anpfiff im Jahr — alle Divisionen, es zählt, was jetzt gilt
     * (maintainer_contribution) → [manager_id => {total, participation, note, stats}] für die Vergleichsgruppe.
     */
    private function wrappedEntries(): array
    {
        if ($this->wrappedEntriesCache !== null) return $this->wrappedEntriesCache;
        $out = [];
        foreach (array_keys($this->wrappedRatingTotals()) as $id) {
            $out[$id] = ['total' => 0, 'participation' => 0, 'note' => 0, 'stats' => 0];
        }
        if (!$out) return $this->wrappedEntriesCache = $out;

        $year = $this->wrappedConfig()['year'];
        $q = $this->con->prepare(
            "SELECT mc.manager_id, mc.contribution_type, COUNT(*) AS n
             FROM maintainer_contribution mc
             JOIN player_rating pr ON pr.id = mc.player_rating_id
             JOIN matchday m ON m.id = pr.matchday_id
             WHERE m.kickoff_date >= ? AND m.kickoff_date < ?
             GROUP BY mc.manager_id, mc.contribution_type"
        );
        $q->execute([sprintf('%d-01-01 00:00:00', $year), sprintf('%d-01-01 00:00:00', $year + 1)]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = $r['manager_id'];
            $type = $r['contribution_type'];
            if (!isset($out[$m]) || !array_key_exists($type, $out[$m])) continue;
            $out[$m][$type] += (int) $r['n'];
            $out[$m]['total'] += (int) $r['n'];
        }
        return $this->wrappedEntriesCache = $out;
    }

    private ?array $wrappedTradeOffersCache = null;

    /**
     * Eigene Angebote in der Sticker-Tauschbörse, verschickt im Jahr → [manager_id => {offers, declined,
     * top_decliners:[{manager_id, manager_name, count}]}], nur Manager der Vergleichsgruppe mit mindestens einem
     * Angebot. declined = vom Empfänger abgelehnt (zurückgezogen/hinfällig zählt nicht), top_decliners = wer am
     * häufigsten abgelehnt hat (mehrere bei Gleichstand, leer ohne Ablehnung).
     */
    private function wrappedTradeOffers(): array
    {
        if ($this->wrappedTradeOffersCache !== null) return $this->wrappedTradeOffersCache;
        $totals = $this->wrappedRatingTotals();
        $year   = $this->wrappedConfig()['year'];
        $q = $this->con->prepare(
            "SELECT t.from_manager_id, t.to_manager_id, m.manager_name,
                    COUNT(*) AS offers, SUM(t.status = 'declined') AS declined
             FROM sticker_trade t
             JOIN manager m ON m.id = t.to_manager_id
             WHERE t.created_at >= ? AND t.created_at < ?
             GROUP BY t.from_manager_id, t.to_manager_id, m.manager_name
             ORDER BY m.manager_name"
        );
        $q->execute([sprintf('%d-01-01 00:00:00', $year), sprintf('%d-01-01 00:00:00', $year + 1)]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = $r['from_manager_id'];
            if (!isset($totals[$id])) continue;
            $out[$id] ??= ['offers' => 0, 'declined' => 0, 'top_decliners' => []];
            $n = (int) $r['declined'];
            $out[$id]['offers']   += (int) $r['offers'];
            $out[$id]['declined'] += $n;
            $max = $out[$id]['top_decliners'][0]['count'] ?? 0;
            if ($n === 0 || $n < $max) continue;
            if ($n > $max) $out[$id]['top_decliners'] = [];
            $out[$id]['top_decliners'][] = ['manager_id' => $r['to_manager_id'], 'manager_name' => $r['manager_name'], 'count' => $n];
        }
        return $this->wrappedTradeOffersCache = $out;
    }

    private ?array $wrappedBetsCache = null;

    /** Trefferquote in % (1 Nachkommastelle) aus einer Zeile von wrappedBets() */
    private function wrappedHitRate(array $b): float
    {
        return $b['evaluated'] > 0 ? round(100 * $b['correct'] / $b['evaluated'], 1) : 0.0;
    }

    /**
     * Tipps im Bestico auf H2H-Matches der Spieltage des Jahres → [manager_id => {tips, correct, evaluated, stakes,
     * payouts}], nur Manager der Vergleichsgruppe mit mindestens einem Tipp. evaluated = ausgewertet (gewonnen oder
     * verloren), payouts = Einsatz × Quote der gewonnenen Tipps.
     */
    private function wrappedBets(): array
    {
        if ($this->wrappedBetsCache !== null) return $this->wrappedBetsCache;
        $totals = $this->wrappedRatingTotals();
        $league = $this->wrappedLeague();
        $ids = $league ? $this->wrappedMatchdayIds() : [];
        if (!$ids || !$totals) return $this->wrappedBetsCache = [];
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $q = $this->wrappedCon($league)->prepare(
            "SELECT hp.manager_id,
                    COUNT(*)                         AS tips,
                    SUM(hp.result = 'won')           AS correct,
                    SUM(hp.result IN ('won', 'lost')) AS evaluated,
                    SUM(COALESCE(hp.stake, 0))       AS stakes,
                    SUM(CASE WHEN hp.result = 'won' THEN COALESCE(hp.stake, 0) * hp.odds ELSE 0 END) AS payouts
             FROM h2h_prediction hp
             JOIN h2h_match hm ON hm.id = hp.match_id
             WHERE hm.matchday_id IN ($ph)
             GROUP BY hp.manager_id"
        );
        $q->execute($ids);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($totals[$r['manager_id']])) continue;
            $out[$r['manager_id']] = [
                'tips'    => (int) $r['tips'],
                'correct'   => (int) $r['correct'],
                'evaluated' => (int) $r['evaluated'],
                'stakes'  => (float) $r['stakes'],
                'payouts' => round((float) $r['payouts'], 2),
            ];
        }
        return $this->wrappedBetsCache = $out;
    }

    /**
     * Bieterduelle im Jahr: wen ein Manager am häufigsten überboten hat und von wem er am häufigsten überboten wurde →
     * {overbid: Duell|null, overbid_by: Duell|null}, Duell = {manager_id, manager_name, count, players:[displayname]
     * (bis zu 3, teuerstes Gebot zuerst)}. Überboten = in einer Transferphase mit Ende im Jahr hat sein Gebot auf einen
     * Spieler gewonnen (status success) und das des anderen verloren (lost), und seins war mindestens so hoch — wer
     * nur wegen Positionslimit oder Budget verlor, wurde nicht überboten. Gleich oft → der mit dem höchsten Gebot.
     * Nur ausgewertete Phasen (offene Gebote zählen nicht).
     */
    private function wrappedRivals(string $managerId): array
    {
        $out = ['overbid' => null, 'overbid_by' => null];
        $league = $this->wrappedLeague();
        if (!$league) return $out;
        $year = $this->wrappedConfig()['year'];
        $q = $this->con->prepare("SELECT id FROM transferwindow WHERE end_date >= ? AND end_date < ? AND end_date < NOW()");
        $q->execute([sprintf('%d-01-01 00:00:00', $year), sprintf('%d-01-01 00:00:00', $year + 1)]);
        $windows = $q->fetchAll(PDO::FETCH_COLUMN);
        if (!$windows) return $out;
        $ph = implode(',', array_fill(0, count($windows), '?'));
        $q = $this->wrappedCon($league)->prepare(
            "SELECT tw.manager_id AS winner, tl.manager_id AS loser, w.player_id, w.offer_value
             FROM offer w
             JOIN team tw ON tw.id = w.team_id
             JOIN offer l ON l.transferwindow_id = w.transferwindow_id AND l.player_id = w.player_id
                         AND l.status = 'lost' AND l.offer_value <= w.offer_value
             JOIN team tl ON tl.id = l.team_id
             WHERE w.status = 'success' AND w.transferwindow_id IN ($ph)
               AND (tw.manager_id = ? OR tl.manager_id = ?) AND tw.manager_id <> tl.manager_id"
        );
        $q->execute(array_merge($windows, [$managerId, $managerId]));
        $pairs = ['overbid' => [], 'overbid_by' => []];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            [$kind, $other] = $r['winner'] === $managerId ? ['overbid', $r['loser']] : ['overbid_by', $r['winner']];
            $pairs[$kind][$other]['count'] = ($pairs[$kind][$other]['count'] ?? 0) + 1;
            $pairs[$kind][$other]['top']   = max($pairs[$kind][$other]['top'] ?? 0, (int) $r['offer_value']);
            $pairs[$kind][$other]['bids'][] = [$r['player_id'], (int) $r['offer_value']];
        }
        $playerIds = [];
        foreach ($pairs as $kind => $list) {
            if (!$list) continue;
            uksort($list, fn($a, $b) => [$list[$b]['count'], $list[$b]['top']] <=> [$list[$a]['count'], $list[$a]['top']]);
            $other = array_key_first($list);
            $bids = $list[$other]['bids'];
            usort($bids, fn($a, $b) => $b[1] <=> $a[1]);
            $ids = array_slice(array_values(array_unique(array_column($bids, 0))), 0, 3);
            $playerIds = array_merge($playerIds, $ids);
            $out[$kind] = ['manager_id' => (string) $other, 'count' => $list[$other]['count'], 'players' => $ids];
        }
        if (!$out['overbid'] && !$out['overbid_by']) return $out;
        $managerIds = array_column(array_filter($out), 'manager_id');
        $q = $this->con->prepare('SELECT id, manager_name FROM manager WHERE id IN (' . implode(',', array_fill(0, count($managerIds), '?')) . ')');
        $q->execute($managerIds);
        $names = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        $displaynames = [];
        if ($playerIds) {
            $q = $this->con->prepare('SELECT id, displayname FROM player WHERE id IN (' . implode(',', array_fill(0, count($playerIds), '?')) . ')');
            $q->execute($playerIds);
            $displaynames = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($out as &$duel) {
            if (!$duel) continue;
            $duel['manager_name'] = $names[$duel['manager_id']] ?? null;
            $duel['players'] = array_values(array_filter(array_map(fn($id) => $displaynames[$id] ?? null, $duel['players'])));
        }
        unset($duel);
        return $out;
    }

    private ?array $wrappedTransfersCache = null;

    /**
     * Transfermarkt des Jahres je Manager, aus den Buchungen mit Datum im Jahr (beide Saisons zusammen) →
     * [manager_id => {purchases, sales, spent, earned, top_buy:{displayname, price}|null}]. Käufe = "Spielerkauf…"
     * (Gebot, Sofortkauf, Direktangebot), Verkäufe = "Spielerverkauf…" — Zulosungen und Tausch zählen nicht.
     * top_buy = teuerster Kauf (bei Gleichstand der frühere), der Name steht in der Buchung hinter dem Doppelpunkt.
     */
    private function wrappedTransfers(): array
    {
        if ($this->wrappedTransfersCache !== null) return $this->wrappedTransfersCache;
        $out = [];
        foreach (array_keys($this->wrappedRatingTotals()) as $id) {
            $out[$id] = ['purchases' => 0, 'sales' => 0, 'spent' => 0.0, 'earned' => 0.0, 'top_buy' => null];
        }
        $league = $this->wrappedLeague();
        if (!$league || !$out) return $this->wrappedTransfersCache = $out;

        $year = $this->wrappedConfig()['year'];
        $q = $this->wrappedCon($league)->prepare(
            "SELECT t.manager_id, tx.amount, tx.reason
             FROM `transaction` tx JOIN team t ON t.id = tx.team_id
             WHERE tx.created_at >= ? AND tx.created_at < ?
               AND (tx.reason LIKE 'Spielerkauf%' OR tx.reason LIKE 'Spielerverkauf%')
             ORDER BY tx.created_at"
        );
        $q->execute([sprintf('%d-01-01 00:00:00', $year), sprintf('%d-01-01 00:00:00', $year + 1)]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $m = $r['manager_id'];
            if (!isset($out[$m])) continue;
            $amount = (float) $r['amount'];
            if (strncmp($r['reason'], 'Spielerkauf', 11) === 0) {
                $price = -$amount;
                $out[$m]['purchases']++;
                $out[$m]['spent'] += $price;
                if ($out[$m]['top_buy'] === null || $price > $out[$m]['top_buy']['price']) {
                    $pos = strpos($r['reason'], ': ');
                    $out[$m]['top_buy'] = [
                        'displayname' => $pos === false ? null : substr($r['reason'], $pos + 2),
                        'price'       => $price,
                    ];
                }
            } else {
                $out[$m]['sales']++;
                $out[$m]['earned'] += $amount;
            }
        }
        return $this->wrappedTransfersCache = $out;
    }

    /**
     * Wie oft ein Manager am Spieltag Erster bzw. Letzter war — unter den gewerteten Teams (invalid = 0), bei
     * Gleichstand zählt es für alle → ['matchday_wins' => [manager_id => n], 'matchday_last' => [manager_id => n]].
     */
    private function wrappedMatchdayPlaces(array $managerIds): array
    {
        $wins = $last = array_fill_keys($managerIds, 0.0);
        $league = $this->wrappedLeague();
        $ids = $league ? $this->wrappedMatchdayIds() : [];
        if (!$ids || !$managerIds) return ['matchday_wins' => $wins, 'matchday_last' => $last];
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $q = $this->wrappedCon($league)->prepare(
            "SELECT t.manager_id, tr.matchday_id, tr.points
             FROM team_rating tr JOIN team t ON t.id = tr.team_id
             WHERE tr.invalid = 0 AND tr.matchday_id IN ($ph)"
        );
        $q->execute($ids);
        $byMatchday = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $byMatchday[$r['matchday_id']][$r['manager_id']] = (int) $r['points'];

        foreach ($byMatchday as $points) {
            $max = max($points);
            $min = min($points);
            foreach ($points as $managerId => $p) {
                if (!array_key_exists($managerId, $wins)) continue;
                if ($p === $max) $wins[$managerId]++;
                if ($p === $min) $last[$managerId]++;
            }
        }
        return ['matchday_wins' => $wins, 'matchday_last' => $last];
    }

    /**
     * Bester und schlechtester gewerteter Spieltag eines Managers im Jahr → ['best_matchday' => {number, season_id,
     * season}, 'worst_matchday' => …] (season = "2025/26"). Gleichstand → der jüngere Spieltag.
     */
    private function wrappedExtremeMatchdays(string $managerId, array $league): array
    {
        $ids = $this->wrappedMatchdayIds();
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $q = $this->con->prepare(
            "SELECT m.id, m.number, m.kickoff_date, m.season_id, s.start_date
             FROM matchday m JOIN season s ON s.id = m.season_id WHERE m.id IN ($ph)"
        );
        $q->execute($ids);
        $matchdays = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $matchdays[$m['id']] = $m;

        $q = $this->wrappedCon($league)->prepare(
            "SELECT tr.matchday_id, tr.points
             FROM team_rating tr JOIN team t ON t.id = tr.team_id
             WHERE t.manager_id = ? AND tr.invalid = 0 AND tr.matchday_id IN ($ph)"
        );
        $q->execute(array_merge([$managerId], $ids));
        $best = $worst = null;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $md = $matchdays[$r['matchday_id']] ?? null;
            if (!$md) continue;
            $points = (int) $r['points'];
            $newer  = fn(?array $o) => $o === null || $md['kickoff_date'] > $o['md']['kickoff_date'];
            if ($best === null || $points > $best['points'] || ($points === $best['points'] && $newer($best))) {
                $best = ['points' => $points, 'md' => $md];
            }
            if ($worst === null || $points < $worst['points'] || ($points === $worst['points'] && $newer($worst))) {
                $worst = ['points' => $points, 'md' => $md];
            }
        }

        $out = function (array $r): array {
            $year = (int) substr($r['md']['start_date'], 0, 4);
            return [
                'number'    => (int) $r['md']['number'],
                'season_id' => $r['md']['season_id'],
                'season'    => sprintf('%d/%02d', $year, ($year + 1) % 100),
            ];
        };
        $result = [];
        if ($best)  $result['best_matchday']  = $out($best);
        if ($worst) $result['worst_matchday'] = $out($worst);
        return $result;
    }

    private ?array $wrappedPlayerDataCache = null;

    /**
     * Aufstellungen und Bewertungen des Jahres, einmal geladen → ['bench_points' => [manager_id => Punkte],
     * 'bench_goals' => [manager_id => Tore], 'players' => [manager_id => [player_id => {points, matchdays}]]].
     * Bank = im Kader, an dem Spieltag aber nicht aufgestellt (team_lineup nominated = 0) — dort zählen nur positive
     * Punkte; players = aufgestellte Spieler (nominated = 1) mit Bewertung: Punkte für dieses Team und an wie vielen
     * Spieltagen. Werte aus player_rating (global), Kader aus team_lineup (Liga-DB), deshalb in zwei Abfragen.
     */
    private function wrappedPlayerData(): array
    {
        if ($this->wrappedPlayerDataCache !== null) return $this->wrappedPlayerDataCache;
        $managerIds  = array_keys($this->wrappedRatingTotals());
        $benchPoints = $benchGoals = array_fill_keys($managerIds, 0.0);
        $players     = [];
        $league = $this->wrappedLeague();
        $ids = $league ? $this->wrappedMatchdayIds() : [];
        if (!$ids || !$managerIds) {
            return $this->wrappedPlayerDataCache = ['bench_points' => $benchPoints, 'bench_goals' => $benchGoals, 'players' => []];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $q = $this->con->prepare(
            "SELECT player_id, matchday_id, COALESCE(points, 0) AS points, goals FROM player_rating WHERE matchday_id IN ($ph)"
        );
        $q->execute($ids);
        $ratings = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ratings[$r['matchday_id'] . '|' . $r['player_id']] = [(int) $r['points'], (int) $r['goals']];
        }

        $q = $this->wrappedCon($league)->prepare(
            "SELECT t.manager_id, tl.player_id, tl.matchday_id, tl.nominated
             FROM team_lineup tl
             JOIN team t ON t.id = tl.team_id
             WHERE tl.matchday_id IN ($ph)"
        );
        $q->execute($ids);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rating = $ratings[$r['matchday_id'] . '|' . $r['player_id']] ?? null;
            $m = $r['manager_id'];
            if (!$rating || !array_key_exists($m, $benchPoints)) continue;
            if ((int) $r['nominated'] === 1) {
                $pid = $r['player_id'];
                $players[$m][$pid]['points']    = ($players[$m][$pid]['points'] ?? 0) + $rating[0];
                $players[$m][$pid]['matchdays'] = ($players[$m][$pid]['matchdays'] ?? 0) + 1;
                $players[$m][$pid]['best']      = max($players[$m][$pid]['best'] ?? PHP_INT_MIN, $rating[0]);
            } else {
                $benchPoints[$m] += max(0, $rating[0]);
                $benchGoals[$m]  += $rating[1];
            }
        }
        return $this->wrappedPlayerDataCache = ['bench_points' => $benchPoints, 'bench_goals' => $benchGoals, 'players' => $players];
    }

    /**
     * Die punktbesten Spieler eines Managers (nur Punkte, die sie aufgestellt für ihn geholt haben) →
     * [{player_id, displayname, position, points, matchdays, photo_season_id}], beste zuerst (Gleichstand: mehr
     * Spieltage, Name). photo_season_id = jüngste Saison mit Foto, null ohne.
     */
    private function wrappedTopPlayers(string $managerId, int $limit = 3): array
    {
        return array_map(function ($p) { unset($p['best']); return $p; },
            array_slice($this->wrappedManagerPlayers($managerId), 0, $limit));
    }

    /**
     * Beste 11 des Jahres eines Managers: aus allen Spielern, die er an Spieltagen des Jahres aufgestellt hatte, die
     * gültige Formation (VALID_FORMATIONS) mit den meisten Punkten — je Spieler zählt nur sein bester Spieltag, an
     * dem er für ihn aufgestellt war (sonst wären Spieler, die in beiden Saisons bei ihm standen, mit doppelt so
     * vielen Einsätzen im Vorteil), jeder höchstens einmal → {formation ("4-3-3"), points, players:[wie
     * wrappedTopPlayers(), points = Punkte des besten Spieltags]} (Tor, Abwehr, Mittelfeld, Sturm; je Position nach
     * Punkten). Gleich viele Punkte in zwei Formationen → die erste aus VALID_FORMATIONS. null, wenn keine Formation
     * voll wird.
     */
    private function wrappedBestXi(string $managerId): ?array
    {
        $byPos = ['GOALKEEPER' => [], 'DEFENDER' => [], 'MIDFIELDER' => [], 'FORWARD' => []];
        foreach ($this->wrappedManagerPlayers($managerId) as $p) {
            $p['points'] = $p['best'];
            unset($p['best']);
            if (isset($byPos[$p['position']])) $byPos[$p['position']][] = $p;
        }
        foreach ($byPos as &$list) {
            usort($list, fn($a, $b) => [$b['points'], $b['matchdays'], $a['displayname']] <=> [$a['points'], $a['matchdays'], $b['displayname']]);
        }
        unset($list);
        $best = null;
        foreach (self::VALID_FORMATIONS as [$gk, $def, $mid, $fwd]) {
            $need = ['GOALKEEPER' => $gk, 'DEFENDER' => $def, 'MIDFIELDER' => $mid, 'FORWARD' => $fwd];
            $players = [];
            foreach ($need as $pos => $n) {
                if (count($byPos[$pos]) < $n) continue 2;
                $players = array_merge($players, array_slice($byPos[$pos], 0, $n));
            }
            $points = array_sum(array_column($players, 'points'));
            if ($best === null || $points > $best['points']) {
                $best = ['formation' => "$def-$mid-$fwd", 'points' => $points, 'players' => $players];
            }
        }
        return $best;
    }

    private array $wrappedManagerPlayersCache = [];

    /**
     * Alle Spieler, die ein Manager im Jahr aufgestellt hatte (mit Bewertung), mit Namen, Position und Foto → nach
     * Punkten für ihn absteigend (Gleichstand: mehr Spieltage, Name). position = aus der jüngsten Saison des Jahres,
     * bei zwei Zeilen einer Saison die aus der Division der Liga.
     */
    private function wrappedManagerPlayers(string $managerId): array
    {
        if (isset($this->wrappedManagerPlayersCache[$managerId])) return $this->wrappedManagerPlayersCache[$managerId];
        $ps = $this->wrappedPlayerData()['players'][$managerId] ?? [];
        $seasonIds = $this->wrappedSeasonIds();
        if (!$ps || !$seasonIds) return $this->wrappedManagerPlayersCache[$managerId] = [];
        $ids  = array_map('strval', array_keys($ps));
        $phS  = implode(',', array_fill(0, count($seasonIds), '?'));
        $phP  = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->con->prepare(
            "SELECT p.id, p.displayname,
                    (SELECT pis.season_id FROM player_in_season pis JOIN season s ON s.id = pis.season_id
                     WHERE pis.player_id = p.id AND pis.photo_uploaded = 1
                     ORDER BY s.start_date DESC LIMIT 1) AS photo_season_id,
                    (SELECT pis.position FROM player_in_season pis JOIN season s ON s.id = pis.season_id
                     WHERE pis.player_id = p.id AND pis.season_id IN ($phS)
                     ORDER BY s.start_date DESC, pis.division_id = ? DESC LIMIT 1) AS position
             FROM player p WHERE p.id IN ($phP)"
        );
        $q->execute(array_merge($seasonIds, [(string) ($this->wrappedLeague()['division_id'] ?? '')], $ids));
        $info = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $info[$r['id']] = $r;

        $rows = [];
        foreach ($ps as $pid => $p) {
            $rows[] = [
                'player_id'       => (string) $pid,
                'displayname'     => $info[$pid]['displayname'] ?? null,
                'position'        => $info[$pid]['position'] ?? null,
                'points'          => (int) $p['points'],
                'matchdays'       => (int) $p['matchdays'],
                'best'            => (int) $p['best'],
                'photo_season_id' => $info[$pid]['photo_season_id'] ?? null,
            ];
        }
        usort($rows, fn($a, $b) => [$b['points'], $b['matchdays'], $a['displayname']] <=> [$a['points'], $a['matchdays'], $b['displayname']]);
        return $this->wrappedManagerPlayersCache[$managerId] = $rows;
    }

    /**
     * Wert eines Managers im Vergleich: {value, average, rank (Wettkampf-Rang, 1 = höchster Wert), count, min, max,
     * above, tier}. tier = Gruppe für den Titel der Slide (1 = höchste Werte … 4 = niedrigste): die Liga wird am
     * Durchschnitt geteilt (above = so viele liegen auf oder über ihm), jede Seite in der Mitte ihres Wertebereichs
     * (Durchschnitt … max bzw. min … Durchschnitt) — nach Werten, nicht nach Plätzen: ein Ausreißer kann allein in der
     * äußeren Gruppe stehen, fast gleiche Werte landen nicht wegen eines Platzes in verschiedenen. So passt der Titel
     * immer zum Vergleichssatz ("mehr"/"weniger als der Durchschnitt"). Genau auf einer Grenze = die höhere Gruppe.
     */
    private function wrappedStat(array $values, string $managerId): array
    {
        $value   = (float) ($values[$managerId] ?? 0);
        $count   = count($values);
        $average = $count ? array_sum($values) / $count : 0.0;
        $rank    = 1 + count(array_filter($values, fn($v) => $v > $value));
        $above   = count(array_filter($values, fn($v) => $v >= $average));
        $min     = $count ? (float) min($values) : 0.0;
        $max     = $count ? (float) max($values) : 0.0;
        $tier = $value >= $average
            ? ($value >= ($average + $max) / 2 ? 1 : 2)
            : ($value >= ($min + $average) / 2 ? 3 : 4);
        return [
            'value'   => $value,
            'average' => round($average, 2),
            'rank'    => $rank,
            'count'   => $count,
            'min'     => $min,
            'max'     => $max,
            'above'   => $above,
            'tier'    => $tier,
        ];
    }

    /** IDs der abgeschlossenen Spieltage der Division der Liga mit Anpfiff im Jahr (ohne Division: 1. Bundesliga). */
    private function wrappedMatchdayIds(): array
    {
        $year = $this->wrappedConfig()['year'];
        $from = sprintf('%d-01-01 00:00:00', $year);
        $to   = sprintf('%d-01-01 00:00:00', $year + 1);

        $divisionId = $this->wrappedLeague()['division_id'] ?? null;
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
     * Summen aus team_rating je Manager über alle Spieltage des Jahres (beide Saisons zusammen) in der Liga des Wrapped:
     * [manager_id => {matchdays, points, goals, assists, clean_sheets, sds, red_cards, yellow_red_cards}].
     * Vergleichsgruppe = alle Manager mit mindestens einem gewerteten Spieltag im Jahr.
     */
    private function wrappedRatingTotals(): array
    {
        if ($this->wrappedRatingTotalsCache !== null) return $this->wrappedRatingTotalsCache;
        $league = $this->wrappedLeague();
        $ids = $league ? $this->wrappedMatchdayIds() : [];
        if (!$ids) return $this->wrappedRatingTotalsCache = [];

        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->wrappedCon($league)->prepare(
            "SELECT t.manager_id,
                    SUM(tr.invalid = 0)                    AS matchdays,
                    COALESCE(SUM(tr.points), 0)            AS points,
                    COALESCE(SUM(tr.goals), 0)             AS goals,
                    COALESCE(SUM(tr.assists), 0)           AS assists,
                    COALESCE(SUM(tr.clean_sheet), 0)       AS clean_sheets,
                    COALESCE(SUM(tr.sds), 0)               AS sds,
                    COALESCE(SUM(tr.red_cards), 0)         AS red_cards,
                    COALESCE(SUM(tr.yellow_red_cards), 0)  AS yellow_red_cards,
                    MAX(CASE WHEN tr.invalid = 0 THEN tr.points END) AS best_matchday,
                    MIN(CASE WHEN tr.invalid = 0 THEN tr.points END) AS worst_matchday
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

    /** GET /wrapped/managers (Admin, UI-Test) — die Vergleichsgruppe: [{manager_id, manager_name}] nach Name. */
    public function getWrappedManagers(): array
    {
        $ids = array_keys($this->wrappedRatingTotals());
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->con->prepare("SELECT id AS manager_id, manager_name FROM manager WHERE id IN ($ph) ORDER BY manager_name");
        $q->execute($ids);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * GET /wrapped/overview (Admin, UI-Test) — alle Werte je Kategorie, um die Titel-Gruppen zu prüfen:
     * {year, managers:[{manager_id, manager_name}], stats:{key:{average, min, max, count, above,
     * values:[{manager_id, value, rank, tier}] (nach Wert absteigend)}}} — dieselbe Rechnung wie GET /wrapped.
     */
    public function getWrappedOverview(): array
    {
        $totals = $this->wrappedRatingTotals();
        $stats  = [];
        foreach ($this->wrappedCategories($totals) as $key => $values) {
            $rows = [];
            $stat = null;
            foreach (array_keys($values) as $managerId) {
                $stat   = $this->wrappedStat($values, (string) $managerId);
                $rows[] = ['manager_id' => (string) $managerId, 'value' => $stat['value'], 'rank' => $stat['rank'], 'tier' => $stat['tier']];
            }
            usort($rows, fn($a, $b) => $b['value'] <=> $a['value']);
            $stats[$key] = [
                'average' => $stat['average'] ?? 0.0,
                'min'     => $stat['min'] ?? 0.0,
                'max'     => $stat['max'] ?? 0.0,
                'count'   => count($rows),
                'above'   => $stat['above'] ?? 0,
                'values'  => $rows,
            ];
        }
        return [
            'year'     => $this->wrappedConfig()['year'],
            'managers' => $this->getWrappedManagers(),
            'stats'    => $stats,
        ];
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
