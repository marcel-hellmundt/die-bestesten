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
