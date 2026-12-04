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
