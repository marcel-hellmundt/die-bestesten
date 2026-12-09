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
