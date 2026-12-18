-- Globale Datenbank Schema
-- Enthält Tabellen für league, season, matchday, player, player_in_season, player_rating, manager

SET NAMES utf8mb4;
SET character_set_client = utf8mb4;

-- Tabelle: country
-- Produktions-Migration (kein Migrations-Runner in diesem Repo):
-- ALTER TABLE country ADD COLUMN `rank` INT DEFAULT NULL;
CREATE TABLE IF NOT EXISTS country (
    id CHAR(2) PRIMARY KEY,     -- ISO Alpha-2 Code, z.B. 'DE'
    name VARCHAR(100) NOT NULL, -- Name des Landes
    `rank` INT DEFAULT NULL     -- Rein für die Sortierung von Country-Cards im Frontend (z.B.
                                 -- /daten/division) gedacht, keine sonstige fachliche Bedeutung;
                                 -- NULL = kein manuell gesetzter Rang, sortiert ans Ende
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: club
CREATE TABLE IF NOT EXISTS club (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    country_id CHAR(2) NOT NULL,                -- Foreign Key zu country.id
    name VARCHAR(100) NOT NULL UNIQUE,          -- Name des Clubs
    short_name VARCHAR(10) DEFAULT NULL,        -- Kurzname/Kürzel, z.B. 'FCB', 'BVB'
    logo_uploaded BOOLEAN DEFAULT FALSE,        -- Gibt an, ob ein Logo für den Club hochgeladen wurde
    primary_color VARCHAR(7) DEFAULT NULL,      -- Vereinsfarbe als Hex (#rrggbb), NULL = keine gepflegt; z.B. Rand der Sticker-Karte
    secondary_color VARCHAR(7) DEFAULT NULL,    -- Zweitfarbe als Hex (#rrggbb), NULL = keine gepflegt
    FOREIGN KEY (country_id) REFERENCES country(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: season
CREATE TABLE IF NOT EXISTS season (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    start_date DATE NOT NULL UNIQUE             -- Startdatum der Saison; aktive Saison = höchstes start_date
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: matchday
CREATE TABLE IF NOT EXISTS matchday (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    season_id CHAR(36) NOT NULL,                -- Foreign Key zu season.id
    division_id CHAR(36) NOT NULL,              -- Foreign Key zu division.id — jede Division pflegt eigene Spieltage
    start_date DATE NOT NULL,                   -- Startdatum, ab wann Spieler offiziell in diesem Spieltag sind
    kickoff_date DATETIME NOT NULL,             -- Bis wann Spieler ihre Aufstellung anpassen können
    number INT NOT NULL,                        -- Nummer des Spieltages (z.B. 12)
    completed BOOLEAN NOT NULL DEFAULT FALSE,   -- Spieltag abgeschlossen? (Ratings gesperrt wenn TRUE)
    FOREIGN KEY (season_id) REFERENCES season(id),
    FOREIGN KEY (division_id) REFERENCES division(id),
    UNIQUE KEY uk_matchday (season_id, division_id, number)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: transferwindow (Transferfenster je Spieltag)
CREATE TABLE IF NOT EXISTS transferwindow (
    id          CHAR(36)  NOT NULL PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    matchday_id CHAR(36)  NOT NULL,                               -- FK zu matchday.id
    start_date  DATETIME  NOT NULL,                               -- Beginn des Transferfensters
    end_date    DATETIME  NOT NULL,                               -- Ende des Transferfensters
    FOREIGN KEY (matchday_id) REFERENCES matchday(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: player
CREATE TABLE IF NOT EXISTS player (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    kicker_id INT DEFAULT NULL UNIQUE,          -- Kicker-ID (aus CSV-Export, z.B. pl-k00030669 → 30669)
    country_id CHAR(2) DEFAULT NULL,            -- ISO Alpha-2 Code, FK zu country.id
    first_name VARCHAR(32) DEFAULT NULL,        -- Vorname
    last_name VARCHAR(32) DEFAULT NULL,         -- Nachname
    displayname VARCHAR(32) NOT NULL UNIQUE,    -- Anzeigename, muss eindeutig sein
    birth_city VARCHAR(64) DEFAULT NULL,        -- Geburtsstadt
    date_of_birth DATE DEFAULT NULL,            -- Geburtsdatum
    height_cm INT DEFAULT NULL,                 -- Größe in cm
    weight_kg INT DEFAULT NULL,                 -- Gewicht in kg
    FOREIGN KEY (country_id) REFERENCES country(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: player_in_season (m-n Beziehung player <-> season, eine Zeile je Division, in der der
-- Spieler innerhalb der Saison gespielt hat — normalerweise 1 Zeile, bei einem Divisionswechsel
-- während der Saison (z.B. Winterwechsel 2. Liga -> 1. Liga) 2 Zeilen, damit der alte Marktwert/
-- die alte Position der vorherigen Division nicht überschrieben werden, sondern als Historie
-- erhalten bleiben)
-- Produktions-Migration (kein Migrations-Runner in diesem Repo):
-- ALTER TABLE player_in_season ADD COLUMN division_id CHAR(36) NULL AFTER season_id;
-- -- Backfill (division_id NULL -> aktueller Club des Spielers -> dessen Division dieser Saison):
-- UPDATE player_in_season pis
-- JOIN player_in_club pic ON pic.player_id = pis.player_id AND pic.to_date IS NULL
-- JOIN club_in_season cis ON cis.club_id = pic.club_id AND cis.season_id = pis.season_id
-- SET pis.division_id = cis.division_id WHERE pis.division_id IS NULL;
-- -- Fallback 1: letzter bekannter Verein des Spielers (auch falls nicht mehr aktuell) für diese Saison:
-- UPDATE player_in_season pis
-- JOIN (
--     SELECT pic.player_id, cis.season_id, cis.division_id,
--            ROW_NUMBER() OVER (PARTITION BY pic.player_id, cis.season_id ORDER BY pic.from_date DESC) AS rn
--     FROM player_in_club pic
--     JOIN club_in_season cis ON cis.club_id = pic.club_id
-- ) resolved ON resolved.player_id = pis.player_id AND resolved.season_id = pis.season_id AND resolved.rn = 1
-- SET pis.division_id = resolved.division_id WHERE pis.division_id IS NULL;
-- -- Fallback 2: keine Vereinsdaten auflösbar -> höchste deutsche Division (gleicher Fallback wie
-- -- getLeagueDivisionId()-Aufrufer im Code):
-- UPDATE player_in_season SET division_id = (SELECT id FROM division WHERE level = 1 AND LOWER(country_id) = 'de' LIMIT 1)
-- WHERE division_id IS NULL;
-- -- Erst wenn SELECT COUNT(*) FROM player_in_season WHERE division_id IS NULL = 0:
-- ALTER TABLE player_in_season MODIFY COLUMN division_id CHAR(36) NOT NULL;
-- ALTER TABLE player_in_season ADD CONSTRAINT fk_player_in_season_division_id FOREIGN KEY (division_id) REFERENCES division(id);
-- -- Neuen Unique-Index ZUERST anlegen (deckt player_id als Präfix ebenfalls ab) — erst danach
-- -- lässt sich uk_player_season droppen, da er sonst noch die einzige Stütze für den
-- -- player_id-FK ist (#1553 Cannot drop index ... needed in a foreign key constraint):
-- ALTER TABLE player_in_season ADD UNIQUE KEY uk_player_season_division (player_id, season_id, division_id);
-- ALTER TABLE player_in_season DROP INDEX uk_player_season;
CREATE TABLE IF NOT EXISTS player_in_season (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    player_id CHAR(36) NOT NULL,                -- FK zu player.id
    season_id CHAR(36) NOT NULL,                -- FK zu season.id
    division_id CHAR(36) NOT NULL,              -- FK zu division.id — Division, in der Preis/Position dieser Zeile gelten
    price DECIMAL(10,2) DEFAULT NULL,           -- Marktwert; NULL = Mondpreis (noch kein Marktwert, nicht kaufbar)
    position ENUM('GOALKEEPER', 'DEFENDER', 'MIDFIELDER', 'FORWARD') CHARACTER SET utf8mb4 DEFAULT NULL,  -- Position
    photo_uploaded BOOLEAN DEFAULT FALSE,       -- Gibt an, ob ein Foto für den Spieler in dieser Saison hochgeladen wurde
    last_updated DATETIME DEFAULT NULL,         -- Erstell-/Änderungszeitpunkt (Position/Preis); NULL = seit jeher unverändert (immer sichtbar) — steuert Markt-Sichtbarkeit während eines offenen Transferfensters
    FOREIGN KEY (player_id) REFERENCES player(id),
    FOREIGN KEY (season_id) REFERENCES season(id),
    FOREIGN KEY (division_id) REFERENCES division(id),
    UNIQUE KEY uk_player_season_division (player_id, season_id, division_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: player_in_club (m-n Beziehung player <-> club)
CREATE TABLE IF NOT EXISTS player_in_club (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    player_id CHAR(36) NOT NULL,                -- FK zu player.id
    club_id CHAR(36) NOT NULL,                  -- FK zu club.id
    from_date DATE NOT NULL,                    -- Seit-wann
    to_date DATE DEFAULT NULL,                  -- Bis-wann (NULL für aktuelle Verträge)
    on_loan BOOLEAN DEFAULT FALSE,              -- Gibt an, ob der Spieler ausgeliehen ist
    FOREIGN KEY (player_id) REFERENCES player(id),
    FOREIGN KEY (club_id) REFERENCES club(id),
    UNIQUE KEY uk_player_club_from (player_id, club_id, from_date)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: player_rating (Bewertungen pro Spieler und Spieltag)
CREATE TABLE IF NOT EXISTS player_rating (
    id CHAR(36) PRIMARY KEY DEFAULT (UUID()),  -- GUID als eindeutige ID
    player_id CHAR(36) NOT NULL,                -- FK zu player.id
    matchday_id CHAR(36) NOT NULL,              -- FK zu matchday.id
    club_id CHAR(36) DEFAULT NULL,              -- FK zu club.id — Club des Spielers zum Zeitpunkt des Spieltags; NULL für historische Daten ohne Club-Tracking
    grade DECIMAL(3,1) DEFAULT NULL,            -- Note, z.B. 1.5; Wertebereich 1.0..6.0
    participation ENUM('starting', 'substitute') CHARACTER SET utf8mb4 DEFAULT NULL,  -- 'starting' = Startelf, 'substitute' = Eingewechselt, NULL = nicht gespielt
    goals INT DEFAULT 0,                        -- Tore
    assists INT DEFAULT 0,                      -- Vorlagen
    clean_sheet BOOLEAN DEFAULT FALSE,          -- Weiße Weste
    sds BOOLEAN DEFAULT FALSE,                  -- Spieler des Spiels
    red_card BOOLEAN DEFAULT FALSE,             -- Rote Karte
    yellow_red_card BOOLEAN DEFAULT FALSE,      -- Gelb-Rote Karte
    points INT DEFAULT NULL,                    -- Punkte (kann aus anderen Werten berechnet werden)
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),  -- letzte Änderung (auch Anlegen) — GET /player_rating/live liefert nur Geändertes
    FOREIGN KEY (player_id) REFERENCES player(id),
    FOREIGN KEY (matchday_id) REFERENCES matchday(id),
    FOREIGN KEY (club_id) REFERENCES club(id),
    UNIQUE KEY uk_player_matchday (player_id, matchday_id),
    INDEX idx_player_id (player_id),
    INDEX idx_matchday_id (matchday_id),
    INDEX idx_club_id (club_id),
    INDEX idx_player_rating_updated (matchday_id, club_id, updated_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: division (reale Fußball-Spielklassen, z.B. 1. Bundesliga)
CREATE TABLE IF NOT EXISTS division (
    id               CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    name             VARCHAR(100) NOT NULL,           -- z.B. "1. Bundesliga"
    level            INT          NOT NULL DEFAULT 1, -- Hierarchie-Ebene (1 = höchste Liga)
    seats            INT          NOT NULL DEFAULT 18, -- Anzahl Clubs in dieser Liga
    country_id       CHAR(2)      NOT NULL,           -- FK zu country.id
    starting_budget  INT          NOT NULL DEFAULT 50000000, -- Startbudget eines neuen Fantasy-Teams
    points_bonus     INT          NOT NULL DEFAULT 20000,    -- Marktwert-/Auszahlungs-Bonus pro Saisonpunkt
    FOREIGN KEY (country_id) REFERENCES country(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: club_in_season (Zuordnung Club -> Saison -> Spielklasse + Tabellenplatz)
CREATE TABLE IF NOT EXISTS club_in_season (
    id          CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    club_id     CHAR(36) NOT NULL,
    season_id   CHAR(36) NOT NULL,
    division_id CHAR(36) NOT NULL,
    position    INT      DEFAULT NULL,          -- Tabellenplatz am Saisonende
    FOREIGN KEY (club_id)     REFERENCES club(id),
    FOREIGN KEY (season_id)   REFERENCES season(id),
    FOREIGN KEY (division_id) REFERENCES division(id),
    UNIQUE KEY uk_club_season (club_id, season_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: stadium
CREATE TABLE IF NOT EXISTS stadium (
    id            CHAR(36)      NOT NULL PRIMARY KEY DEFAULT (UUID()),
    official_name VARCHAR(100)  NOT NULL,           -- Offizieller Name, z.B. "Fußball Arena München"
    name          VARCHAR(100)  DEFAULT NULL,        -- Umgangssprachlicher Name, z.B. "Allianz Arena"; NULL wenn kein Spitzname
    capacity      INT           DEFAULT NULL,        -- Zuschauerkapazität, z.B. 75000
    lat           DECIMAL(9,6)  DEFAULT NULL,        -- Breitengrad
    lng           DECIMAL(9,6)  DEFAULT NULL         -- Längengrad
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: club_stadium (m-n Beziehung club <-> stadium mit Zeitraum)
CREATE TABLE IF NOT EXISTS club_stadium (
    id          CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    club_id     CHAR(36) NOT NULL,                  -- FK zu club.id
    stadium_id  CHAR(36) NOT NULL,                  -- FK zu stadium.id
    from_date   DATE     NOT NULL,                  -- Seit wann der Club dieses Stadion nutzt
    to_date     DATE     DEFAULT NULL,              -- Bis wann (NULL = aktuell)
    FOREIGN KEY (club_id)    REFERENCES club(id),
    FOREIGN KEY (stadium_id) REFERENCES stadium(id),
    UNIQUE KEY uk_club_stadium_from (club_id, from_date)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: league (Spiel-Instanzen; jede Liga hat eine eigene Datenbank)
CREATE TABLE IF NOT EXISTS league (
    id          CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    slug        VARCHAR(32)  NOT NULL UNIQUE,       -- Login-Identifier, z.B. "bestesten-2025"
    name        VARCHAR(100) NOT NULL,              -- Anzeigename
    db_name     VARCHAR(64)  NOT NULL,              -- Datenbankname der Liga-Datenbank
    division_id CHAR(36)     DEFAULT NULL,          -- Spielerpool-Division (NULL = kein Filter aktiv)
    visibility  ENUM('public','private') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'public',  -- public = Beitritt per Anfrage möglich; private = nur Einladung
    fine_ruleset ENUM('classic','none') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'classic',  -- classic = Spieltags-/Saisonstrafen (Kegelstrafen); none = keine Strafen
    powerranking_enabled BOOLEAN NOT NULL DEFAULT TRUE,  -- Kicker-Stecktabelle-Tippspiel für diese Liga aktiv?
    deal_system_enabled BOOLEAN NOT NULL DEFAULT FALSE,  -- Direktangebote zwischen Managern ("Hinterzimmerdeals", siehe /player_offer) für diese Liga aktiv? Default AUS
    sticker_enabled BOOLEAN NOT NULL DEFAULT FALSE,      -- "Die Klebrigsten" (Sticker-Album) für diese Liga aktiv? Default AUS (Migration: migrate_stickers.sql)
    FOREIGN KEY (division_id) REFERENCES division(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: color (globale Farbpalette; name = PK; Änderung kaskadiert manuell auf league.team.color)
CREATE TABLE IF NOT EXISTS color (
    name VARCHAR(50) NOT NULL PRIMARY KEY,  -- lesbarer Bezeichner, z.B. 'red', 'blue'
    hex  VARCHAR(7)  NOT NULL               -- '#rrggbb'
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
INSERT IGNORE INTO color (name, hex) VALUES
    ('red',    '#e74c3c'),
    ('blue',   '#3498db'),
    ('green',  '#2ecc71'),
    ('yellow', '#f1c40f'),
    ('violet', '#9b59b6'),
    ('orange', '#e67e22'),
    ('white',  '#ffffff'),
    ('black',  '#2c3e50');

-- Tabelle: award (Award-Typen; liganeutral; sort_index = Wichtigkeit, 1 = wichtigster)
CREATE TABLE IF NOT EXISTS award (
    id         CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    name       VARCHAR(100) NOT NULL UNIQUE,
    icon       VARCHAR(100) NULL DEFAULT NULL,  -- Pfad zum Icon, z.B. "img/icons/trophy.png"
    sort_index INT          NOT NULL DEFAULT 0
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: achievement (Errungenschafts-Definitionen; liganeutral)
CREATE TABLE IF NOT EXISTS achievement (
    id              CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    condition_key   VARCHAR(100) NOT NULL UNIQUE,  -- entspricht check_{condition_key}() in AchievementConditionsTrait
    name            VARCHAR(100) NOT NULL,
    description     TEXT         NOT NULL,         -- {threshold} als Platzhalter für gestufte Achievements
    icon            VARCHAR(100) NULL DEFAULT NULL, -- Dateiname ohne Extension, z.B. 'trophy' → /img/achievements/trophy.png
    threshold_bronze INT          NULL DEFAULT NULL, -- Schwellwert für Bronze (NULL = kein Level-System)
    threshold_silver INT          NULL DEFAULT NULL, -- Schwellwert für Silber
    threshold_gold   INT          NULL DEFAULT NULL  -- Schwellwert für Gold
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;


-- ── Manager (global) ────────────────────────────────────────────────────────────

-- Tabelle: manager (global; ein Account kann in mehreren Ligen spielen)
-- Produktions-Migration für status='invited' (kein Migrations-Runner in diesem Repo):
-- ALTER TABLE manager MODIFY COLUMN status ENUM('active','blocked','deleted','invited') NOT NULL DEFAULT 'active';
CREATE TABLE IF NOT EXISTS manager (
    id            CHAR(36)     NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    manager_name  VARCHAR(64)  NOT NULL UNIQUE,
    first_name    VARCHAR(100) NULL DEFAULT NULL,
    alias         VARCHAR(64)  NULL DEFAULT NULL UNIQUE,
    password      VARCHAR(255) NOT NULL,
    status        ENUM('active', 'blocked', 'deleted', 'invited') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'active', -- invited = von Admin per Einladung angelegt, wartet auf Erstpasswort
    email         VARCHAR(255) NULL UNIQUE,
    date_of_birth DATE         NULL,
    last_activity DATETIME     NULL DEFAULT NULL
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_role (höchste zusätzliche Rolle pro Manager; hierarchisch — admin impliziert
-- maintainer+contributor+manager, maintainer impliziert contributor+manager, contributor
-- impliziert manager. Maximal 1 Zeile pro Manager; kein Eintrag = Basisrolle 'manager'.
CREATE TABLE IF NOT EXISTS manager_role (
    manager_id CHAR(36)                                   NOT NULL PRIMARY KEY,
    role       ENUM('contributor', 'maintainer', 'admin') CHARACTER SET utf8mb4 NOT NULL,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_tier — Stufe eines Managers (Free/Pro), getrennt von den Rollen: Rollen regeln, was jemand
-- verwalten darf, das Tier, welche Features er nutzen darf. Keine Zeile = Free; welche Features (Entitlements) ein
-- Tier freischaltet, steht im Code (TierTrait::tierConfig()) (Migration: 2026-11-20_manager_tier.sql)
CREATE TABLE IF NOT EXISTS manager_tier (
    manager_id CHAR(36)    NOT NULL PRIMARY KEY,
    tier       VARCHAR(20) NOT NULL,              -- pro
    granted_by CHAR(36)    NULL,                  -- Admin, der es vergeben hat (kein FK)
    granted_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: password_reset_token
CREATE TABLE IF NOT EXISTS password_reset_token (
    id         CHAR(36)    NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    manager_id CHAR(36)    NOT NULL,
    token_hash VARCHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME    NOT NULL,
    used       TINYINT(1)  NOT NULL DEFAULT 0,
    created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: auth_attempt — Request-Limit für Login und Passwort-Reset (AuthAttemptTrait): je fehlgeschlagenem Login
-- und je angefordertem Reset-Link eine Zeile; zu viele in kurzer Zeit sperren weitere Versuche vorübergehend
-- (Migration: 2026-11-04_auth_attempt.sql)
CREATE TABLE IF NOT EXISTS auth_attempt (
    id         BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind       VARCHAR(10)  NOT NULL,  -- login (fehlgeschlagener Login) | reset (Reset-Link angefordert)
    identifier VARCHAR(255) NOT NULL,  -- eingegebener Name bzw. E-Mail, klein geschrieben
    ip         VARCHAR(45)  NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_auth_attempt_identifier (kind, identifier, created_at),
    INDEX idx_auth_attempt_ip (kind, ip, created_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_league (Ligamitgliedschaften eines Managers)
CREATE TABLE IF NOT EXISTS manager_league (
    id         CHAR(36) NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    manager_id CHAR(36) NOT NULL,
    league_id  CHAR(36) NOT NULL,
    joined_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status     ENUM('active','invited','requested','denied') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'active',
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (league_id)  REFERENCES league(id)  ON DELETE CASCADE,
    UNIQUE KEY uk_manager_league (manager_id, league_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_session (naeherungsweise Sitzungsdauer per Heartbeat; jeder authentifizierte
-- Request verlaengert die juengste offene Session oder eroeffnet eine neue, wenn die letzte
-- laenger als 2 Minuten her ist — siehe Guard::authorize())
CREATE TABLE IF NOT EXISTS manager_session (
    id          CHAR(36)    NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    manager_id  CHAR(36)    NOT NULL,
    started_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    device_type VARCHAR(10) NULL DEFAULT NULL, -- 'mobile' | 'tablet' | 'desktop', aus User-Agent geparst; NULL = nicht erkennbar
    os          VARCHAR(20) NULL DEFAULT NULL, -- z.B. 'iOS', 'Android', 'Windows', 'macOS', 'Linux'
    browser     VARCHAR(20) NULL DEFAULT NULL, -- z.B. 'Chrome', 'Safari', 'Firefox', 'Edge', 'Opera'
    -- Geräte-/Theme-Infos aus Header X-Client-Info (letzter Stand der Session), siehe GET /session/devices
    theme_pref   VARCHAR(6)  NULL DEFAULT NULL, -- Wahl: 'light' | 'dark' | 'system'
    theme        VARCHAR(5)  NULL DEFAULT NULL, -- angezeigt: 'light' | 'dark'
    system_theme VARCHAR(5)  NULL DEFAULT NULL, -- Systemeinstellung des Geräts (prefers-color-scheme)
    standalone   TINYINT(1)  NULL DEFAULT NULL, -- 1 = als App installiert (Home-Bildschirm)
    os_version   VARCHAR(12) NULL DEFAULT NULL, -- z.B. '17.5' (iOS), '14' (Android), '11' (Windows)
    device_model VARCHAR(40) NULL DEFAULT NULL, -- nur Android per Client Hints, z.B. 'Pixel 8'
    screen       VARCHAR(20) NULL DEFAULT NULL, -- 'kurz×lang@Pixeldichte', z.B. '375x812@3'
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    INDEX idx_manager_session_lookup (manager_id, ended_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: noten_guest_visit (anonymes Aufruf-Tracking für /noten, siehe POST /noten/track)
-- anon_id = zufällige, clientseitig generierte ID aus localStorage, NUR nach Consent-Banner-
-- Zustimmung gesetzt; ohne Zustimmung bleibt anon_id NULL — jede Zeile dann ein einzelner,
-- nicht mit anderen Aufrufen verknüpfbarer anonymer Seitenaufruf (kein Wiedererkennen möglich,
-- daher ohne Einwilligung nach §25 TDDDG zulässig, siehe Datenschutzerklärung Ziffer 3/10).
-- Mit anon_id wird wie bei manager_session die jüngste offene Zeile verlängert statt eine neue
-- angelegt (Heartbeat-Muster, 2-Minuten-Fenster) — ohne anon_id wird immer eine neue Zeile
-- eingefügt (kein Wiedererkennen möglich, jede Zeile = 1 Seitenaufruf).
CREATE TABLE IF NOT EXISTS noten_guest_visit (
    id          CHAR(36)    NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    anon_id     CHAR(36)    NULL DEFAULT NULL,        -- NULL = Consent abgelehnt/noch nicht erteilt
    started_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    device_type VARCHAR(10) NULL DEFAULT NULL, -- 'mobile' | 'tablet' | 'desktop', aus User-Agent geparst; NULL = nicht erkennbar
    os          VARCHAR(20) NULL DEFAULT NULL,
    browser     VARCHAR(20) NULL DEFAULT NULL,
    INDEX idx_noten_guest_visit_lookup (anon_id, ended_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: notification
CREATE TABLE IF NOT EXISTS notification (
    id          CHAR(36)     NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    sender_id   CHAR(36)     NULL DEFAULT NULL,   -- NULL = Systemnachricht
    receiver_id CHAR(36)     NOT NULL,
    title       VARCHAR(255) NOT NULL,
    message     TEXT         NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at     DATETIME     NULL DEFAULT NULL,
    FOREIGN KEY (receiver_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: notification_preference
CREATE TABLE IF NOT EXISTS notification_preference (
    manager_id CHAR(36)    NOT NULL,
    event_type VARCHAR(50) NOT NULL,
    enabled    BOOL        NOT NULL DEFAULT 1,
    PRIMARY KEY (manager_id, event_type),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: appearance_preference (Erscheinungs-Einstellungen je Nutzer, unabhängig vom Gerät — getrennt von den
-- Benachrichtigungen; bisher die Einträge der Topbar: 'topbar_{desktop|mobile}_{lukaten|karte|…}'. Fehlende Zeile =
-- Standard aus AppearanceTrait. Migration: 2026-10-09_appearance_preference.sql)
CREATE TABLE IF NOT EXISTS appearance_preference (
    manager_id CHAR(36)    NOT NULL,
    pref_key   VARCHAR(50) NOT NULL,
    enabled    BOOL        NOT NULL DEFAULT 1,
    PRIMARY KEY (manager_id, pref_key),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: rating_presence (wer gerade welchen Verein auf /daten/ratings offen hat — "schaut gerade mit")
CREATE TABLE IF NOT EXISTS rating_presence (
    manager_id  CHAR(36) NOT NULL PRIMARY KEY,  -- eine Zeile je Manager, bei jedem Abruf von GET /player_rating/live überschrieben
    matchday_id CHAR(36) NOT NULL,
    club_id     CHAR(36) NOT NULL,
    seen_at     DATETIME NOT NULL,              -- letzter Abruf; mitschauend = innerhalb der letzten 15 s
    INDEX idx_rating_presence_club (matchday_id, club_id, seen_at),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_achievement
CREATE TABLE IF NOT EXISTS manager_achievement (
    id             CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id     CHAR(36)     NOT NULL,
    achievement_id CHAR(36)     NOT NULL,  -- Referenz auf achievement.id (gleiche DB)
    earned_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason         VARCHAR(255) NULL DEFAULT NULL,
    seen_at        DATETIME     NULL DEFAULT NULL,
    level          ENUM('bronze', 'silver', 'gold') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'gold',
    FOREIGN KEY (manager_id)     REFERENCES manager(id),
    FOREIGN KEY (achievement_id) REFERENCES achievement(id),
    UNIQUE KEY uk_manager_achievement (manager_id, achievement_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_stadium (welche Stadien hat ein Manager als besucht markiert)
CREATE TABLE IF NOT EXISTS manager_stadium (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36) NOT NULL,
    stadium_id CHAR(36) NOT NULL,  -- Referenz auf stadium.id (gleiche DB)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (stadium_id) REFERENCES stadium(id),
    UNIQUE KEY uk_manager_stadium (manager_id, stadium_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: manager_country (Länderpunkte auf der Karte — welche Länder ein Manager als besucht markiert hat;
-- das Markieren eines Stadions schreibt das Land des Vereins automatisch mit gut)
-- Migration: 2026-09-28_manager_country.sql
CREATE TABLE IF NOT EXISTS manager_country (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36) NOT NULL,
    country_id CHAR(2)  NOT NULL,  -- Referenz auf country.id (gleiche DB)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (country_id) REFERENCES country(id),
    UNIQUE KEY uk_manager_country (manager_id, country_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: maintainer_contribution (wem die Einträge eines player_rating gehören)
-- player_rating_id ist Referenz auf player_rating.id (kein FK). Ein Eintrag gehört dem, dessen Wert gilt
-- (PlayerRatingTrait::assignContribution()): Einsatz und Note haben je Bewertung einen Besitzer —
-- korrigiert Manager B eine Note von Manager A, geht der Eintrag an B über, A verliert ihn. Einen
-- Statistik-Eintrag hat jeder Manager, von dem mindestens eine gültige Angabe stammt (A das erste Tor,
-- B das zweite → beide eine Zeile) — deshalb UNIQUE über (rating, Kategorie, Manager). Speichern ohne
-- Änderung zählt nicht, ein zurückgesetzter Wert gehört niemandem. Zeilen aus der Zeit davor
-- (akkumuliert: jeder, der eine Kategorie gespeichert hat) bleiben, bis der Wert sich ändert.
CREATE TABLE IF NOT EXISTS maintainer_contribution (
    id                CHAR(36)                                            NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id        CHAR(36)                                            NOT NULL,
    player_rating_id  CHAR(36)                                            NOT NULL,
    contribution_type ENUM('participation', 'stats', 'note') CHARACTER SET utf8mb4 NOT NULL,
    created_at        DATETIME                                            NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    UNIQUE KEY uk_contribution (player_rating_id, contribution_type, manager_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: maintainer_contribution_log (Verlauf: wer hat welchen Wert einer Bewertung wann gesetzt)
-- Grundlage für die Zuordnung in maintainer_contribution: Einsatz und Note gehören dem, der den gültigen Wert
-- als Erster so eingetragen hat; bei der Statistik gehört jede Angabe (das n-te Tor, der SdS, …) dem, der sie
-- als Erster eingetragen hat — ändern und wieder zurückstellen bringt also nichts.
-- Migration: 2026-10-07_maintainer_contribution_log.sql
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

-- ── "Die Klebrigsten" (Sticker-Album; Migration: migrate_stickers.sql) ─────────────

-- Tabelle: sticker (eingefrorenes Album einer Saison; POST /sticker/album/sync ergänzt nur, löscht nie)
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

-- Tabelle: sticker_pack (vergebene Packs; source_key macht die Vergabe idempotent)
CREATE TABLE IF NOT EXISTS sticker_pack (
    id         CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)     NOT NULL,
    season_id  CHAR(36)     NOT NULL,
    source     ENUM('daily', 'milestone', 'matchday_best', 'admin', 'shop', 'birthday', 'christmas', 'streak', 'kegeln') CHARACTER SET utf8mb4 NOT NULL, -- birthday/christmas: Migration 2026-09-29_sticker_pack_special.sql, streak: 2026-10-02_sticker_pack_streak.sql, kegeln: 2026-12-04_sticker_pack_kegeln.sql
    pack_kind  VARCHAR(20)  NULL,      -- Shop: normal | big | club | special (Design + Inhalt); NULL = aus source (Migration: migrate_sticker_pack_kind.sql)
    source_key VARCHAR(120) NOT NULL,  -- z.B. 'daily:2026-09-25', 'milestone:{team_id}:200', 'matchday_best:{team_id}:{matchday_id}', 'shop:{offer_key}:{uuid}', 'birthday:2026', 'christmas:2026', 'streak:2026-10-02', 'kegeln:{Kegel-Tag}:{player_id}'
    league_id  CHAR(36)     NULL,      -- Liga des Ereignisses (Meilenstein/Spieltagsbester) bzw. Hauptliga, aus der ein Shop-Kauf bezahlt wurde
    club_id    CHAR(36)     NULL,      -- Vereins-Pack (Shop): nur Sticker dieses Vereins (Migration: migrate_sticker_shop_pack.sql)
    eur_purchase_id CHAR(36) NULL,     -- Euro-Kauf (sticker_eur_purchase), aus dem das Pack stammt (Migration: migrate_sticker_shop_eur.sql)
    size       TINYINT UNSIGNED NOT NULL,
    guaranteed_new TINYINT UNSIGNED NULL,  -- so viele Karten garantiert neu (NULL = Regel je source; Shop-Packs je Pack-Art)
    holo_min   TINYINT UNSIGNED NULL,      -- so viele Karten mindestens Holo (Special-Pack: 1; Migration: migrate_sticker_pack_kind.sql)
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    announced_at DATETIME   NULL,      -- NULL = noch nicht groß angekündigt (Migration: migrate_sticker_pack_announced.sql)
    opened_at  DATETIME     NULL,      -- NULL = ungeöffnet
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    FOREIGN KEY (league_id)  REFERENCES league(id),
    UNIQUE KEY uk_sticker_pack (manager_id, source_key),
    KEY idx_sticker_pack_open (manager_id, opened_at)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: sticker_pull (gezogene Karten, beim Öffnen serverseitig gewürfelt; Sammlung = Summe der Züge)
CREATE TABLE IF NOT EXISTS sticker_pull (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    pack_id    CHAR(36) NOT NULL,
    manager_id CHAR(36) NOT NULL,
    sticker_id CHAR(36) NOT NULL,
    slot       TINYINT UNSIGNED NOT NULL,  -- Reihenfolge im Pack
    holo       ENUM('silver', 'gold', 'festive') CHARACTER SET utf8mb4 NULL,  -- NULL = normale Karte; festive = Holo "Kegeln" (Bier als Grund — goldenes Bier mit Blasen, Schaum oben — unter der Facetten-Folie), nur aus dem Kegel-Pack (Migration 2026-12-04_sticker_pack_kegeln.sql)
    trade_id   CHAR(36) NULL DEFAULT NULL,  -- per Tausch erhalten (sticker_trade) — manager_id ist dann der neue Besitzer
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pack_id)    REFERENCES sticker_pack(id) ON DELETE CASCADE,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (sticker_id) REFERENCES sticker(id),
    KEY idx_sticker_pull_manager (manager_id, sticker_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: sticker_eur_purchase (Euro-Kauf im Klebrigsten-Shop per PayPal.me — Packs sofort, Admin bestätigt
-- die Zahlung (paid) oder storniert (cancelled → Packs + Karten gelöscht); solange pending sind Karten daraus
-- nicht tauschbar). Migration: migrate_sticker_shop_eur.sql
CREATE TABLE IF NOT EXISTS sticker_eur_purchase (
    id           CHAR(36)    NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id   CHAR(36)    NOT NULL,
    season_id    CHAR(36)    NOT NULL,
    offer_key    VARCHAR(30) NOT NULL,
    amount_cents INT         NOT NULL,
    code         VARCHAR(12) NOT NULL,                  -- Kauf-Code für den PayPal-Verwendungszweck, z.B. DK-4F2A
    status       ENUM('pending', 'paid', 'cancelled') CHARACTER SET utf8mb4 NOT NULL DEFAULT 'pending',
    created_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at   DATETIME    NULL DEFAULT NULL,
    handled_by   CHAR(36)    NULL DEFAULT NULL,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    UNIQUE KEY uk_sticker_eur_purchase_code (code),
    KEY idx_sticker_eur_purchase_status (status),
    KEY idx_sticker_eur_purchase_manager (manager_id, season_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: sticker_trade (Tauschangebot unter Managern: from bietet to eigene Doppelte gegen dessen Doppelte)
-- Migration: migrate_sticker_trade.sql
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

-- Tabelle: sticker_trade_item (je Sticker eine Zeile; giver_id = wer ihn abgibt)
CREATE TABLE IF NOT EXISTS sticker_trade_item (
    id         CHAR(36) NOT NULL PRIMARY KEY DEFAULT (UUID()),
    trade_id   CHAR(36) NOT NULL,
    sticker_id CHAR(36) NOT NULL,
    giver_id   CHAR(36) NOT NULL,
    FOREIGN KEY (trade_id)   REFERENCES sticker_trade(id) ON DELETE CASCADE,
    FOREIGN KEY (sticker_id) REFERENCES sticker(id),
    UNIQUE KEY uk_sticker_trade_item (trade_id, sticker_id, giver_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: lukaten_transaction — das Kontobuch der Lukaten (ein Konto je Manager, unabhängig von Liga und Saison):
-- eine Zeile je Bewegung, source_key macht die Buchung idempotent. Kontostand = Summe dieser Zeilen + Tipps (live aus
-- h2h_prediction der Liga-DBs) − alte Shop-Käufe (sticker_shop_purchase der Liga-DBs), siehe LukatenAccountTrait.
-- Konzept: docs/lukaten-economy-concept.md. Migrationen: 2026-10-07_lukaten_account.sql, 2026-10-07_lukaten_live.sql
CREATE TABLE IF NOT EXISTS lukaten_transaction (
    id         CHAR(36)      NOT NULL PRIMARY KEY DEFAULT (UUID()),
    manager_id CHAR(36)      NOT NULL,
    amount     DECIMAL(10,2) NOT NULL,      -- + Gutschrift, − Ausgabe
    source     VARCHAR(20)   NOT NULL,      -- season_bonus | entries | eur | eur_cancel | pack | slot | wheel
    source_key VARCHAR(120)  NOT NULL,      -- je Manager eindeutig → idempotent: 'season:{season_id}' (Startbonus, einer je Manager und Saison), 'entries:{matchday_id}' (Einträge eines Spieltags), 'eur:{purchase_id}' / 'eur_cancel:{purchase_id}' (Lukaten-Kauf / Storno, sticker_eur_purchase), 'pack:{pack_id}', 'slot:{spin_id}' (Dreh in der Spielhalle, Betrag = Gewinn − Einsatz)
    season_id  CHAR(36)      NULL,          -- Saison der Bewegung (nur zur Auswertung — das Konto ist saisonübergreifend)
    pack_id    CHAR(36)      NULL,          -- gekauftes Pack (source = pack)
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE,
    FOREIGN KEY (season_id)  REFERENCES season(id),
    UNIQUE KEY uk_lukaten_transaction (manager_id, source_key),
    KEY idx_lukaten_transaction_source (source, season_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: lukaten_price_level — je Tag die Preisstufe der Lukaten-Packs (bis 2026-11-02 je Woche ab Montag), festgelegt
-- beim ersten Abruf des Tags und neu bei jedem Spieltagsabschluss, aus dem Mittel der Lukaten im Umlauf über die letzten
-- 7 Tage (Migration: 2026-10-23_lukaten_price_level.sql)
CREATE TABLE IF NOT EXISTS lukaten_price_level (
    week_start      DATE          NOT NULL PRIMARY KEY,  -- der Tag, für den die Stufe gilt (Name aus der Zeit der Wochen-Stufen)
    level           TINYINT       NOT NULL,              -- Index in lukatenAccountConfig()['price_levels'], 0 = Grundpreise
    factor          DECIMAL(4,2)  NOT NULL,              -- Faktor auf die Grundpreise, wie er in dieser Woche galt
    avg_circulation DECIMAL(12,2) NULL,                  -- Mittel der Lukaten im Umlauf über die 7 Tage bis zur Festlegung
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: slot_spin — Spielhalle (einarmiger Bandit): je Dreh eine Zeile; gebucht wird er zusätzlich im Kontobuch
-- (lukaten_transaction, source 'slot'), siehe SlotTrait (Migration: 2026-10-27_slot_spin.sql)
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

-- Tabelle: matchday_summary (Spieltags-Zusammenfassung je Manager und Liga, beim Spieltagsabschluss festgehalten;
-- die Webapp blendet die noch nicht gesehenen der letzten Tage einmal groß ein — Migration: 2026-10-08_matchday_summary.sql)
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

-- Tabelle: matchday_wheel ("Dreh den Nils" — Glücksrad in der Spieltags-Zusammenfassung, siehe MatchdayWheelTrait:
-- ein Admin schaltet es je Spieltag und Liga frei, keine Zeile = aus — Migration: 2026-12-18_matchday_wheel.sql)
CREATE TABLE IF NOT EXISTS matchday_wheel (
    league_id   CHAR(36) NOT NULL,
    matchday_id CHAR(36) NOT NULL,  -- matchday.id (kein FK)
    enabled_by  CHAR(36) NULL,      -- Admin (kein FK)
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (league_id, matchday_id),
    FOREIGN KEY (league_id) REFERENCES league(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Tabelle: matchday_wheel_spin (je Manager und Spieltag höchstens ein Dreh am Glücksrad; der Bonus steht zusätzlich im
-- Kontobuch: lukaten_transaction source 'wheel', Schlüssel wheel:{matchday_id} — Migration: 2026-12-18_matchday_wheel.sql)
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

-- Tabelle: wrapped_view (Wrapped = Jahresrückblick in der Weihnachtszeit, siehe WrappedTrait: je Manager und Jahr,
-- ob das Banner gesehen wurde und wie oft das Wrapped angesehen wurde — Migration: 2026-12-09_wrapped_view.sql)
CREATE TABLE IF NOT EXISTS wrapped_view (
    manager_id          CHAR(36) NOT NULL,
    year                SMALLINT NOT NULL,
    banner_dismissed_at DATETIME NULL DEFAULT NULL,  -- Banner gesehen (angesehen oder übersprungen), NULL = noch zeigen
    first_viewed_at     DATETIME NULL DEFAULT NULL,
    last_viewed_at      DATETIME NULL DEFAULT NULL,
    view_count          INT      NOT NULL DEFAULT 0,
    PRIMARY KEY (manager_id, year),
    FOREIGN KEY (manager_id) REFERENCES manager(id) ON DELETE CASCADE
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Achievements (v2)
-- Spaltenreihenfolge: id, condition_key, name, description, icon, threshold_bronze, threshold_silver, threshold_gold
INSERT IGNORE INTO achievement (id, condition_key, name, description, icon, threshold_bronze, threshold_silver, threshold_gold) VALUES
(UUID(), 'season_champion',     'Der Besteste',                  'Werde Meister in einer Saison',                                                                'cup',          NULL, NULL, NULL),
(UUID(), 'matchday_wins',       'Platz an der Sonne',            'Gewinne {threshold} Spieltage in einer Saison',                                                'medal',        8,    12,   16  ),
(UUID(), 'century',             'Jahrhundertelf',                'Hole {threshold} Punkten an einem Spieltag',                                                   'rocket',       80,   90,   100 ),
(UUID(), 'win_streak_3',        'Never change a winning team',   'Gewinne 3 Spieltage in Folge',                                                                 'streak',       NULL, NULL, NULL),
(UUID(), 'sds_4',               'Ein Käfig voller Helden',       'Stelle 4 Spieler des Spiels auf',                                                              'sds',          NULL, NULL, NULL),
(UUID(), 'season_points',       'Punkteflut',                    'Sammle {threshold} Punkte in einer Saison',                                                    'points',       1400, 1500, 1600),
(UUID(), 'season_goals',        'Bomber der Nation',             'Schieße {threshold} Tore in einer Saison',                                                     'cannon',       70,   80,   90  ),
(UUID(), 'season_assists',      'Vorlagenkönig',                 'Sammle {threshold} Vorlagen in einer Saison',                                                  'assists',      60,   65,   70  ),
(UUID(), 'kraken',              'Datenkrake',                    'Trage alle Aufstellungen und Noten eines Spieltags ein',                                       'kraken',       NULL, NULL, NULL),
(UUID(), 'ants',                'Kleine ganz Groß',              'Dein 0,5-Mio-Spieler hat {threshold} Punkte gesammelt',                                        'ants',         10,   20,   30  ),
(UUID(), 'outbid',              'Zuschlag!',                     'Überbiete 5 unambitionierte Manager auf dem Transfermarkt',                                    'offer',        NULL, NULL, NULL),
(UUID(), 'kegelkasse',          'Ich zahl das',                  'Zahle 3 Spieltage in Folge den vollen Betrag in die Kegelkasse',                               'pay',          NULL, NULL, NULL),
(UUID(), 'matchday_goals',      'Schützenfest',                  'Erziele {threshold} Tore an einem Spieltag',                                                   'goals',        8,    9,    10  ),
(UUID(), 'matchday_assists',    'Ohne mich läuft nix',           'Sammle {threshold} Vorlagen an einem Spieltag',                                                'dish',         6,    7,    8   ),
(UUID(), 'season_red_cards',    'Hardkohr',                      'Sammle {threshold} Platzverweise in einer Saison',                                             'attack',       4,    6,    8   ),
(UUID(), 'season_transfers',    'Auf Einkaufstour',              'Kaufe 80 Spieler in einer Saison',                                                             'shopping',     NULL, NULL, NULL),
(UUID(), 'youth_squad',         'Jugend forscht',                'Deine Startelf besteht nur aus U23 Spielern',                                                  'dragon',       NULL, NULL, NULL),
(UUID(), 'veteran_squad',       'Rentnerelf',                    'Der Altersschnitt deiner Startelf ist Ü30',                                                    'expendables',  NULL, NULL, NULL),
(UUID(), 'tall_squad',          'Lange Kerle',                   'Stelle min. 7 Spieler auf, die 1.90m oder größer sind',                                        'tall',         NULL, NULL, NULL),
(UUID(), 'birthday',            'Geburtstagskind',               'Stelle einen Spieler auf, der am Wochehende Geburtstag hat und 10 oder mehr Punkte bekommt',   'birthday',     NULL, NULL, NULL),
(UUID(), 'phantoms',            'Geister',                       'Stelle 2 Spieler auf, die auch in echt in der Startelf waren aber keine Note bekommen haben',  'ghost',        NULL, NULL, NULL),
(UUID(), 'sad',                 'Transfer-Reue',                 'Verkaufe einen Spieler, der am nächsten Spieltag SDS wird',                                    'sad',          NULL, NULL, NULL),
(UUID(), 'bench',               'Bankdrücker',                   'Habe 2 Spieler auf der Bank, die SDS werden',                                                  'bench',        NULL, NULL, NULL),
(UUID(), 'goalkeeper_scorer',   'Torwart-Torschütze',            'Habe einen Torwart in deiner Startelf, der ein Tor erzielt',                                   'keeper',       NULL, NULL, NULL),
(UUID(), 'perfect',             'Alles perfekt',                 'Habe die perfekte Startelf an einem guten Spieltag',                                           'perfect',      NULL, NULL, NULL),
(UUID(), 'bird',                'Pechvogel',                     'Stelle 2 Spieler auf, die an einem Spieltag eine 6 kassieren',                                 'bird',         NULL, NULL, NULL),
(UUID(), 'thief',               'Bankräuber',                    'Dein Spieler sammelt von der Bank aus mehr Punkte als in deiner Startelf',                     'thief',        NULL, NULL, NULL),
(UUID(), 'mirror',              'Narzisst',                      'Habe 3 Spieler im Kader mit deinem wundervollen Vornamen',                                     'mirror',       NULL, NULL, NULL),
(UUID(), 'champion_no_cards',   'Meister ohne Tadel',            'Werde Meister in einer Saison, ohne eine einzige Karte gesammelt zu haben',                    'goddess',      NULL, NULL, NULL),
(UUID(), 'last_no_cards',       'Zu weich',                      'Werde Letzter in einer Saison, ohne eine einzige Karte gesammelt zu haben',                    'rabbit',       NULL, NULL, NULL),
(UUID(), 'heart',               'Nationalelf',                   'Alle Spieler deines Kaders haben die gleiche Nationalität (gültiger Kader)',                   'flag',         NULL, NULL, NULL),
(UUID(), 'map',                 'Lokalmatadoren',                '3 deiner Spieler kommen aus der gleichen Stadt',                                               'city',         NULL, NULL, NULL),
(UUID(), 'transfermarkt_geschlagen', 'Schlag den Markt',           'Schlage die beste freie Elf in einer Saison mindestens 3 Mal',                                   'competition',  NULL, NULL, NULL);
