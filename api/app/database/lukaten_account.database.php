<?php

/**
 * Lukaten-Konto — Lukaten sind das eine Zahlungsmittel der App (Konzept: docs/lukaten-economy-concept.md).
 * Referenzpunkt: 1 Eintrag = 1 Lukate ≈ 1 Cent. Ein Konto je Manager, unabhängig von Liga und Saison.
 *
 * Kontostand = Kontobuch + Tipps − alte Shop-Käufe
 *   Kontobuch        lukaten_transaction (globale DB): Startbonus, Einträge, Euro-Käufe, Pack-Käufe, Spielhalle — je Bewegung
 *                    eine Zeile, der Schlüssel (source_key) ist je Manager eindeutig und macht jede Buchung idempotent.
 *   Tipps            live aus h2h_prediction aller Ligen des Managers: −Einsätze + Einsatz × Quote der gewonnenen.
 *                    Bewusst nicht ins Kontobuch gespiegelt — Tipp-Tabelle (Liga-DB) und Kontobuch (globale DB)
 *                    lassen sich nicht in einer Transaktion halten, so kann nichts auseinanderlaufen.
 *   alte Shop-Käufe  sticker_shop_purchase der Liga-DBs (Käufe vor der Umstellung); neue Käufe stehen im Kontobuch.
 * Gezählt wird ab der Saison der Umstellung (since_season). Je Saison gibt es einen Startbonus je Manager — einen,
 * egal in wie vielen Ligen er spielt. Wer nur in einer Liga spielt, hat damit im Moment der Umstellung genau so
 * viele Lukaten wie vorher (dort wurde mit 100 je Liga und Saison gerechnet). Wer in mehreren Ligen spielt, hat
 * jetzt ein Konto mit einem Startbonus, von dem die Tipps und Käufe aller seiner Ligen abgehen.
 */
trait LukatenAccountTrait
{
    /** Regeln und Preise — hier an einer Stelle, bis sie endgültig feststehen. */
    protected function lukatenAccountConfig(): array
    {
        return [
            'since_season'  => '2026-07-01', // Start der Saison der Umstellung: ab ihr zählen Tipps und alte Shop-Käufe zum Konto
            'season_bonus'  => 100,          // Startbonus je Manager und Saison (einer, unabhängig von der Zahl der Ligen)
            'entries_since' => '2026-10-07', // Lukaten für Einträge: nur Spieltage mit Anpfiff ab diesem Tag
            'max_payout'    => null,         // Obergrenze für den möglichen Gewinn eines Tipps (Einsatz × Quote); null = keine
            // Pack-Preise im Klebrigsten-Shop (Schlüssel wie StickerShopTrait::stickerShopOffers()). Maßstab: ein ganzer
            // Spieltag Einträge (rund 500 Lukaten) = 5 normale Packs, 15 Sticker — gut die Hälfte dessen, was ein aktiver
            // Manager in einer Woche ohnehin zieht (rund 25). Mit 60 je Pack hätten Einträge das Tempo verdoppelt.
            // Leiter 100/200/500/300: das Vereins-Pack ist der schnellste Weg zu fehlenden Karten (5 garantiert neu aus einem
            // gewählten Verein) und kostet deshalb je neuer Karte so viel wie das Big Pack. Direkt gegen Euro gibt es je
            // Angebot +50 % (Special) bis +113 % (Kiste) mehr als über gekaufte Lukaten (Vergleich: /verwaltung/ui-tests → Preise).
            // Grundpreise — es gilt Grundpreis × Faktor der Preisstufe (price_levels), gerundet auf ganze Lukaten
            'pack_prices'   => ['l-small' => 100, 'l-big' => 200, 'l-club' => 500, 'l-special' => 300],
            // Preisstufen nach der Menge im Umlauf (alle Kontostände zusammen): [ab Lukaten, Faktor]. Damit am Saisonende
            // gehortete Lukaten nicht übermäßig viele Packs kaufen. Träge: neue Stufe täglich und nach jedem Spieltagsabschluss,
            // maßgeblich das Mittel der letzten 7 Tagesstände, höchstens eine Stufe pro Tag, zurück erst 10 % unter der
            // Schwelle (getLukatenPriceLevel(), refreshLukatenPriceLevel()).
            'price_levels'            => [[0, 1.0], [4000, 1.25], [8000, 1.5], [12000, 2.0]],
            'price_level_days'        => 7,
            'price_level_down_margin' => 0.10,
            // Lukaten gegen Euro [Cent, Lukaten]: 1 Lukate ≈ 1 Cent, mit jedem größeren Bündel etwas mehr je Euro
            // (+0 / +6 / +10 / +14 %). Die Schlüssel sind fest (stehen in sticker_eur_purchase), lk-300 bringt 320.
            'eur_bundles'   => ['lk-200' => [199, 200], 'lk-300' => [299, 320], 'lk-550' => [499, 550], 'lk-800' => [699, 800]],
        ];
    }

    private ?bool $lukatenReadyCache = null;
    private ?array $lukatenPriceLevelCache = null;
    private ?array $lukatenSeasonCache = null;
    private array $lukatenLeagueCons = [];
    private array $lukatenSynced = [];

    /**
     * Führt $fn unter dem Lock je Manager aus (GET_LOCK auf der globalen Verbindung): Pack-Kauf, Tipp-Einsatz und
     * Spielhalle prüfen erst den Kontostand und buchen dann — ohne Lock ließe sich dasselbe Guthaben parallel zweimal
     * ausgeben. Kommt der Lock nicht innerhalb von 5 s zustande, läuft $fn nicht: Rückgabe ['error' => 409, 'message'].
     * MySQL-Lock-Namen sind auf 64 Zeichen begrenzt, deshalb gehasht.
     */
    protected function withLukatenLock(string $managerId, callable $fn): array
    {
        $lock = 'lukaten:' . md5($managerId);
        $q = $this->con->prepare("SELECT GET_LOCK(?, 5)");
        $q->execute([$lock]);
        if ((int) $q->fetchColumn() !== 1) {
            return ['error' => 409, 'message' => 'Gerade läuft schon eine andere Buchung – bitte gleich noch einmal versuchen'];
        }
        try {
            return $fn();
        } finally {
            $this->con->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]);
        }
    }

    /** Kontobuch vorhanden? (Migration) — je Request einmal geprüft. */
    private function lukatenLedgerReady(): bool
    {
        if ($this->lukatenReadyCache !== null) return $this->lukatenReadyCache;
        try {
            $this->con->query("SELECT 1 FROM lukaten_transaction LIMIT 1");
            return $this->lukatenReadyCache = true;
        } catch (\Throwable $e) {
            return $this->lukatenReadyCache = false;
        }
    }

    /**
     * Eine Bewegung buchen (+ Gutschrift, − Ausgabe). Ein zweiter Versuch mit demselben Schlüssel bucht nichts —
     * true, wenn neu gebucht wurde.
     */
    private function bookLukaten(string $managerId, float $amount, string $source, string $sourceKey,
                                 ?string $seasonId = null, ?string $packId = null): bool
    {
        $q = $this->con->prepare(
            "INSERT IGNORE INTO lukaten_transaction (manager_id, amount, source, source_key, season_id, pack_id)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $q->execute([$managerId, $amount, $source, $sourceKey, $seasonId, $packId]);
        return $q->rowCount() > 0;
    }

    /** Saisons, die zum Konto zählen: [id => start_date], älteste (Saison der Umstellung) zuerst. */
    private function lukatenSeasons(): array
    {
        if ($this->lukatenSeasonCache !== null) return $this->lukatenSeasonCache;
        $q = $this->con->prepare("SELECT id, start_date FROM season WHERE start_date >= ? ORDER BY start_date ASC");
        $q->execute([$this->lukatenAccountConfig()['since_season']]);
        return $this->lukatenSeasonCache = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Ligen, in denen der Manager aktives Mitglied ist: [{id, name, db_name, joined_at}]. */
    private function lukatenLeagues(string $managerId): array
    {
        $q = $this->con->prepare(
            "SELECT l.id, l.name, l.db_name, ml.joined_at FROM manager_league ml JOIN league l ON l.id = ml.league_id
             WHERE ml.manager_id = ? AND ml.status = 'active' AND l.db_name IS NOT NULL AND l.db_name != ''"
        );
        $q->execute([$managerId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Verbindung zur Liga-DB — die bestehende, falls es die Liga des Requests ist; sonst je Liga einmal geöffnet. */
    private function lukatenLeagueConnection(array $league): PDO
    {
        if ($this->con_league && ($GLOBALS['auth_league_id'] ?? null) === $league['id']) return $this->con_league;
        return $this->lukatenLeagueCons[$league['id']]
            ??= $this->createConnection($_ENV['DB_HOST'], $league['db_name'], $_ENV['DB_USER'], $_ENV['DB_PASSWORD']);
    }

    /**
     * Bringt das Kontobuch auf den Stand (beim Abruf, wie das Tages-Pack): der Startbonus der laufenden Saison,
     * einer je Manager (season:{season_id}). Der Startbonus der Saison der Umstellung wird immer nachgetragen —
     * ihre Tipps und Shop-Käufe zählen zum Konto, auch wenn der erste Abruf erst später kommt.
     */
    private function syncLukatenAccount(string $managerId): void
    {
        if (isset($this->lukatenSynced[$managerId])) return; // je Request einmal
        $this->lukatenSynced[$managerId] = true;
        $seasons = $this->lukatenSeasons();
        if (!$seasons) return;
        $leagues = $this->lukatenLeagues($managerId);
        if (!$leagues) return; // ohne Liga kein Guthaben
        $bonus     = (float) $this->lukatenAccountConfig()['season_bonus'];
        $cutoverId = array_key_first($seasons);
        // Saison der Umstellung — nicht für Manager, die erst in einer späteren Saison dazugekommen sind
        $nextStart = array_values($seasons)[1] ?? null;
        $joined    = min(array_map(fn($l) => $l['joined_at'] === null ? '' : substr((string) $l['joined_at'], 0, 10), $leagues));
        if ($nextStart === null || $joined < $nextStart) {
            $this->bookLukaten($managerId, $bonus, 'season_bonus', "season:$cutoverId", $cutoverId);
        }
        $activeId = $this->getActiveSeasonId();
        if ($activeId !== null && $activeId !== $cutoverId && isset($seasons[$activeId])) {
            $this->bookLukaten($managerId, $bonus, 'season_bonus', "season:$activeId", $activeId);
        }
    }

    /**
     * Fehlt in dieser Liga-DB nur die Tabelle oder Spalte (Liga ohne H2H-Tipps bzw. ohne Shop-Migration)? Dann zählt
     * die Liga an dieser Stelle nicht mit. Jeder andere Fehler muss durchschlagen — ein stillschweigend zu hoher
     * Kontostand ließe sich ausgeben.
     */
    private function lukatenFeatureMissing(\Throwable $e): bool
    {
        return $e instanceof \PDOException && in_array($e->getCode(), ['42S02', '42S22'], true);
    }

    /**
     * Bestandteile des Kontostands: ledger (Summe des Kontobuchs), stakes/payouts (Tipps seit der Umstellung, alle
     * Ligen), legacy_shop (alte Shop-Käufe) und balance. $excludeMatchId lässt den eigenen Einsatz auf genau dieses
     * Match aus — nötig, um beim Ändern eines Einsatzes den vollen Rahmen zu prüfen.
     */
    private function lukatenParts(string $managerId, ?string $excludeMatchId = null): array
    {
        $lq = $this->con->prepare("SELECT COALESCE(SUM(amount), 0) FROM lukaten_transaction WHERE manager_id = ?");
        $lq->execute([$managerId]);
        $parts = ['ledger' => (float) $lq->fetchColumn(), 'stakes' => 0.0, 'payouts' => 0.0, 'legacy_shop' => 0.0];

        $seasonIds = array_keys($this->lukatenSeasons());
        if ($seasonIds) {
            $in = implode(',', array_fill(0, count($seasonIds), '?'));
            foreach ($this->lukatenLeagues($managerId) as $league) {
                $db = $this->lukatenLeagueConnection($league);
                try {
                    $bq = $db->prepare(
                        "SELECT hp.match_id, hp.stake, hp.odds, hp.result
                         FROM h2h_prediction hp JOIN h2h_match hm ON hm.id = hp.match_id
                         WHERE hp.manager_id = ? AND hp.stake IS NOT NULL AND hm.season_id IN ($in)"
                    );
                    $bq->execute([$managerId, ...$seasonIds]);
                    foreach ($bq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        if ($excludeMatchId !== null && $r['match_id'] === $excludeMatchId) continue;
                        $parts['stakes'] += (float) $r['stake'];
                        // result kommt von der DB mitunter mit eingestreuten Null-Bytes (siehe getH2HPredictionState())
                        if (str_replace("\0", '', (string) $r['result']) === 'won') {
                            $parts['payouts'] += (float) $r['stake'] * (float) $r['odds'];
                        }
                    }
                } catch (\Throwable $e) {
                    if (!$this->lukatenFeatureMissing($e)) throw $e; // sonst: Liga ohne H2H-Tipps
                }
                try {
                    $sq = $db->prepare("SELECT COALESCE(SUM(price), 0) FROM sticker_shop_purchase WHERE manager_id = ? AND season_id IN ($in)");
                    $sq->execute([$managerId, ...$seasonIds]);
                    $parts['legacy_shop'] += (float) $sq->fetchColumn();
                } catch (\Throwable $e) {
                    if (!$this->lukatenFeatureMissing($e)) throw $e; // sonst: Liga ohne Shop-Tabelle (migrate_sticker_shop.sql)
                }
            }
        }

        $parts['balance'] = round($parts['ledger'] - $parts['stakes'] + $parts['payouts'] - $parts['legacy_shop'], 2);
        return $parts;
    }

    /** Kontostand des Managers. Ohne Kontobuch (Migration fehlt) 0. */
    public function getLukatenBalance(string $managerId, ?string $excludeMatchId = null): float
    {
        if ($managerId === '' || !$this->lukatenLedgerReady()) return 0.0;
        $this->syncLukatenAccount($managerId);
        return $this->lukatenParts($managerId, $excludeMatchId)['balance'];
    }

    /** GET /lukaten — Kontostand für die Anzeige (Topbar): {ready, balance}. */
    public function getLukatenState(string $managerId): array
    {
        $ready = $this->lukatenLedgerReady();
        return ['ready' => $ready, 'balance' => $ready ? $this->getLukatenBalance($managerId) : null];
    }

    /**
     * SQL-Bedingung für maintainer_contribution mc: welche Zeilen als Eintrag zählen. Das sind alle — Einsatz und
     * Note gehören je Bewertung einem Manager, die Statistik jedem, von dem eine gültige Angabe stammt
     * (PlayerRatingTrait::assignContribution()). Bei Einsatz und Note fängt die Bedingung zusätzlich Zeilen aus
     * der Zeit davor ab (mehrere Manager für denselben Wert): dort zählt nur die früheste.
     */
    private function lukatenFirstEntrySql(): string
    {
        return "(mc.contribution_type = 'stats' OR NOT EXISTS (
                    SELECT 1 FROM maintainer_contribution o
                    WHERE o.player_rating_id = mc.player_rating_id AND o.contribution_type = mc.contribution_type
                      AND (o.created_at < mc.created_at OR (o.created_at = mc.created_at AND o.id < mc.id))))";
    }

    /**
     * Beim Spieltagsabschluss (PATCH /matchday/:id completed=true): je Eintrag zu einer Bewertung dieses Spieltags
     * 1 Lukate — eine Buchung je Manager und Spieltag (entries:{matchday_id}), erneutes Abschließen bucht nichts
     * doppelt. Ein Eintrag ist eine Zeile in maintainer_contribution (Einsatz, Note oder Statistik eines Spielers)
     * und gehört dem, dessen Wert beim Abschluss gilt: Wer Einsatz oder Note korrigiert, übernimmt den Eintrag,
     * der Vorgänger bekommt nichts; bei der Statistik hat jeder einen Eintrag, von dem eine gültige Angabe stammt
     * (PlayerRatingTrait::assignContribution()). Gezählt wird erst beim Abschluss, bis dahin kann ein Eintrag also
     * noch wechseln. Nur Spieltage mit Anpfiff ab entries_since. Rückgabe: [manager_id => Lukaten].
     */
    public function creditLukatenEntriesForMatchday(string $matchdayId): array
    {
        if (!$this->lukatenLedgerReady()) return [];
        $mq = $this->con->prepare("SELECT number, season_id, kickoff_date FROM matchday WHERE id = ?");
        $mq->execute([$matchdayId]);
        $md = $mq->fetch(PDO::FETCH_ASSOC);
        if (!$md || $md['kickoff_date'] === null || substr((string) $md['kickoff_date'], 0, 10) < $this->lukatenAccountConfig()['entries_since']) {
            return [];
        }

        $q = $this->con->prepare(
            "SELECT mc.manager_id, COUNT(*) AS cnt
             FROM maintainer_contribution mc
             JOIN player_rating pr ON pr.id = mc.player_rating_id
             WHERE pr.matchday_id = ? AND {$this->lukatenFirstEntrySql()}
             GROUP BY mc.manager_id"
        );
        $q->execute([$matchdayId]);

        $credited = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $count = (int) $r['cnt'];
            if ($count <= 0 || !$this->bookLukaten($r['manager_id'], (float) $count, 'entries', "entries:$matchdayId", $md['season_id'])) continue;
            $credited[$r['manager_id']] = $count;
            try {
                $this->createNotification(
                    $r['manager_id'], "Spieltag {$md['number']}: +$count Lukaten",
                    "Für deine $count " . ($count === 1 ? 'Eintrag' : 'Einträge') . " bei Noten, Einsätzen und Statistik.", null
                );
            } catch (\Throwable $e) {
                error_log('creditLukatenEntriesForMatchday notify: ' . $e->getMessage());
            }
        }
        return $credited;
    }

    /**
     * Einträge des Managers auf noch nicht abgeschlossenen Spieltagen — sie werden beim Abschluss gebucht.
     * Je Art (participation = Einsatz, note = Note, stats = Statistik). Bis zum Abschluss können sie noch an
     * jemanden übergehen, der den Wert korrigiert. Ein Spieltag, für den er schon eine Buchung hat (abgeschlossen
     * und wieder geöffnet), zählt nicht mehr — da kommt nichts dazu.
     */
    private function lukatenPendingEntries(string $managerId): array
    {
        $byType = ['participation' => 0, 'note' => 0, 'stats' => 0];
        try {
            $bq = $this->con->prepare("SELECT source_key FROM lukaten_transaction WHERE manager_id = ? AND source = 'entries'");
            $bq->execute([$managerId]);
            $booked = array_flip($bq->fetchAll(PDO::FETCH_COLUMN)); // 'entries:{matchday_id}'

            $q = $this->con->prepare(
                "SELECT pr.matchday_id, mc.contribution_type, COUNT(*) AS cnt
                 FROM maintainer_contribution mc
                 JOIN player_rating pr ON pr.id = mc.player_rating_id
                 JOIN matchday md ON md.id = pr.matchday_id
                 WHERE mc.manager_id = ? AND md.completed = 0 AND md.kickoff_date >= ? AND {$this->lukatenFirstEntrySql()}
                 GROUP BY pr.matchday_id, mc.contribution_type"
            );
            $q->execute([$managerId, $this->lukatenAccountConfig()['entries_since']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!isset($booked["entries:{$r['matchday_id']}"])) $byType[$r['contribution_type']] += (int) $r['cnt'];
            }
        } catch (\Throwable $e) {
            // Einträge nicht lesbar → 0
        }
        return ['count' => array_sum($byType), 'by_type' => $byType];
    }

    /** Lukaten-Bündel gegen Euro: [key => {name, price_cents, lukaten}]. */
    protected function lukatenEurBundles(): array
    {
        $bundles = [];
        foreach ($this->lukatenAccountConfig()['eur_bundles'] as $key => [$cents, $lukaten]) {
            $bundles[$key] = ['name' => "$lukaten Lukaten", 'price_cents' => $cents, 'lukaten' => $lukaten];
        }
        return $bundles;
    }

    /**
     * GET /lukaten/account — das Konto im Einzelnen (Seite /lukaten): Kontostand, Summen je Herkunft, Einträge der
     * laufenden Spieltage (noch nicht gebucht), die Buchungen des Kontobuchs, Regeln mit Preisen und die eigenen
     * offenen Euro-Zahlungen.
     */
    public function getLukatenAccount(string $managerId): array
    {
        if (!$this->lukatenLedgerReady()) return ['ready' => false, 'balance' => null];
        $this->syncLukatenAccount($managerId);
        $parts = $this->lukatenParts($managerId);
        $cfg   = $this->lukatenAccountConfig();

        $tq = $this->con->prepare("SELECT source, SUM(amount) AS amount FROM lukaten_transaction WHERE manager_id = ? GROUP BY source");
        $tq->execute([$managerId]);
        $bySource = array_map('floatval', $tq->fetchAll(PDO::FETCH_KEY_PAIR));

        $lq = $this->con->prepare(
            "SELECT lt.source, lt.source_key, lt.amount, lt.created_at, s.start_date AS season_start,
                    sp.pack_kind, c.name AS club_name
             FROM lukaten_transaction lt
             LEFT JOIN season s ON s.id = lt.season_id
             LEFT JOIN sticker_pack sp ON sp.id = lt.pack_id
             LEFT JOIN club c ON c.id = sp.club_id
             WHERE lt.manager_id = ? AND lt.source != 'slot'
             ORDER BY lt.created_at DESC, lt.id DESC LIMIT 50"
        );
        $lq->execute([$managerId]);
        $rows = $lq->fetchAll(PDO::FETCH_ASSOC);
        // Drehs in der Spielhalle: eine Buchung je Dreh — im Kontoauszug je Tag zu einer Zeile zusammengefasst
        $gq = $this->con->prepare(
            "SELECT 'slot' AS source, NULL AS source_key, SUM(amount) AS amount, MAX(created_at) AS created_at,
                    NULL AS season_start, NULL AS pack_kind, NULL AS club_name, COUNT(*) AS spins
             FROM lukaten_transaction WHERE manager_id = ? AND source = 'slot'
             GROUP BY DATE(created_at) ORDER BY DATE(created_at) DESC LIMIT 50"
        );
        $gq->execute([$managerId]);
        $rows = array_merge($rows, $gq->fetchAll(PDO::FETCH_ASSOC));
        usort($rows, fn($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        $rows = array_slice($rows, 0, 50);

        // der Spieltag steht bei Einträgen und beim Glücksrad als ID im Buchungsschlüssel (entries:/wheel:{matchday_id})
        $keyPart = fn(array $r, int $i) => explode(':', (string) $r['source_key'])[$i] ?? '';
        $byMatchday = fn(array $r) => in_array($r['source'], ['entries', 'wheel'], true);
        $matchdayIds = array_values(array_unique(array_map(fn($r) => $keyPart($r, 1), array_filter($rows, $byMatchday))));
        $mdNumbers = [];
        if ($matchdayIds) {
            $mq = $this->con->prepare('SELECT id, number FROM matchday WHERE id IN (' . implode(',', array_fill(0, count($matchdayIds), '?')) . ')');
            $mq->execute($matchdayIds);
            $mdNumbers = $mq->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $kinds   = $this->stickerPackKinds();
        $bundles = $this->lukatenEurBundles();

        $transactions = array_map(fn($r) => [
            'source'          => $r['source'],
            'amount'          => (float) $r['amount'],
            'created_at'      => $r['created_at'],
            'season_start'    => $r['season_start'],
            'matchday_number' => $byMatchday($r) && isset($mdNumbers[$keyPart($r, 1)]) ? (int) $mdNumbers[$keyPart($r, 1)] : null,
            'pack_name'       => $r['source'] === 'pack' ? ($kinds[$r['pack_kind']]['name'] ?? null) : null,
            'club_name'       => $r['club_name'],
            'spins'           => isset($r['spins']) ? (int) $r['spins'] : null,
        ], $rows);

        $offers = $this->stickerShopOffers();
        $eur    = $this->getStickerEurState($managerId, $this->getActiveSeasonId());
        return [
            'ready'   => true,
            'balance' => $parts['balance'],
            'totals'  => [
                'start'   => $bySource['season_bonus'] ?? 0.0,
                // inkl. Glücksrad ("Dreh den Nils") — es vervielfacht die Lukaten für Einträge
                'entries' => ($bySource['entries'] ?? 0.0) + ($bySource['wheel'] ?? 0.0),
                'eur'     => ($bySource['eur'] ?? 0.0) + ($bySource['eur_cancel'] ?? 0.0),
                'packs'   => ($bySource['pack'] ?? 0.0) - $parts['legacy_shop'],
                'stakes'  => -$parts['stakes'],
                'payouts' => $parts['payouts'],
                'slot'    => $bySource['slot'] ?? 0.0,
            ],
            'pending_entries' => $this->lukatenPendingEntries($managerId),
            'transactions'    => $transactions,
            'rules' => [
                'season_bonus' => $cfg['season_bonus'],
                'max_payout'   => $cfg['max_payout'],
                'packs'        => array_values(array_map(
                    fn($o) => ['kind' => $o['kind'], 'name' => $o['name'], 'size' => $o['size'], 'price' => $o['price']], $offers)),
                'eur_bundles'  => array_map(
                    fn($key, $b) => ['key' => $key, 'amount_cents' => $b['price_cents'], 'lukaten' => $b['lukaten']], array_keys($bundles), $bundles),
            ],
            'eur' => [
                'available' => $eur['available'],
                'paypal_me' => $eur['paypal_me'],
                'pending'   => array_values(array_filter($eur['pending'], fn($p) => isset($bundles[$p['offer_key']]))),
            ],
        ];
    }

    /**
     * GET /lukaten/overview (Admin) — alle Konten: je aktivem Manager mit Liga der Kontostand und woher er kommt,
     * dazu die Summen (in_circulation = alle Kontostände zusammen). stakes/payouts = alle Einsätze und alle
     * ausgezahlten Tippgewinne dieser Konten, auch offene Einsätze — daraus die Bank als Gegenseite der Tipps;
     * der Shop ist die Gegenseite der Pack-Käufe (−packs). Bringt dabei jedes Konto auf den Stand.
     */
    public function getLukatenOverview(): array
    {
        if (!$this->lukatenLedgerReady()) return ['ready' => false, 'accounts' => [], 'totals' => null];

        $mq = $this->con->query(
            "SELECT DISTINCT m.id, m.manager_name FROM manager m
             JOIN manager_league ml ON ml.manager_id = m.id AND ml.status = 'active'
             WHERE m.status = 'active' ORDER BY m.manager_name"
        );
        $sq = $this->con->prepare("SELECT source, SUM(amount) FROM lukaten_transaction WHERE manager_id = ? GROUP BY source");
        // Spielhalle brutto: das Kontobuch kennt je Dreh nur Gewinn − Einsatz, Einsätze und Gewinne stehen in slot_spin
        $slotSpins = [];
        try {
            $slotSpins = $this->con->query("SELECT manager_id, SUM(stake) AS stakes, SUM(payout) AS payouts FROM slot_spin GROUP BY manager_id")
                ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // Tabelle fehlt (Migration 2026-10-27_slot_spin.sql) — dann gibt es auch keine Drehs
        }

        $accounts = [];
        $totals = ['in_circulation' => 0.0, 'start' => 0.0, 'entries' => 0.0, 'wheel' => 0.0, 'eur' => 0.0, 'packs' => 0.0, 'bets' => 0.0,
                   'slot' => 0.0, 'stakes' => 0.0, 'payouts' => 0.0, 'slot_stakes' => 0.0, 'slot_payouts' => 0.0];
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $this->syncLukatenAccount($m['id']);
            $parts = $this->lukatenParts($m['id']);
            $sq->execute([$m['id']]);
            $src = array_map('floatval', $sq->fetchAll(PDO::FETCH_KEY_PAIR));
            $row = [
                'manager_id'   => $m['id'],
                'manager_name' => $m['manager_name'],
                'balance'      => $parts['balance'],
                'start'        => $src['season_bonus'] ?? 0.0,
                'entries'      => $src['entries'] ?? 0.0,
                'wheel'        => $src['wheel'] ?? 0.0, // Glücksrad "Dreh den Nils": was es zu den Einträgen dazu- bzw. abgezogen hat
                'eur'          => ($src['eur'] ?? 0.0) + ($src['eur_cancel'] ?? 0.0),
                'packs'        => ($src['pack'] ?? 0.0) - $parts['legacy_shop'],
                'bets'         => round($parts['payouts'] - $parts['stakes'], 2),
                'slot'         => $src['slot'] ?? 0.0,
            ];
            $accounts[] = $row;
            $totals['in_circulation'] += $row['balance'];
            foreach (['start', 'entries', 'wheel', 'eur', 'packs', 'bets', 'slot'] as $k) $totals[$k] += $row[$k];
            $totals['stakes']  += $parts['stakes'];
            $totals['payouts'] += $parts['payouts'];
            $totals['slot_stakes']  += (float) ($slotSpins[$m['id']]['stakes'] ?? 0);
            $totals['slot_payouts'] += (float) ($slotSpins[$m['id']]['payouts'] ?? 0);
        }
        usort($accounts, fn($a, $b) => $b['balance'] <=> $a['balance'] ?: strcmp($a['manager_name'], $b['manager_name']));
        return [
            'ready' => true, 'accounts' => $accounts, 'totals' => array_map(fn($v) => round($v, 2), $totals),
            'price_level' => $this->lukatenPriceLevelOverview(),
        ];
    }

    /**
     * GET /lukaten/history (Admin) — Verlauf: wie viele Lukaten an jedem Tag seit dem Stichtag (since_season) auf den
     * Konten lagen, je Manager, dazu Bank (Gegenseite der Tipps: Einsätze − ausgezahlte Gewinne) und Shop (für Packs
     * ausgegeben). Aus denselben Quellen wie der Kontostand, nach Tag aufsummiert:
     *   Kontobuch          Tag der Buchung (Pack-Käufe gehen zugleich an den Shop); der Startbonus zählt ab dem
     *                      ersten Tag seiner Saison — gebucht wird er technisch erst beim ersten Kontoabruf
     *   Tipp-Einsätze      Tag, an dem der Tipp abgegeben wurde (gehen an die Bank)
     *   Tippgewinne        Tag des Anpfiffs des Spieltags — einen Zeitpunkt der Auswertung gibt es nicht, der
     *                      Abschluss liegt meist ein paar Tage danach (kommen von der Bank)
     *   alte Shop-Käufe    Tag des Kaufs (gehen an den Shop)
     * Die Werte je Tag sind Stände am Tagesende; der letzte Tag entspricht GET /lukaten/overview.
     */
    public function getLukatenHistory(): array
    {
        $since = $this->lukatenAccountConfig()['since_season'];
        if (!$this->lukatenLedgerReady()) return ['ready' => false, 'since' => $since, 'days' => [], 'managers' => [], 'bank' => [], 'shop' => [], 'arcade' => []];

        $mq = $this->con->query(
            "SELECT DISTINCT m.id, m.manager_name FROM manager m
             JOIN manager_league ml ON ml.manager_id = m.id AND ml.status = 'active'
             WHERE m.status = 'active' ORDER BY m.manager_name"
        );
        $names = $mq->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (array_keys($names) as $managerId) $this->syncLukatenAccount($managerId);

        $today = date('Y-m-d');
        $days = [];
        for ($t = strtotime($since); $t <= strtotime($today); $t = strtotime('+1 day', $t)) $days[] = date('Y-m-d', $t);
        $index = array_flip($days);
        $last = count($days) - 1;
        // Bewegung auf den Tag legen; was vor dem Stichtag oder (Anpfiff eines laufenden Spieltags) nach heute liegt, an den Rand
        $at = function (?string $date) use ($index, $since, $today, $last): int {
            $d = substr((string) $date, 0, 10);
            if ($d === '' || $d < $since) return 0;
            if ($d > $today) return $last;
            return $index[$d] ?? $last;
        };

        $delta = [];                                   // manager_id => [Tag-Index => Veränderung]
        $bank = array_fill(0, count($days), 0.0);
        $shop = array_fill(0, count($days), 0.0);
        $arcade = array_fill(0, count($days), 0.0);
        $add =function (string $managerId, int $i, float $amount) use (&$delta, $names): bool {
            if (!isset($names[$managerId])) return false;
            $delta[$managerId][$i] = ($delta[$managerId][$i] ?? 0.0) + $amount;
            return true;
        };

        $seasonStart = $this->lukatenSeasons(); // [season_id => start_date]
        $lq = $this->con->query("SELECT manager_id, amount, source, season_id, created_at FROM lukaten_transaction");
        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Startbonus: verteilt zum Saisonbeginn, auch wenn die Buchung später angelegt wurde
            $bonusDay = $r['source'] === 'season_bonus' ? ($seasonStart[$r['season_id']] ?? null) : null;
            $i = $at($bonusDay ?? $r['created_at']);
            if (!$add($r['manager_id'], $i, (float) $r['amount'])) continue;
            if ($r['source'] === 'pack') $shop[$i] -= (float) $r['amount'];
            if ($r['source'] === 'slot') $arcade[$i] -= (float) $r['amount'];
        }

        $seasonIds = array_keys($this->lukatenSeasons());
        if ($seasonIds) {
            $in = implode(',', array_fill(0, count($seasonIds), '?'));
            $kq = $this->con->prepare("SELECT id, kickoff_date FROM matchday WHERE season_id IN ($in)");
            $kq->execute($seasonIds);
            $kickoff = $kq->fetchAll(PDO::FETCH_KEY_PAIR);
            $memberQ = $this->con->prepare("SELECT manager_id FROM manager_league WHERE league_id = ? AND status = 'active'");

            $leagues = $this->con->query("SELECT id, name, db_name FROM league WHERE db_name IS NOT NULL AND db_name != ''")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($leagues as $league) {
                // wie beim Kontostand zählen nur die Ligen, in denen der Manager aktives Mitglied ist
                $memberQ->execute([$league['id']]);
                $members = array_flip($memberQ->fetchAll(PDO::FETCH_COLUMN));
                $db = $this->lukatenLeagueConnection($league);
                try {
                    $bq = $db->prepare(
                        "SELECT hp.manager_id, hp.stake, hp.odds, hp.result, hp.created_at, hm.matchday_id
                         FROM h2h_prediction hp JOIN h2h_match hm ON hm.id = hp.match_id
                         WHERE hp.stake IS NOT NULL AND hm.season_id IN ($in)"
                    );
                    $bq->execute($seasonIds);
                    foreach ($bq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        if (!isset($members[$r['manager_id']])) continue;
                        $stake = (float) $r['stake'];
                        $i = $at($r['created_at']);
                        if (!$add($r['manager_id'], $i, -$stake)) continue;
                        $bank[$i] += $stake;
                        if (str_replace("\0", '', (string) $r['result']) === 'won') {
                            $payout = $stake * (float) $r['odds'];
                            $j = max($i, $at($kickoff[$r['matchday_id']] ?? $r['created_at']));
                            $add($r['manager_id'], $j, $payout);
                            $bank[$j] -= $payout;
                        }
                    }
                } catch (\Throwable $e) {
                    if (!$this->lukatenFeatureMissing($e)) throw $e; // Liga ohne H2H-Tipps
                }
                try {
                    $sq = $db->prepare("SELECT manager_id, price, created_at FROM sticker_shop_purchase WHERE season_id IN ($in)");
                    $sq->execute($seasonIds);
                    foreach ($sq->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        if (!isset($members[$r['manager_id']])) continue;
                        $i = $at($r['created_at']);
                        if ($add($r['manager_id'], $i, -(float) $r['price'])) $shop[$i] += (float) $r['price'];
                    }
                } catch (\Throwable $e) {
                    if (!$this->lukatenFeatureMissing($e)) throw $e; // Liga ohne Shop-Tabelle
                }
            }
        }

        // aus den Veränderungen je Tag die Stände am Tagesende
        $running = function (array $perDay) use ($days): array {
            $sum = 0.0;
            $out = [];
            foreach (array_keys($days) as $i) {
                $sum += $perDay[$i] ?? 0.0;
                $out[] = round($sum, 2);
            }
            return $out;
        };
        $managers = [];
        foreach ($names as $managerId => $name) {
            $managers[] = ['manager_id' => $managerId, 'manager_name' => $name, 'balance' => $running($delta[$managerId] ?? [])];
        }
        usort($managers, fn($a, $b) => end($b['balance']) <=> end($a['balance']) ?: strcmp($a['manager_name'], $b['manager_name']));

        return ['ready' => true, 'since' => $since, 'days' => $days, 'managers' => $managers, 'bank' => $running($bank), 'shop' => $running($shop),
                'arcade' => $running($arcade)];
    }

    // ── Preisstufe der Lukaten-Packs ────────────────────────────────────────

    /** Lukaten im Umlauf je Tag (Summe aller Konten am Tagesende) aus dem Verlauf: [Datum => Summe]. */
    private function lukatenCirculationByDay(): array
    {
        $h = $this->getLukatenHistory();
        if (!$h['ready']) return [];
        $out = [];
        foreach ($h['days'] as $i => $day) {
            $sum = 0.0;
            foreach ($h['managers'] as $m) $sum += $m['balance'][$i] ?? 0.0;
            $out[$day] = round($sum, 2);
        }
        return $out;
    }

    /** Mittel der letzten $days Tagesstände vor $before (ohne diesen Tag); null ohne Daten. */
    private function lukatenCirculationAvg(array $byDay, string $before, int $days): ?float
    {
        $values = [];
        foreach ($byDay as $day => $v) if ($day < $before) $values[] = $v;
        $values = array_slice($values, -$days);
        return $values ? round(array_sum($values) / count($values), 2) : null;
    }

    /** Stufe, in die ein Umlauf von $avg fällt (höchste Schwelle ≤ $avg). */
    private function lukatenLevelFor(float $avg): int
    {
        $level = 0;
        foreach ($this->lukatenAccountConfig()['price_levels'] as $i => [$from]) if ($avg >= $from) $level = $i;
        return $level;
    }

    /** Stufe des neuen Tags: höchstens eine Stufe pro Tag, zurück erst deutlich (down_margin) unter der Schwelle. */
    private function lukatenNextLevel(int $prev, ?float $avg): int
    {
        if ($avg === null) return $prev;
        $cfg = $this->lukatenAccountConfig();
        $target = $this->lukatenLevelFor($avg);
        if ($target > $prev) return $prev + 1;
        if ($target < $prev && $avg < $cfg['price_levels'][$prev][0] * (1 - $cfg['price_level_down_margin'])) return $prev - 1;
        return $prev;
    }

    /**
     * Preisstufe von heute → {level, factor, day, avg_circulation, set_at, stored}. Beim ersten Abruf eines Tags
     * festgelegt und gespeichert (lukaten_price_level, Spalte week_start = der Tag — bis 2026-11-02 war es der Montag
     * der Woche), danach fest — bis ein Spieltagsabschluss sie neu festlegt (refreshLukatenPriceLevel()). Ohne die
     * Tabelle (Migration) direkt aus dem Mittel, ohne die Schritt-Regeln (stored = false).
     */
    public function getLukatenPriceLevel(): array
    {
        if ($this->lukatenPriceLevelCache !== null) return $this->lukatenPriceLevelCache;
        $cfg = $this->lukatenAccountConfig();
        $day = date('Y-m-d');
        $result = fn(int $level, ?float $avg, ?string $setAt, bool $stored) => $this->lukatenPriceLevelCache = [
            'level' => $level, 'factor' => (float) $cfg['price_levels'][$level][1], 'day' => $day,
            'avg_circulation' => $avg, 'set_at' => $setAt, 'stored' => $stored,
        ];
        if (!$this->lukatenLedgerReady()) return $result(0, null, null, false);

        try {
            $q = $this->con->prepare("SELECT level, avg_circulation, created_at FROM lukaten_price_level WHERE week_start = ?");
            $q->execute([$day]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if (!$this->lukatenFeatureMissing($e)) throw $e;
            $avg = $this->lukatenCirculationAvg($this->lukatenCirculationByDay(), $this->lukatenTomorrow(), $cfg['price_level_days']);
            return $result($avg === null ? 0 : $this->lukatenLevelFor($avg), $avg, null, false);
        }
        if (!$row) {
            [$level, $avg] = $this->lukatenDayLevel($day);
            // zwei gleichzeitige erste Abrufe: der erste gewinnt, danach für alle dieselbe Zeile
            $this->con->prepare("INSERT IGNORE INTO lukaten_price_level (week_start, level, factor, avg_circulation) VALUES (?, ?, ?, ?)")
                ->execute([$day, $level, $cfg['price_levels'][$level][1], $avg]);
            $q->execute([$day]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
        }
        $level = min(count($cfg['price_levels']) - 1, max(0, (int) $row['level']));
        return $result($level, $row['avg_circulation'] === null ? null : (float) $row['avg_circulation'], $row['created_at'], true);
    }

    /**
     * Preisstufe von heute jetzt neu festlegen und speichern — beim Spieltagsabschluss, denn dann kommen die meisten
     * Lukaten dazu (Einträge, Tippgewinne); sonst zählten sie erst morgen. Gemessen an der Stufe des Vortags: auch
     * mehrere Abschlüsse an einem Tag bewegen sie höchstens um eine Stufe. Ohne die Tabelle (Migration) nichts zu tun —
     * die Stufe wird dann ohnehin bei jedem Abruf gerechnet.
     */
    public function refreshLukatenPriceLevel(): void
    {
        if (!$this->lukatenLedgerReady()) return;
        $cfg = $this->lukatenAccountConfig();
        $day = date('Y-m-d');
        [$level, $avg] = $this->lukatenDayLevel($day);
        try {
            $this->con->prepare(
                "INSERT INTO lukaten_price_level (week_start, level, factor, avg_circulation) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE level = VALUES(level), factor = VALUES(factor),
                     avg_circulation = VALUES(avg_circulation), created_at = NOW()"
            )->execute([$day, $level, $cfg['price_levels'][$level][1], $avg]);
        } catch (\Throwable $e) {
            if (!$this->lukatenFeatureMissing($e)) throw $e;
        }
        $this->lukatenPriceLevelCache = null;
    }

    /**
     * Stufe für den Tag $day, ausgehend von der zuletzt festgelegten davor → [level, avg]. Maßgeblich ist das Mittel der
     * letzten 7 Tagesstände (price_level_days) bis heute einschließlich — nach einem Spieltagsabschluss also mit den
     * dabei gutgeschriebenen Lukaten.
     */
    private function lukatenDayLevel(string $day): array
    {
        $cfg = $this->lukatenAccountConfig();
        $pq = $this->con->prepare("SELECT level FROM lukaten_price_level WHERE week_start < ? ORDER BY week_start DESC LIMIT 1");
        $pq->execute([$day]);
        $prev = $pq->fetchColumn();
        $avg = $this->lukatenCirculationAvg($this->lukatenCirculationByDay(), $this->lukatenTomorrow(), $cfg['price_level_days']);
        return [min(count($cfg['price_levels']) - 1, $this->lukatenNextLevel($prev === false ? 0 : (int) $prev, $avg)), $avg];
    }

    private function lukatenTomorrow(): string
    {
        return date('Y-m-d', strtotime('+1 day'));
    }

    /** Pack-Preise von heute: Grundpreis × Faktor der Preisstufe, auf ganze Lukaten gerundet. */
    protected function lukatenPackPrices(): array
    {
        $factor = $this->getLukatenPriceLevel()['factor'];
        return array_map(fn($p) => (int) round($p * $factor), $this->lukatenAccountConfig()['pack_prices']);
    }

    /**
     * Für /verwaltung/lukaten: aktuelle Stufe, alle Stufen mit den Preisen je Pack und die voraussichtliche Stufe ab
     * morgen (aus dem Mittel der letzten 7 Tage bis heute).
     */
    private function lukatenPriceLevelOverview(): array
    {
        $cfg = $this->lukatenAccountConfig();
        $current = $this->getLukatenPriceLevel();
        $avgNow = $this->lukatenCirculationAvg($this->lukatenCirculationByDay(), $this->lukatenTomorrow(), $cfg['price_level_days']);
        $levels = $cfg['price_levels'];
        $kinds = $this->stickerPackKinds();
        $packs = [];
        foreach (['l-small' => 'normal', 'l-big' => 'big', 'l-club' => 'club', 'l-special' => 'special'] as $key => $kind) {
            $base = $cfg['pack_prices'][$key];
            $packs[] = [
                'key' => $key, 'kind' => $kind, 'name' => $kinds[$kind]['name'], 'size' => $kinds[$kind]['size'], 'base' => $base,
                'prices' => array_map(fn($l) => (int) round($base * $l[1]), $levels),
            ];
        }
        return [
            'level'           => $current['level'],
            'factor'          => $current['factor'],
            'day'             => $current['day'],
            'avg_circulation' => $current['avg_circulation'],
            'set_at'          => $current['set_at'],
            'stored'          => $current['stored'],
            'avg_now'         => $avgNow,
            'forecast'        => $this->lukatenNextLevel($current['level'], $avgNow),
            'days'            => $cfg['price_level_days'],
            'down_margin'     => $cfg['price_level_down_margin'],
            'levels'          => array_map(fn($l, $i) => [
                'from' => $l[0], 'to' => isset($levels[$i + 1]) ? $levels[$i + 1][0] : null, 'factor' => (float) $l[1],
            ], $levels, array_keys($levels)),
            'packs'           => $packs,
        ];
    }

    /**
     * POST /lukaten/buy_eur — Lukaten gegen Euro über denselben PayPal.me-Ablauf wie die Euro-Packs
     * (StickerShopEurTrait, Tabelle sticker_eur_purchase): Kauf anlegen (pending, Kauf-Code) — damit ist er nur
     * vorgemerkt. Der Käufer zahlt per PayPal.me; erst wenn ein Admin die Zahlung bestätigt, werden die Lukaten
     * gutgeschrieben (eur:{purchase_id}, handleStickerEurPurchase()). Ein Storno davor bucht nichts.
     * Rückgabe ['error' => HTTP-Code, 'message'] oder ['purchase_id','code','amount_cents','paypal_url','lukaten','balance'].
     */
    public function buyLukatenEur(string $managerId, string $offerKey): array
    {
        if (!$this->lukatenLedgerReady() || !$this->stickerEurReady()) return ['error' => 409, 'message' => 'Lukaten-Käufe sind noch nicht eingerichtet'];
        $bundle = $this->lukatenEurBundles()[$offerKey] ?? null;
        if (!$bundle) return ['error' => 422, 'message' => 'Unbekanntes Angebot'];
        $seasonId = $this->getActiveSeasonId();
        if ($seasonId === null) return ['error' => 409, 'message' => 'Keine aktive Saison'];

        $pq = $this->con->prepare("SELECT COUNT(*) FROM sticker_eur_purchase WHERE manager_id = ? AND season_id = ? AND status = 'pending'");
        $pq->execute([$managerId, $seasonId]);
        if ((int) $pq->fetchColumn() >= self::EUR_MAX_PENDING) {
            return ['error' => 409, 'message' => 'Bitte erst deine offenen Zahlungen erledigen'];
        }

        $this->con->beginTransaction();
        try {
            $purchaseId = $this->con->query("SELECT UUID()")->fetchColumn();
            $code = $this->newStickerEurCode();
            $this->con->prepare(
                "INSERT INTO sticker_eur_purchase (id, manager_id, season_id, offer_key, amount_cents, code) VALUES (?, ?, ?, ?, ?, ?)"
            )->execute([$purchaseId, $managerId, $seasonId, $offerKey, $bundle['price_cents'], $code]);
            // Gutgeschrieben wird erst, wenn ein Admin die Zahlung bestätigt (handleStickerEurPurchase()) — bis dahin
            // ist der Kauf nur vorgemerkt und die Lukaten sind nicht nutzbar
            $this->con->commit();
        } catch (\Throwable $e) {
            if ($this->con->inTransaction()) $this->con->rollBack();
            error_log('buyLukatenEur: ' . $e->getMessage());
            return ['error' => 409, 'message' => 'Kauf konnte nicht angelegt werden'];
        }

        try {
            $n = $this->con->prepare("SELECT manager_name FROM manager WHERE id = ?");
            $n->execute([$managerId]);
            $managerName = (string) $n->fetchColumn();
            $amount = $this->formatEur($bundle['price_cents']);
            foreach ($this->getAdminManagerIds() as $adminId) {
                $this->createNotification(
                    $adminId, "Lukaten-Kauf: $managerName – {$bundle['name']} ($amount)",
                    "Code $code · $amount per PayPal an {$this->paypalMeName()} · Zahlung prüfen und im Shop unter „Euro-Käufe“ bestätigen oder stornieren",
                    $managerId
                );
            }
        } catch (\Throwable $e) {
            error_log('buyLukatenEur notify: ' . $e->getMessage());
        }

        return [
            'purchase_id'  => $purchaseId,
            'code'         => $code,
            'amount_cents' => $bundle['price_cents'],
            'paypal_url'   => $this->paypalMeUrl($bundle['price_cents']),
            'lukaten'      => $bundle['lukaten'],
            'balance'      => $this->getLukatenBalance($managerId),
        ];
    }
}
