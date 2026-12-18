-- ============================================================================================
-- ARCHIV: bereits ausgeführte Migrationen (dev + prod) — NICHT erneut ausführen.
-- Der aktuelle Stand steht vollständig in database/global_schema.sql bzw. database/league_schema.sql.
-- Jeder Abschnitt trägt den ursprünglichen Dateinamen (Verweise wie "Migration: migrate_x.sql" in
-- Code/Doku meinen den gleichnamigen Abschnitt hier). Chronologisch in Ausführungsreihenfolge, älteste zuerst.
-- Neue Migrationen: database/migrations/YYYY-MM-DD_name.sql — nach dem Ausführen auf dev + prod
-- hier unten anhängen und die Einzeldatei löschen.
-- ============================================================================================


-- ── migrate_manager_to_global.sql  (2026-05-20) ───────────────────────────────────────────────────

-- Migration: Manager-Tabellen von Liga-DB nach globaler DB verschieben
-- Einmalig auf dem Server ausführen BEVOR das neue Deployment deployed wird.
--
-- Voraussetzungen:
--   1. global_schema.sql wurde bereits auf dem Server ausgeführt (neue Tabellen existieren)
--   2. Beide DBs laufen auf demselben MySQL-Server mit demselben User
--
-- Ersetze DB_GLOBAL und DB_LEAGUE mit den echten Datenbanknamen (aus .env):
--   DB_GLOBAL  = DB_NAME        = usr_ud16_151_1
--   DB_LEAGUE  = DB_NAME_LEAGUE = usr_ud16_151_4
--
-- HINWEIS: Spalten werden explizit benannt um Reihenfolge-Unterschiede und
--          Charset-Konvertierungen (alte DB: utf16, neue DB: utf8mb3) sicher zu handhaben.

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Manager
INSERT IGNORE INTO usr_ud16_151_1.manager
    (id, manager_name, first_name, alias, password, status, email, date_of_birth, last_activity)
SELECT
    id, manager_name, first_name, alias, password, status, email, date_of_birth, last_activity
FROM usr_ud16_151_4.manager;

-- 2. Rollen
INSERT IGNORE INTO usr_ud16_151_1.manager_role
    (id, manager_id, role)
SELECT
    id, manager_id, role
FROM usr_ud16_151_4.manager_role;

-- 3. Passwort-Reset-Tokens
INSERT IGNORE INTO usr_ud16_151_1.password_reset_token
    (id, manager_id, token_hash, expires_at, used, created_at)
SELECT
    id, manager_id, token_hash, expires_at, used, created_at
FROM usr_ud16_151_4.password_reset_token;

-- 4. Notifications
INSERT IGNORE INTO usr_ud16_151_1.notification
    (id, sender_id, receiver_id, title, message, created_at, read_at)
SELECT
    id, sender_id, receiver_id, title, message, created_at, read_at
FROM usr_ud16_151_4.notification;

-- 5. Notification-Preferences
INSERT IGNORE INTO usr_ud16_151_1.notification_preference
    (manager_id, event_type, enabled)
SELECT
    manager_id, event_type, enabled
FROM usr_ud16_151_4.notification_preference;

-- 6. Manager-Achievements
INSERT IGNORE INTO usr_ud16_151_1.manager_achievement
    (id, manager_id, achievement_id, earned_at, reason, seen_at, level)
SELECT
    id, manager_id, achievement_id, earned_at, reason, seen_at, level
FROM usr_ud16_151_4.manager_achievement;

-- 7. Maintainer-Contributions
INSERT IGNORE INTO usr_ud16_151_1.maintainer_contribution
    (id, manager_id, player_rating_id, contribution_type, created_at)
SELECT
    id, manager_id, player_rating_id, contribution_type, created_at
FROM usr_ud16_151_4.maintainer_contribution;

-- 8. Manager-League-Zuordnungen (alle bestehenden Manager der Liga zuordnen)
--    Holt die league.id anhand des db_name aus der globalen DB
INSERT IGNORE INTO usr_ud16_151_1.manager_league (manager_id, league_id)
SELECT m.id, l.id
FROM usr_ud16_151_1.manager m
CROSS JOIN usr_ud16_151_1.league l
WHERE l.db_name = 'usr_ud16_151_4';

SET FOREIGN_KEY_CHECKS = 1;

-- Verifikation: Zählungen prüfen
SELECT 'manager'                    AS tabelle, COUNT(*) AS count FROM usr_ud16_151_1.manager
UNION ALL
SELECT 'manager (liga)',             COUNT(*) FROM usr_ud16_151_4.manager
UNION ALL
SELECT 'manager_role',               COUNT(*) FROM usr_ud16_151_1.manager_role
UNION ALL
SELECT 'manager_role (liga)',        COUNT(*) FROM usr_ud16_151_4.manager_role
UNION ALL
SELECT 'manager_league',             COUNT(*) FROM usr_ud16_151_1.manager_league
UNION ALL
SELECT 'notification',               COUNT(*) FROM usr_ud16_151_1.notification
UNION ALL
SELECT 'notification (liga)',        COUNT(*) FROM usr_ud16_151_4.notification
UNION ALL
SELECT 'notification_preference',    COUNT(*) FROM usr_ud16_151_1.notification_preference
UNION ALL
SELECT 'manager_achievement',        COUNT(*) FROM usr_ud16_151_1.manager_achievement
UNION ALL
SELECT 'manager_achievement (liga)', COUNT(*) FROM usr_ud16_151_4.manager_achievement
UNION ALL
SELECT 'maintainer_contribution',    COUNT(*) FROM usr_ud16_151_1.maintainer_contribution
UNION ALL
SELECT 'maintainer_contribution (liga)', COUNT(*) FROM usr_ud16_151_4.maintainer_contribution;


-- ── migrate_player_offer.sql  (2026-09-21) ────────────────────────────────────────────────────────

-- Migration: Direktangebote zwischen Managern (player_offer)
-- MANUELL auf JEDER Liga-DB ausführen (dev UND prod), z.B. usr_ud16_151_4 — vor dem Deploy der API.
-- Idempotent bis auf das ALTER TABLE (schlägt beim zweiten Lauf mit "Duplicate column" fehl — dann ignorieren).

-- Tabelle: player_offer (Direktangebot eines Managers für einen Spieler, der aktuell im Team eines
-- anderen Managers ist — "Hinterzimmerdeal", siehe /player_offer). Anders als offer wird nicht am
-- Ende einer Transferphase ausgewertet, sondern vom Verkäufer innerhalb einer Phase angenommen/abgelehnt
-- und dann sofort vollzogen. Gültigkeit: bis Ende des Transferfensters expires_window_id (laufende Phase,
-- sonst nächste) — Ablauf wird immer live gegen transferwindow.end_date bewertet (kein Cron), 'expired'
-- wird nur opportunistisch nachgetragen. offer_value ist nach dem Anlegen unveränderlich.
CREATE TABLE IF NOT EXISTS player_offer (
    id                CHAR(36)   NOT NULL PRIMARY KEY DEFAULT (UUID()),
    player_id         CHAR(36)   NOT NULL,             -- Referenz auf global_schema.player.id (kein FK, cross-DB)
    buyer_team_id     CHAR(36)   NOT NULL,             -- bietendes Team
    seller_team_id    CHAR(36)   NOT NULL,             -- Team, das den Spieler zum Angebotszeitpunkt hält
    offer_value       INT        NOT NULL,             -- Geldangebot (reserviert das Budget des Bieters, solange pending)
    price_snapshot    INT        NOT NULL,             -- Marktwert (Verkaufsformel) zum Zeitpunkt des Angebots
    status            ENUM('pending', 'accepted', 'declined', 'cancelled', 'expired', 'void') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'pending',
                                                       -- void = hinfällig (Spieler anderweitig vergeben/verkauft)
    expires_window_id CHAR(36)   NOT NULL,             -- Referenz auf global_schema.transferwindow.id (kein FK, cross-DB) — Ende dieses Fensters = Ablauf
    settled_window_id CHAR(36)   NULL DEFAULT NULL,    -- Transferfenster, in dem der Deal angenommen wurde (für die Hinterzimmerdeals-Ansicht)
    parent_offer_id   CHAR(36)   NULL DEFAULT NULL,    -- reserviert für Gegenangebote (Phase 2)
    created_at        DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME   NULL DEFAULT NULL,
    responded_at      DATETIME   NULL DEFAULT NULL,
    open_key          CHAR(73)   GENERATED ALWAYS AS (IF(status = 'pending', CONCAT(buyer_team_id, '|', player_id), NULL)) STORED,
    FOREIGN KEY (buyer_team_id) REFERENCES team(id),
    FOREIGN KEY (seller_team_id) REFERENCES team(id),
    FOREIGN KEY (parent_offer_id) REFERENCES player_offer(id),
    UNIQUE KEY uk_player_offer_open (open_key)         -- max. 1 offenes Angebot pro Bieter+Spieler
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: player_offer_player (Spieler als Gegenwert im Angebot — Phase 3, in Phase 1 ungenutzt)
CREATE TABLE IF NOT EXISTS player_offer_player (
    id              CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    player_offer_id CHAR(36) NOT NULL,
    player_id       CHAR(36) NOT NULL,                 -- Referenz auf global_schema.player.id (kein FK, cross-DB) — Spieler des Bieters
    FOREIGN KEY (player_offer_id) REFERENCES player_offer(id) ON DELETE CASCADE,
    UNIQUE KEY uk_player_offer_player (player_offer_id, player_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE player_in_team
    ADD COLUMN player_offer_id CHAR(36) NULL DEFAULT NULL AFTER sell_id,
    ADD CONSTRAINT fk_pit_player_offer FOREIGN KEY (player_offer_id) REFERENCES player_offer(id);


-- ── migrate_player_offer_counter.sql  (2026-09-21) ────────────────────────────────────────────────

-- Migration Phase 2: Gegenangebote (player_offer.proposed_by + Status 'countered')
-- MANUELL auf JEDER Liga-DB ausführen (dev UND prod), NACH migrate_player_offer.sql, vor dem Deploy der API.
-- Nicht idempotent (zweiter Lauf schlägt bei "Duplicate column" fehl — dann ignorieren).
-- open_key/uk_player_offer_open hängen an der Spalte status und werden deshalb zuerst entfernt und danach neu angelegt.

ALTER TABLE player_offer
    DROP INDEX uk_player_offer_open,
    DROP COLUMN open_key;

ALTER TABLE player_offer
    MODIFY COLUMN status ENUM('pending', 'accepted', 'declined', 'cancelled', 'expired', 'void', 'countered')
        CHARACTER SET utf8mb4 NOT NULL DEFAULT 'pending',
    ADD COLUMN proposed_by ENUM('buyer', 'seller') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'buyer' AFTER seller_team_id;

ALTER TABLE player_offer
    ADD COLUMN open_key CHAR(73) GENERATED ALWAYS AS (IF(status = 'pending', CONCAT(buyer_team_id, '|', player_id), NULL)) STORED,
    ADD UNIQUE KEY uk_player_offer_open (open_key);


-- ── migrate_deal_system_toggle.sql  (2026-09-22) ──────────────────────────────────────────────────

-- Migration: Deal-System an/aus pro Liga (league.deal_system_enabled)
-- MANUELL auf der globalen DB ausführen (dev UND prod), vor dem Deploy der API. Default FALSE.

ALTER TABLE league
    ADD COLUMN deal_system_enabled BOOLEAN NOT NULL DEFAULT FALSE AFTER powerranking_enabled;


-- ── migrate_noten_guest_visit.sql  (2026-09-22) ───────────────────────────────────────────────────

-- Migration: anonymes Aufruf-Tracking für /noten (noten_guest_visit)
-- MANUELL auf der globalen DB ausführen (dev UND prod), vor dem Deploy der API.

CREATE TABLE IF NOT EXISTS noten_guest_visit (
    id          CHAR(36)    NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    anon_id     CHAR(36)    NULL DEFAULT NULL,
    started_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    device_type VARCHAR(10) NULL DEFAULT NULL,
    os          VARCHAR(20) NULL DEFAULT NULL,
    browser     VARCHAR(20) NULL DEFAULT NULL,
    INDEX idx_noten_guest_visit_lookup (anon_id, ended_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── migrate_club_colors.sql  (2026-09-25) ─────────────────────────────────────────────────────────

-- Migration: Vereinsfarben (club.primary_color / club.secondary_color)
-- MANUELL auf der globalen DB ausführen (dev UND prod), vor dem Deploy der API.
-- Beide Spalten optional (NULL = keine Farbe gepflegt) — gedacht v.a. für Bundesliga-Clubs,
-- z.B. Rand der Sticker-Karte ("Die Klebrigsten"). Format: Hex #rrggbb.

ALTER TABLE club
    ADD COLUMN primary_color VARCHAR(7) DEFAULT NULL AFTER logo_uploaded,
    ADD COLUMN secondary_color VARCHAR(7) DEFAULT NULL AFTER primary_color;


-- ── migrate_stickers.sql  (2026-09-25) ────────────────────────────────────────────────────────────

-- Migration: "Die Klebrigsten" (Sticker-Album) — Feature-Schalter pro Liga + Album/Packs/Züge
-- MANUELL auf der globalen DB ausführen (dev UND prod), VOR dem Deploy der API.

ALTER TABLE league
    ADD COLUMN sticker_enabled BOOLEAN NOT NULL DEFAULT FALSE AFTER deal_system_enabled;

-- Eingefrorenes Album einer Saison (POST /sticker/album/sync, nur ergänzend — nie gelöscht)
CREATE TABLE IF NOT EXISTS sticker (
    id          CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    season_id   CHAR(36)    NOT NULL,
    sticker_key VARCHAR(50) NOT NULL,  -- player_id bzw. '{club_id}-logo' / '{club_id}-stadium' (= ID im Frontend)
    kind        ENUM('player', 'logo', 'stadium') CHARACTER SET utf8mb4 NOT NULL,
    club_id     CHAR(36)    NOT NULL,  -- Verein am Stichtag 1.9.
    player_id   CHAR(36)    NULL,      -- nur kind = 'player'
    position    ENUM('GOALKEEPER', 'DEFENDER', 'MIDFIELDER', 'FORWARD') CHARACTER SET utf8mb4 NULL,
    price       INT         NOT NULL,  -- Gewichtungs-Marktwert beim Einfrieren (bestimmt Seltenheit)
    created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (season_id) REFERENCES season(id),
    FOREIGN KEY (club_id)   REFERENCES club(id),
    FOREIGN KEY (player_id) REFERENCES player(id),
    UNIQUE KEY uk_sticker (season_id, sticker_key)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Vergebene Packs; source_key macht die Vergabe idempotent (je Manager max. 1 Pack pro Ereignis)
CREATE TABLE IF NOT EXISTS sticker_pack (
    id         CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)     NOT NULL,
    season_id  CHAR(36)     NOT NULL,
    source     ENUM('daily', 'milestone', 'matchday_best', 'admin') CHARACTER SET utf8mb4 NOT NULL,
    source_key VARCHAR(120) NOT NULL,  -- z.B. 'daily:2026-09-25', 'milestone:{team_id}:200', 'matchday_best:{team_id}:{matchday_id}'
    league_id  CHAR(36)     NULL,      -- Liga des Ereignisses (Meilenstein/Spieltagsbester)
    size       TINYINT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    opened_at  DATETIME     NULL,      -- NULL = ungeöffnet
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    FOREIGN KEY (league_id)  REFERENCES league(id),
    UNIQUE KEY uk_sticker_pack (manager_id, source_key),
    KEY idx_sticker_pack_open (manager_id, opened_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Gezogene Karten (beim Öffnen eines Packs serverseitig gewürfelt); Sammlung = Summe der Züge
CREATE TABLE IF NOT EXISTS sticker_pull (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    pack_id    CHAR(36) NOT NULL,
    manager_id CHAR(36) NOT NULL,
    sticker_id CHAR(36) NOT NULL,
    slot       TINYINT UNSIGNED NOT NULL,  -- Reihenfolge im Pack
    holo       ENUM('silver', 'gold') CHARACTER SET utf8mb4 NULL,  -- NULL = normale Karte
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pack_id)    REFERENCES sticker_pack(id) ON DELETE CASCADE,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (sticker_id) REFERENCES sticker(id),
    KEY idx_sticker_pull_manager (manager_id, sticker_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── migrate_sticker_pack_announced.sql  (2026-09-25) ──────────────────────────────────────────────

-- Migration: "Die Klebrigsten" — Ankündigung neuer Packs geräteübergreifend merken (sticker_pack.announced_at)
-- MANUELL auf der globalen DB ausführen (dev UND prod), nach migrate_stickers.sql.

ALTER TABLE sticker_pack
    ADD COLUMN announced_at DATETIME NULL AFTER created_at;  -- NULL = noch nicht groß angekündigt

-- Bereits vorhandene ungeöffnete Packs nicht nachträglich noch einmal groß ankündigen
UPDATE sticker_pack SET announced_at = NOW() WHERE announced_at IS NULL;


-- ── migrate_sticker_shop.sql  (2026-09-26) ────────────────────────────────────────────────────────

-- Migration: "Die Klebrigsten"-Shop — Lukaten gegen Sticker-Packs (sticker_shop_purchase)
-- MANUELL auf JEDER Liga-DB ausführen (dev UND prod). Idempotent.
-- Ohne die Tabelle rechnet die API weiter wie bisher (Shop-Ausgaben = 0).

CREATE TABLE IF NOT EXISTS sticker_shop_purchase (
    id         CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)    NOT NULL,             -- Referenz auf global_schema.manager.id (kein FK, cross-DB)
    season_id  CHAR(36)    NOT NULL,             -- Referenz auf global_schema.season.id (kein FK, cross-DB)
    offer_key  VARCHAR(30) NOT NULL,             -- gekauftes Angebot (Shop-Konfiguration)
    price      INT         NOT NULL,             -- bezahlte Lukaten (Snapshot)
    pack_id    CHAR(36)    NULL DEFAULT NULL,    -- Referenz auf global_schema.sticker_pack.id (kein FK, cross-DB)
    created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sticker_shop_purchase (season_id, manager_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── migrate_sticker_trade.sql  (2026-09-26) ───────────────────────────────────────────────────────

-- Migration: "Die Klebrigsten" — Tauschen unter Managern (sticker_trade, sticker_trade_item, sticker_pull.trade_id)
-- MANUELL auf der globalen DB ausführen (dev UND prod). Idempotent bis auf das ALTER TABLE
-- (schlägt beim zweiten Lauf mit "Duplicate column" fehl — dann ignorieren).

-- Tauschangebot: from_manager bietet to_manager eigene Doppelte gegen dessen Doppelte an
CREATE TABLE IF NOT EXISTS sticker_trade (
    id              CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    season_id       CHAR(36) NOT NULL,
    from_manager_id CHAR(36) NOT NULL,   -- hat das Angebot gemacht
    to_manager_id   CHAR(36) NOT NULL,   -- nimmt an / lehnt ab
    status          ENUM('pending', 'accepted', 'declined', 'cancelled', 'void') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'pending',
                                          -- void = hinfällig (ein Sticker ist kein Doppelter mehr)
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at    DATETIME NULL DEFAULT NULL,
    FOREIGN KEY (season_id)       REFERENCES season(id),
    FOREIGN KEY (from_manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (to_manager_id)   REFERENCES manager(id) ON DELETE CASCADE,
    KEY idx_sticker_trade_to (to_manager_id, status),
    KEY idx_sticker_trade_from (from_manager_id, status)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Je Sticker eine Zeile; giver_id = wer ihn abgibt (from_manager_id oder to_manager_id)
CREATE TABLE IF NOT EXISTS sticker_trade_item (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    trade_id   CHAR(36) NOT NULL,
    sticker_id CHAR(36) NOT NULL,
    giver_id   CHAR(36) NOT NULL,
    FOREIGN KEY (trade_id)   REFERENCES sticker_trade(id) ON DELETE CASCADE,
    FOREIGN KEY (sticker_id) REFERENCES sticker(id),
    UNIQUE KEY uk_sticker_trade_item (trade_id, sticker_id, giver_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Getauschte Karten wechseln den Besitzer (manager_id), trade_id markiert sie
ALTER TABLE sticker_pull
    ADD COLUMN trade_id CHAR(36) NULL DEFAULT NULL AFTER holo;


-- ── migrate_sticker_shop_pack.sql  (2026-09-26) ───────────────────────────────────────────────────

-- Migration: "Die Klebrigsten"-Shop — gekaufte Packs (sticker_pack.source 'shop' + Vereins-Pack/Neu-Garantie)
-- MANUELL auf der globalen DB ausführen (dev UND prod). Nicht idempotent (ADD COLUMN schlägt beim zweiten Lauf
-- mit "Duplicate column" fehl — dann ignorieren). Gehört zu migrate_sticker_shop.sql (Liga-DBs).

ALTER TABLE sticker_pack
    MODIFY COLUMN source ENUM('daily', 'milestone', 'matchday_best', 'admin', 'shop') CHARACTER SET utf8mb4 NOT NULL,
    ADD COLUMN club_id        CHAR(36)         NULL DEFAULT NULL AFTER league_id,  -- Vereins-Pack: nur Sticker dieses Vereins
    ADD COLUMN guaranteed_new TINYINT UNSIGNED NULL DEFAULT NULL AFTER size;       -- so viele Karten garantiert neu (NULL = Regel je source)


-- ── migrate_sticker_shop_eur.sql  (2026-09-26) ────────────────────────────────────────────────────

-- Migration: "Die Klebrigsten"-Shop — Euro-Käufe per PayPal.me (sticker_eur_purchase + sticker_pack.eur_purchase_id)
-- MANUELL auf der globalen DB ausführen (dev UND prod). Nicht idempotent beim ALTER TABLE
-- ("Duplicate column" beim zweiten Lauf — dann ignorieren). Setzt migrate_sticker_shop_pack.sql voraus.

-- Euro-Kauf: Packs gibt es sofort, bezahlt wird per PayPal.me (kein automatischer Zahlungsnachweis) —
-- ein Admin bestätigt die Zahlung (paid) oder storniert den Kauf (cancelled → Packs + Karten werden gelöscht).
-- Solange pending, sind Karten aus diesen Packs nicht tauschbar (sicher zurücknehmbar).
CREATE TABLE IF NOT EXISTS sticker_eur_purchase (
    id           CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id   CHAR(36)    NOT NULL,
    season_id    CHAR(36)    NOT NULL,
    offer_key    VARCHAR(30) NOT NULL,                  -- Angebot (StickerShopTrait::stickerShopEurOffers())
    amount_cents INT         NOT NULL,                  -- Preis in Cent (Snapshot)
    code         VARCHAR(12) NOT NULL,                  -- Kauf-Code für den PayPal-Verwendungszweck, z.B. DK-4F2A
    status       ENUM('pending', 'paid', 'cancelled') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'pending',
    created_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at   DATETIME    NULL DEFAULT NULL,         -- bestätigt bzw. storniert am
    handled_by   CHAR(36)    NULL DEFAULT NULL,         -- Admin, der bestätigt/storniert hat
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    UNIQUE KEY uk_sticker_eur_purchase_code (code),
    KEY idx_sticker_eur_purchase_status (status),
    KEY idx_sticker_eur_purchase_manager (manager_id, season_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Packs eines Euro-Kaufs (ein Kauf kann mehrere Packs enthalten)
ALTER TABLE sticker_pack
    ADD COLUMN eur_purchase_id CHAR(36) NULL DEFAULT NULL AFTER club_id,
    ADD KEY idx_sticker_pack_eur (eur_purchase_id);


-- ── migrate_sticker_pack_kind.sql  (2026-09-27) ───────────────────────────────────────────────────

-- Migration: "Die Klebrigsten" — feste Pack-Arten im Shop (normal/big/club/special) + Holo-Garantie
-- MANUELL auf der globalen DB ausführen (dev UND prod). Nicht idempotent (ADD COLUMN schlägt beim zweiten Lauf
-- mit "Duplicate column" fehl — dann ignorieren). Setzt migrate_sticker_shop_pack.sql voraus.
-- Ohne diese Migration: Shop-Käufe schlagen fehl (Packs werden mit pack_kind/holo_min angelegt), alles andere läuft.

ALTER TABLE sticker_pack
    ADD COLUMN pack_kind VARCHAR(20)      NULL DEFAULT NULL AFTER source,          -- Shop: normal | big | club | special (Design + Inhalt); NULL = aus source
    ADD COLUMN holo_min  TINYINT UNSIGNED NULL DEFAULT NULL AFTER guaranteed_new;  -- so viele Karten mindestens Holo (Special-Pack: 1)

-- ── 2026-09-28_manager_country.sql  (2026-09-28) ──────────────────────────────────────────────────

-- Migration: Länderpunkte auf der Karte (/karte) — welche Länder ein Manager als besucht markiert hat.
-- Ziel: GLOBALE DB, dev + prod. Idempotent (CREATE IF NOT EXISTS, INSERT IGNORE).
-- Ohne diese Migration: GET /manager_country liefert [], Eintragen schlägt fehl; der Rest der Karte läuft.

CREATE TABLE IF NOT EXISTS manager_country (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36) NOT NULL,
    country_id CHAR(2)  NOT NULL,  -- Referenz auf country.id (gleiche DB)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (country_id) REFERENCES country(id),
    UNIQUE KEY uk_manager_country (manager_id, country_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Alle, die schon mindestens 1 Stadion als besucht markiert haben, bekommen Deutschland gutgeschrieben
-- (bisher gab es nur deutsche Stadien auf der Karte).
INSERT IGNORE INTO manager_country (id, manager_id, country_id)
SELECT UUID(), ms.manager_id, c.id
FROM (SELECT DISTINCT manager_id FROM manager_stadium) ms
JOIN country c ON LOWER(c.id) = 'de';

-- ── 2026-09-29_sticker_pack_special.sql  (2026-09-29) ──────────────────────────────────────────────

-- Migration: Sonder-Packs "Geburtstag" + "Weihnachten" für "Die Klebrigsten"
-- Ziel: GLOBALE DB, dev + prod. Idempotent (MODIFY setzt die ENUM-Liste nur neu, bestehende Werte bleiben erhalten).
--
-- sticker_pack.source bekommt zwei neue Werte:
--   birthday  — am Geburtstag (manager.date_of_birth), sonst beim nächsten Login derselben Saison; source_key birthday:{Jahr}
--   christmas — wer vom 24. bis 26.12. online ist; source_key christmas:{Jahr}
-- Vergabe in StickerPackTrait::getMyStickerState() (GET /sticker/me), Regeln in stickerConfig().

ALTER TABLE sticker_pack
    MODIFY source ENUM('daily', 'milestone', 'matchday_best', 'admin', 'shop', 'birthday', 'christmas')
        CHARACTER SET utf8mb4 NOT NULL;

-- ── 2026-09-30_manager_session_client_info.sql  (2026-09-30) ────────────────────────────────────────

-- Migration: Geräte-/Theme-Infos je Sitzung (Auswertung "Geräte & Erscheinung" auf /daten/nutzung)
-- Ziel: GLOBALE DB, dev + prod. Nicht idempotent (ADD COLUMN) — nur einmal ausführen.
-- Ohne diese Migration läuft der Heartbeat unverändert weiter (die Zusatzfelder werden dann
-- stillschweigend nicht gespeichert), GET /session/devices liefert Geräte ohne Zusatzfelder.
--
-- Werte kommen aus dem Header X-Client-Info (Frontend: core/client-info.service.ts), gesetzt in
-- SessionTrait::storeSessionClientInfo() — letzter Stand der Session zählt.

ALTER TABLE manager_session
    ADD COLUMN theme_pref   VARCHAR(6)  NULL DEFAULT NULL AFTER browser,      -- Wahl: 'light' | 'dark' | 'system'
    ADD COLUMN theme        VARCHAR(5)  NULL DEFAULT NULL AFTER theme_pref,   -- angezeigt: 'light' | 'dark'
    ADD COLUMN system_theme VARCHAR(5)  NULL DEFAULT NULL AFTER theme,        -- Systemeinstellung des Geräts (prefers-color-scheme)
    ADD COLUMN standalone   TINYINT(1)  NULL DEFAULT NULL AFTER system_theme, -- 1 = als App installiert (Home-Bildschirm)
    ADD COLUMN os_version   VARCHAR(12) NULL DEFAULT NULL AFTER standalone,   -- z.B. '17.5' (iOS), '14' (Android), '11' (Windows)
    ADD COLUMN device_model VARCHAR(40) NULL DEFAULT NULL AFTER os_version,   -- nur Android per Client Hints, z.B. 'Pixel 8'
    ADD COLUMN screen       VARCHAR(20) NULL DEFAULT NULL AFTER device_model; -- 'kurz×lang@Pixeldichte', z.B. '375x812@3'

-- ── 2026-10-02_sticker_pack_streak.sql  (2026-10-02) ────────────────────────────────────────────────

-- Migration: Streak-Pack ("Die Klebrigsten") — neue Pack-Quelle
-- Ziel: GLOBALE DB, dev + prod. Idempotent (MODIFY) — kann mehrfach ausgeführt werden.
--
--   streak — 7 Tage in Folge online (streak_days), zusätzlich zum Tages-Pack; 3 Sticker (streak_pack_size)
-- Regeln in StickerPackTrait::stickerConfig(), Vergabe in grantStreakStickerPack() (GET /sticker/me); source_key streak:{Datum}.
-- Ohne diese Migration wird kein Streak-Pack vergeben.

ALTER TABLE sticker_pack
    MODIFY source ENUM('daily', 'milestone', 'matchday_best', 'admin', 'shop', 'birthday', 'christmas', 'streak')
        CHARACTER SET utf8mb4 NOT NULL;

-- ── 2026-10-07_lukaten_account.sql  (2026-10-07) ────────────────────────────────────────────────────

-- Migration: Lukaten-Konto — neuer Lukaten-Modus ab der nächsten Saison, Stufe 1
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Nicht idempotent (ADD COLUMN) — nur einmal ausführen.
-- Konzept: docs/lukaten-economy-concept.md
--
-- Rein additiv: eine neue Spalte mit Default und eine neue Tabelle. Der Code auf main liest season nur über
-- "SELECT *" (liefert dann ein zusätzliches Feld, das die Webapp ignoriert) bzw. mit benannten Spalten und legt
-- Saisons mit Spaltenliste an — für Production ändert sich nichts.
--
-- season.lukaten_mode: classic = bisheriger Rechenweg (100 Lukaten je Liga und Saison, live aus h2h_prediction),
--   account = Lukaten-Konto je Manager (lukaten_transaction). Alle bestehenden Saisons bleiben classic; gesetzt
--   wird account erst beim Anlegen der neuen Saison.
-- lukaten_transaction: das Kontobuch — eine Zeile je Bewegung, Kontostand = Summe (LukatenAccountTrait).
--   preview = 1: Buchung aus der Admin-Vorschau (Header X-Lukaten-Preview, nur wo LUKATEN_MODE_SWITCH=true im
--   .env der API steht) — vom echten Konto getrennt, jederzeit löschbar (DELETE /lukaten/preview).
-- Ohne diese Migration ist jede Saison classic, der Shop arbeitet unverändert.

ALTER TABLE season
    ADD COLUMN lukaten_mode ENUM('classic', 'account') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'classic';

CREATE TABLE IF NOT EXISTS lukaten_transaction (
    id         CHAR(36)      NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)      NOT NULL,
    preview    TINYINT(1)    NOT NULL DEFAULT 0,  -- 1 = Buchung aus der Admin-Vorschau, zählt nicht zum echten Konto
    amount     DECIMAL(10,2) NOT NULL,      -- + Gutschrift, − Ausgabe
    source     VARCHAR(20)   NOT NULL,      -- season_bonus | pack (später: entries, eur, stake, payout)
    source_key VARCHAR(120)  NOT NULL,      -- je Manager eindeutig → idempotent: 'season:{season_id}', 'pack:{pack_id}', Vorschau 'preview-pack:{offer_key}:{uuid}'
    season_id  CHAR(36)      NULL,          -- Saison der Bewegung (nur zur Auswertung — das Konto ist saisonübergreifend)
    pack_id    CHAR(36)      NULL,          -- gekauftes Pack (source = pack; in der Vorschau NULL — es entsteht kein Pack)
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    UNIQUE KEY uk_lukaten_transaction (manager_id, preview, source_key),
    KEY idx_lukaten_transaction_source (source, season_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ── 2026-10-07_lukaten_live.sql  (2026-10-07) ────────────────────────────────────────────────────────

-- Migration: Lukaten als einziges Zahlungsmittel — Start im laufenden Betrieb
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Nicht idempotent (DROP COLUMN) — nur einmal ausführen.
-- Konzept: docs/lukaten-economy-concept.md
--
-- Räumt die Reste des verworfenen Modells auf (Lukaten-Modus je Saison, Admin-Vorschau): das Kontobuch
-- lukaten_transaction gilt ab jetzt für alle, einen Modus und eine Vorschau gibt es nicht mehr.
--   - Buchungen der Admin-Vorschau (preview = 1) löschen, Spalte preview entfernen,
--     Eindeutigkeit jetzt (manager_id, source_key)
--   - season.lukaten_mode entfernen
-- Der Code auf main nutzt weder die Tabelle noch die Spalte (season wird dort per "SELECT *" bzw. mit benannten
-- Spalten gelesen) — für Production ändert sich durch diese Migration nichts.
--
-- Reihenfolge: zuerst diese Migration, dann den neuen Code ausliefern. Der neue Code läuft auch ohne sie, zählt
-- die Vorschau-Buchungen dann aber wie echte.
--
-- Vorher prüfen — erwartet werden nur Zeilen mit preview = 1 (aus der Vorschau):
--   SELECT preview, source, COUNT(*), SUM(amount) FROM lukaten_transaction GROUP BY preview, source;

DELETE FROM lukaten_transaction WHERE preview = 1;

ALTER TABLE lukaten_transaction
    DROP INDEX uk_lukaten_transaction,
    DROP COLUMN preview,
    ADD UNIQUE KEY uk_lukaten_transaction (manager_id, source_key);

ALTER TABLE season
    DROP COLUMN lukaten_mode;

-- ── 2026-10-07_maintainer_contribution_log.sql  (2026-10-08) ─────────────────────────────────────────

-- Migration: Verlauf der Einträge bei den Spieltagsdaten (wem ein Eintrag gehört)
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Idempotent (CREATE TABLE IF NOT EXISTS).
-- Konzept: docs/lukaten-economy-concept.md, Abschnitt "Einträge"
--
-- Rein additiv: eine neue Tabelle, die der Code auf main nicht kennt — für Production ändert sich nichts.
--
-- Ein Eintrag (maintainer_contribution) gehört dem, dessen Wert gilt (PlayerRatingTrait::assignContribution()):
-- Wer Einsatz oder Note korrigiert, übernimmt den Eintrag; einen Statistik-Eintrag hat jeder, von dem eine gültige
-- Angabe stammt (einer das erste Tor, ein anderer das zweite → beide). Dieser Verlauf hält fest, wer welchen Wert
-- wann gesetzt hat — daraus ergibt sich, von wem welche Angabe stammt, und ein Eintrag bleibt bei dem, der den
-- Wert zuerst so eingetragen hat, wenn jemand ihn ändert und wieder zurückstellt.
-- Ohne diese Migration gilt: bei Einsatz und Note, wer zuletzt ändert; bei der Statistik kommt dazu, wer sie ändert.

CREATE TABLE IF NOT EXISTS maintainer_contribution_log (
    id                CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    player_rating_id  CHAR(36)    NOT NULL,  -- player_rating.id (kein FK, wie maintainer_contribution)
    contribution_type ENUM('participation', 'stats', 'note') CHARACTER SET utf8mb4 NOT NULL,
    manager_id        CHAR(36)    NOT NULL,  -- wer den Wert gesetzt hat
    value             VARCHAR(40) NOT NULL,  -- der gesetzte Wert: Einsatz ('starting'), Note ('3.5'), Statistik ('2|0|0|1|0|0' = Tore|Vorlagen|Weiße Weste|SdS|Rot|Gelb-Rot)
    created_at        DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    KEY idx_contribution_log (player_rating_id, contribution_type, value, created_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ── 2026-10-08_matchday_summary.sql  (2026-10-08) ────────────────────────────────────────────────────

-- Migration: Spieltags-Zusammenfassung (Einblendung nach dem Spieltagsabschluss)
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Idempotent (CREATE TABLE IF NOT EXISTS).
--
-- Rein additiv: eine neue Tabelle, die der Code auf main nicht kennt — für Production ändert sich nichts.
--
-- Beim Abschluss eines Spieltags (PATCH /matchday/:id completed=true) hält die API je Manager und Liga fest, was er
-- an dem Spieltag geholt hat (MatchdaySummaryTrait::createMatchdaySummaries()): Punkte, Platz, Torschützen,
-- Einnahmen, Strafe, H2H-Ergebnis und darunter Lukaten für Einträge, Tipps, Packs, Achievements. Die Webapp blendet
-- die noch nicht gesehenen der letzten 5 Tage einmal groß ein (GET /matchday_summary) und markiert sie als gesehen.
-- Ohne diese Migration schreibt der Abschluss nichts und es wird nichts eingeblendet; die Vorschau in der Verwaltung
-- (/verwaltung/ui-tests) rechnet live und funktioniert auch ohne die Tabelle.

CREATE TABLE IF NOT EXISTS matchday_summary (
    id              CHAR(36)   NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id      CHAR(36)   NOT NULL,
    league_id       CHAR(36)   NOT NULL,  -- Liga, in der der Spieltag abgeschlossen wurde
    matchday_id     CHAR(36)   NOT NULL,  -- matchday.id (kein FK)
    notification_id CHAR(36)   NULL,      -- Benachrichtigung "Spieltag N abgeschlossen" (kein FK) — von dort wieder zu öffnen
    payload         MEDIUMTEXT NOT NULL,  -- Inhalt als JSON, so wie er beim Abschluss galt
    created_at      DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    seen_at         DATETIME   NULL DEFAULT NULL,  -- NULL = noch nicht eingeblendet
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (league_id)  REFERENCES league(id) ON DELETE CASCADE,
    UNIQUE KEY uk_matchday_summary (manager_id, league_id, matchday_id),
    KEY idx_matchday_summary_matchday (matchday_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ── 2026-10-09_appearance_preference.sql  (2026-10-09) ───────────────────────────────────────────────

-- Migration: Erscheinungs-Einstellungen je Nutzer (eigene Tabelle, getrennt von den Benachrichtigungen)
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Idempotent.
--
-- Rein additiv: eine neue Tabelle, die der Code auf main nicht kennt — für Production ändert sich nichts.
--
-- appearance_preference hält, wie die App für einen Manager aussieht, unabhängig vom Gerät. Bisher: welche Einträge
-- rechts in der Topbar stehen, getrennt für Desktop und Handy (topbar_desktop_* / topbar_mobile_*, siehe
-- AppearanceTrait). Fehlt eine Zeile, gilt der Standard aus dem Code. Ohne diese Migration zeigt die App den Standard
-- und die Schalter unter Einstellungen → Erscheinung speichern nicht.
--
-- Die Topbar-Schalter lagen kurz in notification_preference (nur auf development ausprobiert): vorhandene Zeilen
-- werden übernommen und dort entfernt.

CREATE TABLE IF NOT EXISTS appearance_preference (
    manager_id CHAR(36)    NOT NULL,
    pref_key   VARCHAR(50) NOT NULL,   -- z.B. 'topbar_desktop_karte', 'topbar_mobile_lukaten'
    enabled    BOOL        NOT NULL DEFAULT 1,
    PRIMARY KEY (manager_id, pref_key),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO appearance_preference (manager_id, pref_key, enabled)
SELECT manager_id, event_type, enabled FROM notification_preference WHERE event_type LIKE 'topbar\_%';

DELETE FROM notification_preference WHERE event_type LIKE 'topbar\_%';


-- ── 2026-10-17_player_rating_live.sql  (2026-10-17) ─────────────────────────────────────────────────

-- Migration: Noten eintragen live — Änderungszeitpunkt je Rating + wer gerade welchen Verein offen hat
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- Rein additiv: eine neue Spalte mit Default und eine neue Tabelle — der Code auf main kennt beides nicht und läuft
-- unverändert weiter. Ohne diese Migration funktioniert GET /player_rating/live trotzdem (liefert dann bei jedem
-- Abruf alle Zeilen des Vereins und keine Mitschauenden).
--
-- player_rating.updated_at: wann sich eine Zeile zuletzt geändert hat (auch beim Anlegen) — GET /player_rating/live
-- liefert nur die Zeilen, die sich seit dem letzten Abruf geändert haben. Bestehende Zeilen bekommen den Zeitpunkt
-- der Migration.
--
-- rating_presence: welcher Manager gerade welchen Verein auf /daten/ratings offen hat (letzter Abruf seen_at), für
-- die kleinen Fotos "schaut gerade mit" — eine Zeile je Manager, wird bei jedem Abruf überschrieben.

ALTER TABLE player_rating
    ADD COLUMN updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) AFTER points,
    ADD INDEX idx_player_rating_updated (matchday_id, club_id, updated_at);

CREATE TABLE IF NOT EXISTS rating_presence (
    manager_id  CHAR(36) NOT NULL PRIMARY KEY,
    matchday_id CHAR(36) NOT NULL,
    club_id     CHAR(36) NOT NULL,
    seen_at     DATETIME NOT NULL,
    INDEX idx_rating_presence_club (matchday_id, club_id, seen_at),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-10-23_lukaten_price_level.sql  (2026-11-20) ────────────────────────────────────────────────

-- Migration: Preisstufen der Sticker-Packs nach der Menge der Lukaten im Umlauf
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- Rein additiv: eine neue Tabelle, die der Code auf main nicht kennt. Ohne sie rechnet der neue Code die Stufe bei
-- jedem Abruf direkt aus dem 14-Tage-Mittel (ohne "höchstens eine Stufe pro Woche" und ohne Abstand beim Absenken).
--
-- lukaten_price_level: je Woche (ab Montag) die geltende Preisstufe der Lukaten-Packs. Angelegt beim ersten Abruf
-- der Woche aus dem Mittel der Lukaten im Umlauf über die 14 Tage davor (LukatenAccountTrait::getLukatenPriceLevel());
-- danach fest, damit sich die Preise unter der Woche nicht ändern.

CREATE TABLE IF NOT EXISTS lukaten_price_level (
    week_start      DATE          NOT NULL PRIMARY KEY,  -- Montag der Woche
    level           TINYINT       NOT NULL,              -- Index in lukatenAccountConfig()['price_levels'], 0 = Grundpreise
    factor          DECIMAL(4,2)  NOT NULL,              -- Faktor auf die Grundpreise, wie er in dieser Woche galt
    avg_circulation DECIMAL(12,2) NULL,                  -- Mittel der Lukaten im Umlauf über die 14 Tage vor week_start
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-10-27_slot_spin.sql  (2026-11-20) ──────────────────────────────────────────────────────────

-- Migration: Spielhalle — einarmiger Bandit (SlotTrait)
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- Rein additiv: eine neue Tabelle, die der Code auf main nicht kennt. Ohne sie meldet GET /slot ready=false und
-- POST /slot/spin 409.
--
-- slot_spin: je Dreh eine Zeile (Verlauf + Bilanz auf /spielo). Gebucht wird der Dreh zusätzlich im Kontobuch
-- (lukaten_transaction, source 'slot', Schlüssel slot:{id}, Betrag = Gewinn − Einsatz).

CREATE TABLE IF NOT EXISTS slot_spin (
    id         CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)    NOT NULL,
    stake      TINYINT     NOT NULL,           -- Einsatz in Lukaten (1–3)
    stops      VARCHAR(20) NOT NULL,           -- gewürfelter Stopp je Walze, z.B. '3|17|9' (Walzen in SlotTrait::slotConfig())
    win_key    VARCHAR(20) NULL,               -- Gewinnzeile der Gewinntabelle, NULL = kein Gewinn
    payout     INT         NOT NULL DEFAULT 0, -- ausgezahlte Lukaten (0 ohne Gewinn)
    created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    KEY idx_slot_spin_manager (manager_id, created_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-11-02_player_price_moon.sql  (2026-11-20) ──────────────────────────────────────────────────

-- Migration: Mondpreis — Platzhalter-Marktwerte auf NULL setzen
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- ERST NACH DEM DEPLOY AUF main AUSFÜHREN. Bis dahin behandelt der Code auf main ein NULL in
-- player_in_season.price an mehreren Stellen als 0 € (z.B. POST /buy) — der Spieler wäre sonst für 0 € kaufbar.
-- Der neue Code (Branch player-without-price) lehnt Kauf/Gebot bei NULL ab und zeigt einen Mond an (hell 🌕, dunkel 🌑).
--
-- Hintergrund: Spieler ohne Marktwert des Datenanbieters (CSV: 999.000.000) bzw. per Notfall-Anlage
-- (POST /player/create_manual: 99.000.000) bekamen bisher einen unrealistischen Platzhalter-Preis.
-- NULL = "noch kein Marktwert" (Mondpreis): nicht kaufbar, wird aber bewertet. Die Spalte erlaubt NULL bereits
-- (price DECIMAL(10,2) DEFAULT NULL) — reine Datenbereinigung, keine Schemaänderung.

-- 1) prüfen: welche Saison-Zeilen haben einen Platzhalter (über der Plausibilitätsgrenze 50 Mio.)?
SELECT pis.id, p.displayname, s.start_date AS season_start, d.name AS division, pis.position, pis.price
FROM player_in_season pis
JOIN player p   ON p.id = pis.player_id
JOIN season s   ON s.id = pis.season_id
JOIN division d ON d.id = pis.division_id
WHERE pis.price > 50000000
ORDER BY s.start_date DESC, p.displayname;

-- 2) bereinigen
UPDATE player_in_season SET price = NULL WHERE price > 50000000;


-- ── 2026-11-04_auth_attempt.sql  (2026-11-20) ───────────────────────────────────────────────────────

-- Migration: Request-Limit für Login und Passwort-Reset
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- Rein additiv: eine neue Tabelle — der Code auf main kennt sie nicht und läuft unverändert weiter. Ohne diese
-- Migration gibt es kein Limit, Login und Passwort-Reset funktionieren wie bisher (AuthAttemptTrait).
--
-- auth_attempt: je fehlgeschlagenem Login und je Anfrage eines Reset-Links eine Zeile. Zu viele davon in kurzer Zeit
-- (je Name/E-Mail bzw. je IP) sperren weitere Versuche vorübergehend. Ein erfolgreicher Login löscht die
-- Fehlversuche seines Namens; Zeilen älter als ein Tag räumt der Code beim Schreiben selbst weg.

CREATE TABLE IF NOT EXISTS auth_attempt (
    id         BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind       VARCHAR(10)  NOT NULL,  -- login (fehlgeschlagener Login) | reset (Reset-Link angefordert)
    identifier VARCHAR(255) NOT NULL,  -- eingegebener Name bzw. E-Mail, klein geschrieben
    ip         VARCHAR(45)  NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_auth_attempt_identifier (kind, identifier, created_at),
    INDEX idx_auth_attempt_ip (kind, ip, created_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-11-20_manager_tier.sql  (2026-11-20) ───────────────────────────────────────────────────────

-- Migration: Tier je Manager (Free/Pro)
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen.
--
-- Rein additiv: eine neue Tabelle — der Code auf main kennt sie nicht und läuft unverändert weiter. Ohne diese
-- Migration ist jeder Manager Free, und ein Admin kann Pro nicht vergeben (POST /manager/:id/tier → 409).
--
-- manager_tier: die Stufe eines Managers, getrennt von den Rollen (Rollen regeln, was jemand verwalten darf; das Tier,
-- welche Features er nutzen darf). Keine Zeile = Free. Welche Features (Entitlements) ein Tier freischaltet, steht im
-- Code (TierTrait::tierConfig()), nicht in der Datenbank.

CREATE TABLE IF NOT EXISTS manager_tier (
    manager_id CHAR(36)    NOT NULL PRIMARY KEY,
    tier       VARCHAR(20) NOT NULL,              -- pro
    granted_by CHAR(36)    NULL,                  -- Admin, der es vergeben hat (kein FK)
    granted_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-12-04_sticker_pack_kegeln.sql  (2026-12-04) ───────────────────────────────────────────────

-- Migration: Kegeln-Pack ("Die Klebrigsten") — neue Pack-Quelle für die einmalige Aktion am 5./6.12.2026
-- Ziel: GLOBALE DB, dev + prod (eine DB für beide). Idempotent (MODIFY) — kann mehrfach ausgeführt werden.
-- Muss VOR dem 5.12.2026 06:00 laufen, sonst wird im Fenster kein Pack vergeben.
--
--   kegeln — wer am 5.12. 06:00 bis 6.12. 03:00 (deutsche Zeit) die Seite aufruft und in der Liga die-bestesten spielt,
--            bekommt einmal 1 Sticker: den punktbesten Spieler seines Kaders (für sein Team) als Holo —
--            Variante in stickerConfig()['kegeln']['holo'], dafür neu: festive = Holo Rot-Grün (nur in diesem Pack)
-- Regeln in StickerPackTrait::stickerConfig()['kegeln'], Vergabe in grantKegelnStickerPack() (GET /sticker/me);
-- source_key kegeln:2026-12-05:{player_id}.

ALTER TABLE sticker_pack
    MODIFY source ENUM('daily', 'milestone', 'matchday_best', 'admin', 'shop', 'birthday', 'christmas', 'streak', 'kegeln')
        CHARACTER SET utf8mb4 NOT NULL;

ALTER TABLE sticker_pull
    MODIFY holo ENUM('silver', 'gold', 'festive') CHARACTER SET utf8mb4 NULL;


-- ── 2026-12-09_wrapped_view.sql  (2026-12-09) ──────────────────────────────────────────────────────

-- Migration: Wrapped (Jahresrückblick) — wer das Banner gesehen und wie oft das Wrapped angesehen hat
-- Ziel: GLOBALE DB (eine gemeinsame für dev + prod). Einmal ausführen, vor dem 14.12.2026 06:00.
--
-- Rein additiv: eine neue Tabelle — der Code auf main kennt sie nicht und läuft unverändert weiter. Ohne diese
-- Migration merkt sich die API nichts (GET /wrapped/status → ready=false) und die Webapp merkt sich das Banner
-- nur je Gerät (localStorage).
--
-- wrapped_view: je Manager und Jahr eine Zeile.
--   banner_dismissed_at — Banner gesehen (angesehen oder übersprungen); danach erscheint es auf keinem Gerät mehr
--   first_viewed_at / last_viewed_at / view_count — wie oft das Wrapped geöffnet wurde

CREATE TABLE IF NOT EXISTS wrapped_view (
    manager_id          CHAR(36) NOT NULL,
    year                SMALLINT NOT NULL,
    banner_dismissed_at DATETIME NULL DEFAULT NULL,
    first_viewed_at     DATETIME NULL DEFAULT NULL,
    last_viewed_at      DATETIME NULL DEFAULT NULL,
    view_count          INT      NOT NULL DEFAULT 0,
    PRIMARY KEY (manager_id, year),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── 2026-12-18_matchday_wheel.sql  (2026-12-18) ──────────────────────────────────────────────────────

-- Ziel: GLOBALE DB, dev + prod. Idempotent (CREATE IF NOT EXISTS). Rein additiv.
--
-- "Dreh den Nils" — Glücksrad in der Spieltags-Zusammenfassung (MatchdayWheelTrait): wer für einen Spieltag mehr als
-- 1 Lukate für Einträge bekommen hat, darf einmal drehen und den Betrag vervielfachen (×0,75 bis ×3).
--   matchday_wheel       — ein Admin schaltet das Rad je Spieltag und Liga frei (keine Zeile = aus, der Standard)
--   matchday_wheel_spin  — je Manager und Spieltag höchstens ein Dreh (der Bonus steht zusätzlich im Kontobuch:
--                          lukaten_transaction source 'wheel', Schlüssel wheel:{matchday_id})
-- Ohne diese Migration: kein Rad, der Schalter auf /daten/ratings meldet "nicht eingerichtet"; alles andere läuft.

CREATE TABLE IF NOT EXISTS matchday_wheel (
    league_id   CHAR(36) NOT NULL,
    matchday_id CHAR(36) NOT NULL,  -- matchday.id (kein FK)
    enabled_by  CHAR(36) NULL,      -- Admin (kein FK)
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (league_id, matchday_id),
    FOREIGN KEY (league_id) REFERENCES league(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS matchday_wheel_spin (
    id          CHAR(36)      NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id  CHAR(36)      NOT NULL,
    matchday_id CHAR(36)      NOT NULL,  -- matchday.id (kein FK)
    league_id   CHAR(36)      NOT NULL,  -- Liga der Zusammenfassung, in der gedreht wurde
    segment     TINYINT       NOT NULL,  -- Feld des Rads (Index in MatchdayWheelTrait::matchdayWheelConfig() → segments)
    multiplier  DECIMAL(4,2)  NOT NULL,
    base        DECIMAL(10,2) NOT NULL,  -- Lukaten für Einträge vor dem Dreh
    bonus       DECIMAL(10,2) NOT NULL,  -- Buchung: gerundetes base × multiplier − base (negativ bei ×0,75)
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    UNIQUE KEY uk_matchday_wheel_spin (manager_id, matchday_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
