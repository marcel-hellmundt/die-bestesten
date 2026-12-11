-- ════════════════════════════════════════════════════════════════════════════════════════════════════════
-- Wrapped 2026 — Statistiken je Kategorie zum Anschauen (liest nur, schreibt nichts)
-- ════════════════════════════════════════════════════════════════════════════════════════════════════════
--
-- Zweck: Werte aller Manager der Hauptliga im Kalenderjahr 2026 ansehen, um je Slide Titel-Varianten und
-- Schwellen festzulegen (z.B. "Torfieber" ab Platz 3, "Torflaute" unter dem Schnitt). Danach wandern die
-- Kategorien in WrappedTrait::wrappedCategories() (API) und wrapped/wrapped-slides.ts (Texte).
--
-- So ausführen:
--   1. In der LIGA-DB der Hauptliga ausführen (USE <liga_db>).
--      Die globale DB ist überall schon eingesetzt (usr_ud16_151_1).
--   2. Erst den Block "Vorbereitung" ausführen (legt zwei temporäre Tabellen für diese Sitzung an),
--      dann beliebige Abfragen darunter — in derselben Verbindung.
--
-- Jede Abfrage liefert je Manager: wert, liga_schnitt (Durchschnitt aller Manager der Vergleichsgruppe) und
-- platz (1 = höchster Wert, Gleichstand = gleicher Platz). Vergleichsgruppe wie in der API: alle Manager mit
-- mindestens einem gewerteten Spieltag (team_rating, invalid = 0) mit Anpfiff 2026 in dieser Liga.
-- Kalenderjahr = Spieltage mit Anpfiff 01.01.2026–31.12.2026 (Rückrunde 2025/26 + Hinrunde 2026/27).


-- ── Vorbereitung ────────────────────────────────────────────────────────────────────────────────────────

SET @von = '2026-01-01 00:00:00', @bis = '2027-01-01 00:00:00';

-- Division der Liga (Fallback wie in der API: 1. Bundesliga)
SET @division = COALESCE(
  (SELECT division_id FROM usr_ud16_151_1.league WHERE db_name = DATABASE()),
  (SELECT id FROM usr_ud16_151_1.division WHERE level = 1 AND LOWER(country_id) = 'de' LIMIT 1)
);

-- abgeschlossene Spieltage des Jahres
DROP TEMPORARY TABLE IF EXISTS wr_md;
CREATE TEMPORARY TABLE wr_md AS
SELECT id, season_id, number, kickoff_date
FROM usr_ud16_151_1.matchday
WHERE division_id = @division AND completed = 1 AND kickoff_date >= @von AND kickoff_date < @bis;

-- Vergleichsgruppe
DROP TEMPORARY TABLE IF EXISTS wr_mgr;
CREATE TEMPORARY TABLE wr_mgr AS
SELECT t.manager_id, m.manager_name
FROM team_rating tr
JOIN team t ON t.id = tr.team_id
JOIN wr_md md ON md.id = tr.matchday_id
JOIN usr_ud16_151_1.manager m ON m.id = t.manager_id
WHERE tr.invalid = 0
GROUP BY t.manager_id, m.manager_name;

-- Kontrolle: Spieltage je Saison im Jahr, Größe der Vergleichsgruppe
SELECT season_id, COUNT(*) AS spieltage, MIN(number) AS von_nr, MAX(number) AS bis_nr FROM wr_md GROUP BY season_id;
SELECT COUNT(*) AS manager FROM wr_mgr;


-- ── 1. Spiel: Summen aus team_rating (Punkte, Tore, Vorlagen, Weiße Westen, SdS, Karten) ───────────────
-- (schon in der API: points, goals, assists, clean_sheets, sds, red_cards, yellow_red_cards)

SELECT g.manager_name,
       x.spieltage, x.punkte, ROUND(x.punkte / NULLIF(x.spieltage, 0), 1) AS punkte_je_spieltag,
       x.tore, x.vorlagen, x.weisse_westen, x.sds, x.rot, x.gelb_rot, x.ungueltig,
       ROUND(AVG(x.punkte) OVER (), 1) AS schnitt_punkte,
       ROUND(AVG(x.tore) OVER (), 1)   AS schnitt_tore,
       RANK() OVER (ORDER BY x.punkte DESC) AS platz_punkte,
       RANK() OVER (ORDER BY x.tore DESC)   AS platz_tore
FROM wr_mgr g
JOIN (
  SELECT t.manager_id,
         SUM(tr.invalid = 0) AS spieltage, SUM(tr.points) AS punkte, SUM(tr.goals) AS tore, SUM(tr.assists) AS vorlagen,
         SUM(tr.clean_sheet) AS weisse_westen, SUM(tr.sds) AS sds, SUM(tr.red_cards) AS rot,
         SUM(tr.yellow_red_cards) AS gelb_rot, SUM(tr.invalid) AS ungueltig
  FROM team_rating tr JOIN team t ON t.id = tr.team_id JOIN wr_md md ON md.id = tr.matchday_id
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY x.punkte DESC;


-- ── 2. Bester und schlechtester Spieltag (gewertet) ─────────────────────────────────────────────────────

SELECT g.manager_name, x.bester, x.schlechtester,
       ROUND(AVG(x.bester) OVER (), 1) AS schnitt_bester,
       RANK() OVER (ORDER BY x.bester DESC) AS platz_bester
FROM wr_mgr g
JOIN (
  SELECT t.manager_id, MAX(tr.points) AS bester, MIN(tr.points) AS schlechtester
  FROM team_rating tr JOIN team t ON t.id = tr.team_id JOIN wr_md md ON md.id = tr.matchday_id
  WHERE tr.invalid = 0
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY x.bester DESC;


-- ── 3. Spieltagssiege und rote Laternen (Platz 1 bzw. Letzter am Spieltag, Gleichstand zählt für alle) ──

SELECT g.manager_name,
       COALESCE(x.siege, 0) AS spieltagssiege, COALESCE(x.letzter, 0) AS letzter_platz,
       ROUND(AVG(COALESCE(x.siege, 0)) OVER (), 1) AS schnitt_siege,
       RANK() OVER (ORDER BY COALESCE(x.siege, 0) DESC) AS platz_siege
FROM wr_mgr g
LEFT JOIN (
  SELECT manager_id, SUM(r_top = 1) AS siege, SUM(r_bottom = 1) AS letzter
  FROM (
    SELECT t.manager_id,
           RANK() OVER (PARTITION BY tr.matchday_id ORDER BY tr.points DESC) AS r_top,
           RANK() OVER (PARTITION BY tr.matchday_id ORDER BY tr.points ASC)  AS r_bottom
    FROM team_rating tr JOIN team t ON t.id = tr.team_id JOIN wr_md md ON md.id = tr.matchday_id
    WHERE tr.invalid = 0
  ) r
  GROUP BY manager_id
) x ON x.manager_id = g.manager_id
ORDER BY spieltagssiege DESC;


-- ── 4. Punkte auf der Bank liegen gelassen (Kader, aber nicht aufgestellt) ───────────────────────────────

SELECT g.manager_name, COALESCE(x.bankpunkte, 0) AS bankpunkte,
       ROUND(AVG(COALESCE(x.bankpunkte, 0)) OVER (), 1) AS schnitt,
       RANK() OVER (ORDER BY COALESCE(x.bankpunkte, 0) DESC) AS platz
FROM wr_mgr g
LEFT JOIN (
  SELECT t.manager_id, SUM(GREATEST(COALESCE(pr.points, 0), 0)) AS bankpunkte
  FROM team_lineup tl
  JOIN team t ON t.id = tl.team_id
  JOIN wr_md md ON md.id = tl.matchday_id
  JOIN usr_ud16_151_1.player_rating pr ON pr.player_id = tl.player_id AND pr.matchday_id = tl.matchday_id
  WHERE tl.nominated = 0
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY bankpunkte DESC;


-- ── 4b. Banktore: Tore von Kaderspielern, die an dem Spieltag nicht aufgestellt waren ───────────────────
-- (in der API: bench_goals) — dazu je Manager der Spieler mit den meisten Banktoren

SELECT g.manager_name, COALESCE(x.banktore, 0) AS banktore,
       ROUND(AVG(COALESCE(x.banktore, 0)) OVER (), 1) AS schnitt,
       MIN(COALESCE(x.banktore, 0)) OVER () AS min_wert,
       MAX(COALESCE(x.banktore, 0)) OVER () AS max_wert,
       RANK() OVER (ORDER BY COALESCE(x.banktore, 0) DESC) AS platz,
       top.displayname AS meiste_banktore, top.tore AS dessen_banktore
FROM wr_mgr g
LEFT JOIN (
  SELECT t.manager_id, SUM(pr.goals) AS banktore
  FROM team_lineup tl
  JOIN team t ON t.id = tl.team_id
  JOIN wr_md md ON md.id = tl.matchday_id
  JOIN usr_ud16_151_1.player_rating pr ON pr.player_id = tl.player_id AND pr.matchday_id = tl.matchday_id
  WHERE tl.nominated = 0 AND pr.goals > 0
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
LEFT JOIN (
  SELECT manager_id, displayname, tore
  FROM (
    SELECT t.manager_id, p.displayname, SUM(pr.goals) AS tore,
           ROW_NUMBER() OVER (PARTITION BY t.manager_id ORDER BY SUM(pr.goals) DESC) AS r
    FROM team_lineup tl
    JOIN team t ON t.id = tl.team_id
    JOIN usr_ud16_151_1.matchday md ON md.id = tl.matchday_id
    JOIN usr_ud16_151_1.player_rating pr ON pr.player_id = tl.player_id AND pr.matchday_id = tl.matchday_id
    JOIN usr_ud16_151_1.player p ON p.id = tl.player_id
    WHERE tl.nominated = 0 AND pr.goals > 0
      AND md.division_id = @division AND md.completed = 1 AND md.kickoff_date >= @von AND md.kickoff_date < @bis
    GROUP BY t.manager_id, p.id, p.displayname
  ) s WHERE r = 1
) top ON top.manager_id = g.manager_id
ORDER BY banktore DESC;


-- ── 5. Dein punktbester Spieler (nur Punkte, die er aufgestellt für dich geholt hat) — Top 3 je Manager ──

SELECT manager_name, platz, displayname, punkte, einsaetze
FROM (
  SELECT g.manager_name, p.displayname, SUM(pr.points) AS punkte, COUNT(*) AS einsaetze,
         ROW_NUMBER() OVER (PARTITION BY g.manager_id ORDER BY SUM(pr.points) DESC) AS platz
  FROM team_lineup tl
  JOIN team t ON t.id = tl.team_id
  JOIN wr_mgr g ON g.manager_id = t.manager_id
  JOIN wr_md md ON md.id = tl.matchday_id
  JOIN usr_ud16_151_1.player_rating pr ON pr.player_id = tl.player_id AND pr.matchday_id = tl.matchday_id
  JOIN usr_ud16_151_1.player p ON p.id = tl.player_id
  WHERE tl.nominated = 1
  GROUP BY g.manager_id, g.manager_name, p.id, p.displayname
) x
WHERE platz <= 3
ORDER BY manager_name, platz;


-- ── 6. Dauerbrenner: am häufigsten aufgestellter Spieler — Top 3 je Manager ─────────────────────────────

SELECT manager_name, platz, displayname, aufgestellt
FROM (
  SELECT g.manager_name, p.displayname, COUNT(*) AS aufgestellt,
         ROW_NUMBER() OVER (PARTITION BY g.manager_id ORDER BY COUNT(*) DESC) AS platz
  FROM team_lineup tl
  JOIN team t ON t.id = tl.team_id
  JOIN wr_mgr g ON g.manager_id = t.manager_id
  JOIN wr_md md ON md.id = tl.matchday_id
  JOIN usr_ud16_151_1.player p ON p.id = tl.player_id
  WHERE tl.nominated = 1
  GROUP BY g.manager_id, g.manager_name, p.id, p.displayname
) x
WHERE platz <= 3
ORDER BY manager_name, platz;


-- ── 7. Transfermarkt: Käufe, Verkäufe, ausgegeben, eingenommen (Buchungen 2026, ohne Zulosung/Tausch) ───

SELECT g.manager_name,
       COALESCE(x.kaeufe, 0) AS kaeufe, COALESCE(x.verkaeufe, 0) AS verkaeufe,
       COALESCE(x.ausgegeben, 0) AS ausgegeben_eur, COALESCE(x.eingenommen, 0) AS eingenommen_eur,
       COALESCE(x.teuerster_kauf, 0) AS teuerster_kauf_eur,
       ROUND(AVG(COALESCE(x.kaeufe, 0)) OVER (), 1) AS schnitt_kaeufe,
       RANK() OVER (ORDER BY COALESCE(x.kaeufe, 0) DESC) AS platz_kaeufe
FROM wr_mgr g
LEFT JOIN (
  SELECT t.manager_id,
         SUM(tx.reason LIKE 'Spielerkauf%')                              AS kaeufe,
         SUM(tx.reason LIKE 'Spielerverkauf%')                           AS verkaeufe,
         -SUM(CASE WHEN tx.reason LIKE 'Spielerkauf%' THEN tx.amount END) AS ausgegeben,
         SUM(CASE WHEN tx.reason LIKE 'Spielerverkauf%' THEN tx.amount END) AS eingenommen,
         -MIN(CASE WHEN tx.reason LIKE 'Spielerkauf%' THEN tx.amount END) AS teuerster_kauf
  FROM `transaction` tx JOIN team t ON t.id = tx.team_id
  WHERE tx.created_at >= @von AND tx.created_at < @bis
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY kaeufe DESC;


-- ── 8. Gebote: abgegeben, gewonnen, Quote (Transferphasen 2026) ─────────────────────────────────────────

SELECT g.manager_name,
       COALESCE(x.gebote, 0) AS gebote, COALESCE(x.gewonnen, 0) AS gewonnen,
       ROUND(100 * COALESCE(x.gewonnen, 0) / NULLIF(x.gebote, 0)) AS quote_pct,
       COALESCE(x.ueberboten_um, 0) AS mehr_als_marktwert_eur,
       RANK() OVER (ORDER BY COALESCE(x.gebote, 0) DESC) AS platz_gebote
FROM wr_mgr g
LEFT JOIN (
  SELECT t.manager_id,
         SUM(o.status IN ('success', 'lost')) AS gebote,
         SUM(o.status = 'success') AS gewonnen,
         SUM(CASE WHEN o.status = 'success' THEN o.offer_value - COALESCE(o.price_snapshot, o.offer_value) END) AS ueberboten_um
  FROM offer o JOIN team t ON t.id = o.team_id
  WHERE o.created_at >= @von AND o.created_at < @bis
  GROUP BY t.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY gebote DESC;


-- ── 9. Bestico: Tipps auf H2H-Matches mit Anpfiff 2026 ──────────────────────────────────────────────────

SELECT g.manager_name,
       COALESCE(x.tipps, 0) AS tipps, COALESCE(x.richtig, 0) AS richtig,
       ROUND(100 * COALESCE(x.richtig, 0) / NULLIF(x.ausgewertet, 0)) AS trefferquote_pct,
       COALESCE(x.einsatz, 0) AS einsatz_lukaten, ROUND(COALESCE(x.gewinn, 0) - COALESCE(x.einsatz, 0), 2) AS saldo_lukaten,
       RANK() OVER (ORDER BY COALESCE(x.richtig, 0) DESC) AS platz_richtig
FROM wr_mgr g
LEFT JOIN (
  SELECT hp.manager_id,
         COUNT(*) AS tipps,
         SUM(hp.result = 'won') AS richtig,
         SUM(hp.result IN ('won', 'lost')) AS ausgewertet,
         SUM(COALESCE(hp.stake, 0)) AS einsatz,
         SUM(CASE WHEN hp.result = 'won' THEN COALESCE(hp.stake, 0) * hp.odds ELSE 0 END) AS gewinn
  FROM h2h_prediction hp
  JOIN h2h_match hm ON hm.id = hp.match_id
  JOIN wr_md md ON md.id = hm.matchday_id
  GROUP BY hp.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY richtig DESC;


-- ── 10. Datenkrake: Einträge auf /daten/ratings (aktuell gültige Einträge, Spieltage 2026, alle Ligen) ──

SELECT g.manager_name,
       COALESCE(x.eintraege, 0) AS eintraege, COALESCE(x.einsatz, 0) AS einsatz, COALESCE(x.note, 0) AS note,
       COALESCE(x.statistik, 0) AS statistik,
       ROUND(AVG(COALESCE(x.eintraege, 0)) OVER (), 1) AS schnitt,
       RANK() OVER (ORDER BY COALESCE(x.eintraege, 0) DESC) AS platz
FROM wr_mgr g
LEFT JOIN (
  SELECT mc.manager_id, COUNT(*) AS eintraege,
         SUM(mc.contribution_type = 'participation') AS einsatz,
         SUM(mc.contribution_type = 'note') AS note,
         SUM(mc.contribution_type = 'stats') AS statistik
  FROM usr_ud16_151_1.maintainer_contribution mc
  JOIN usr_ud16_151_1.player_rating pr ON pr.id = mc.player_rating_id
  JOIN usr_ud16_151_1.matchday m ON m.id = pr.matchday_id
  WHERE m.kickoff_date >= @von AND m.kickoff_date < @bis
  GROUP BY mc.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY eintraege DESC;


-- ── 11. Die Klebrigsten: Packs geöffnet, Karten gezogen, Holos (2026) ───────────────────────────────────

SELECT g.manager_name,
       COALESCE(x.packs, 0) AS packs_geoeffnet, COALESCE(y.karten, 0) AS karten, COALESCE(y.holos, 0) AS holos,
       COALESCE(y.verschiedene, 0) AS verschiedene_sticker,
       RANK() OVER (ORDER BY COALESCE(x.packs, 0) DESC) AS platz_packs
FROM wr_mgr g
LEFT JOIN (
  SELECT manager_id, COUNT(*) AS packs
  FROM usr_ud16_151_1.sticker_pack
  WHERE opened_at >= @von AND opened_at < @bis
  GROUP BY manager_id
) x ON x.manager_id = g.manager_id
LEFT JOIN (
  SELECT manager_id, COUNT(*) AS karten, SUM(holo IS NOT NULL) AS holos, COUNT(DISTINCT sticker_id) AS verschiedene
  FROM usr_ud16_151_1.sticker_pull
  WHERE created_at >= @von AND created_at < @bis
  GROUP BY manager_id
) y ON y.manager_id = g.manager_id
ORDER BY packs_geoeffnet DESC;


-- ── 12. Spielhalle: Drehs, Einsatz, Gewinn, größter Gewinn (2026) ───────────────────────────────────────

SELECT g.manager_name,
       COALESCE(x.drehs, 0) AS drehs, COALESCE(x.einsatz, 0) AS einsatz, COALESCE(x.gewinn, 0) AS gewinn,
       COALESCE(x.gewinn, 0) - COALESCE(x.einsatz, 0) AS saldo, COALESCE(x.groesster, 0) AS groesster_gewinn,
       RANK() OVER (ORDER BY COALESCE(x.drehs, 0) DESC) AS platz_drehs
FROM wr_mgr g
LEFT JOIN (
  SELECT manager_id, COUNT(*) AS drehs, SUM(stake) AS einsatz, SUM(payout) AS gewinn, MAX(payout) AS groesster
  FROM usr_ud16_151_1.slot_spin
  WHERE created_at >= @von AND created_at < @bis
  GROUP BY manager_id
) x ON x.manager_id = g.manager_id
ORDER BY drehs DESC;


-- ── 13. Online: Stunden in der App, Tage mit Besuch, Lieblings-Uhrzeit (2026) ───────────────────────────

SELECT g.manager_name,
       ROUND(COALESCE(x.sekunden, 0) / 3600, 1) AS stunden, COALESCE(x.tage, 0) AS tage_online,
       COALESCE(x.mobil_pct, 0) AS mobil_pct, h.stunde AS lieblings_uhrzeit,
       ROUND(AVG(COALESCE(x.sekunden, 0) / 3600) OVER (), 1) AS schnitt_stunden,
       RANK() OVER (ORDER BY COALESCE(x.sekunden, 0) DESC) AS platz
FROM wr_mgr g
LEFT JOIN (
  SELECT manager_id,
         SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)) AS sekunden,
         COUNT(DISTINCT DATE(started_at)) AS tage,
         ROUND(100 * SUM(CASE WHEN device_type IN ('mobile', 'tablet') THEN TIMESTAMPDIFF(SECOND, started_at, ended_at) ELSE 0 END)
               / NULLIF(SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)), 0)) AS mobil_pct
  FROM usr_ud16_151_1.manager_session
  WHERE started_at >= @von AND started_at < @bis
  GROUP BY manager_id
) x ON x.manager_id = g.manager_id
LEFT JOIN (
  SELECT manager_id, stunde
  FROM (
    SELECT manager_id, HOUR(started_at) AS stunde,
           ROW_NUMBER() OVER (PARTITION BY manager_id ORDER BY SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)) DESC) AS r
    FROM usr_ud16_151_1.manager_session
    WHERE started_at >= @von AND started_at < @bis
    GROUP BY manager_id, HOUR(started_at)
  ) s WHERE r = 1
) h ON h.manager_id = g.manager_id
ORDER BY stunden DESC;


-- ── 14. Achievements 2026 ───────────────────────────────────────────────────────────────────────────────

SELECT g.manager_name, COALESCE(x.anzahl, 0) AS achievements, x.namen,
       RANK() OVER (ORDER BY COALESCE(x.anzahl, 0) DESC) AS platz
FROM wr_mgr g
LEFT JOIN (
  SELECT ma.manager_id, COUNT(*) AS anzahl, GROUP_CONCAT(a.name ORDER BY ma.earned_at SEPARATOR ', ') AS namen
  FROM usr_ud16_151_1.manager_achievement ma
  JOIN usr_ud16_151_1.achievement a ON a.id = ma.achievement_id
  WHERE ma.earned_at >= @von AND ma.earned_at < @bis
  GROUP BY ma.manager_id
) x ON x.manager_id = g.manager_id
ORDER BY achievements DESC;


-- ── 15. Bieterduelle: wer wen wie oft überboten hat (Transferphasen mit Ende 2026) ───────────────────────
-- überboten = sein Gebot hat gewonnen (success), das des anderen verloren (lost) und war nicht höher —
-- wer nur wegen Positionslimit oder Budget verlor, zählt nicht. Je Paar eine Zeile, häufigste zuerst.

SELECT mw.manager_name AS hat_ueberboten, ml.manager_name AS wurde_ueberboten, COUNT(*) AS anzahl,
       GROUP_CONCAT(p.displayname ORDER BY w.offer_value DESC SEPARATOR ', ') AS spieler
FROM offer w
JOIN team tw ON tw.id = w.team_id
JOIN offer l ON l.transferwindow_id = w.transferwindow_id AND l.player_id = w.player_id
            AND l.status = 'lost' AND l.offer_value <= w.offer_value
JOIN team tl ON tl.id = l.team_id
JOIN usr_ud16_151_1.transferwindow twd ON twd.id = w.transferwindow_id
JOIN usr_ud16_151_1.manager mw ON mw.id = tw.manager_id
JOIN usr_ud16_151_1.manager ml ON ml.id = tl.manager_id
JOIN usr_ud16_151_1.player p ON p.id = w.player_id
WHERE w.status = 'success' AND twd.end_date >= @von AND twd.end_date < @bis AND twd.end_date < NOW()
  AND tw.manager_id <> tl.manager_id
GROUP BY mw.manager_name, ml.manager_name
ORDER BY anzahl DESC, hat_ueberboten;


-- Nicht hier, weil die Rechnung nur im PHP-Code steht (kommen direkt in die API, wenn gewünscht):
--   • Strafen in € (Kegelkasse) — assignFines() je Spieltag
--   • H2H-Bilanz (Siege/Unentschieden/Niederlagen, Tore) — H2HTrait::h2hGoals()
