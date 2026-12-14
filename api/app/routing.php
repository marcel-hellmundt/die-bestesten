<?php

class Route
{
    public function __construct(
        private string $name,
        private string $class,
        public readonly array $docs = []
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }
    public function getClass(): string
    {
        return $this->class;
    }
}

class Routing
{
    private array $routes;

    public function __construct()
    {
        $this->routes = [
            new Route('auth', 'Auth', [
                'title' => 'Auth',
                'description' => 'Authentifizierung — gibt einen JWT zurück (7 Tage gültig)',
                'endpoints' => [
                    [
                        'method' => 'POST',
                        'path' => '/auth',
                        'description' => 'Login mit manager_name und password — auf einer Umgebung mit ADMIN_ONLY=true (.env, z.B. development) 403 {admin_only:true} für Manager ohne Admin-Rolle; dort liefert auch jeder authentifizierte Request 403 mit admin_only; Request-Limit: ab 10 Fehlversuchen je Name/E-Mail oder 30 je IP in 15 Minuten 429 (Tabelle auth_attempt, ohne Migration kein Limit)',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/auth/password-reset-request',
                        'description' => 'Passwort-Reset anfordern — Body: { email } — sendet Mail mit Reset-Link (1h gültig); gibt immer status:true zurück (kein E-Mail-Leak) — auch beim Request-Limit (3 je E-Mail oder 10 je IP pro Stunde), dann geht still keine Mail raus',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/auth/password-reset',
                        'description' => 'Passwort zurücksetzen — Body: { token, new_password } — Token aus Reset- oder Einladungslink; gibt {status,token,leagues,league_id} zurück (automatischer Login mit neuem JWT); 400 wenn ungültig/abgelaufen',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/auth/switch-league',
                        'description' => 'Liga wechseln — Body: { league_id }; gibt neues JWT mit geänderter league_id zurück; 403 wenn kein Zugang zur angeforderten Liga oder der Account nicht aktiv ist — Auth',
                        'body' => ['league_id' => 'UUID der Ziel-Liga'],
                    ],
                ],
            ]),

            new Route('league', 'League', [
                'title' => 'League',
                'description' => 'Fantasy-Ligen — jede Liga hat eine eigene Datenbank',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/league',
                        'description' => 'Alle Ligen, alphabetisch sortiert — enthält manager_count (global) und team_count (Teams der aktiven Saison aus der jeweiligen Liga-DB; 0 ohne aktive Saison)',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/league/mine',
                        'description' => 'Aktuelle Liga {id,slug,name,db_name,division_id,fine_ruleset} — bei vorhandenem JWT die Liga aus auth_league_id, sonst Fallback auf die per DB_NAME_LEAGUE konfigurierte Deployment-Liga; 404 wenn nicht gefunden',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/league/:id',
                        'description' => 'Eine Liga per ID — teams[] enthält je Team zusätzlich squad_count und squad_value (aktiver Kader + Marktwertsumme)',
                        'path_params' => [':id' => 'UUID der Liga'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/league/:id',
                        'description' => 'Spielerpool-Division setzen ({division_id: UUID|null}) oder Sichtbarkeit setzen ({visibility: "public"|"private"}) oder Strafen-Regelsatz setzen ({fine_ruleset: "classic"|"none"}) oder Powerranking an/aus schalten ({powerranking_enabled: bool}) oder Direktangebote ("Hinterzimmerdeals", siehe /player_offer) an/aus schalten ({deal_system_enabled: bool}, default false — deaktiviert: kein Anlegen/Annehmen/Ablehnen/Gegenangebot mehr möglich (403), bereits offene Angebote laufen unbeantwortbar bis zu ihrem Ablauf weiter, Frontend zeigt sie ausgegraut) oder "Die Klebrigsten" (Sticker-Album, siehe /sticker) an/aus schalten ({sticker_enabled: bool}, default false — Meilenstein-/Spieltagsbester-Packs nur aus Ligen mit aktivem Feature, Album nur für Manager in mind. einer solchen Liga); mehrere Felder in einem PATCH möglich — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                        'body' => ['division_id' => 'CHAR(36) UUID oder null (kein Filter)', 'visibility' => '"public" oder "private"', 'fine_ruleset' => '"classic" (Kegelstrafen) oder "none" (keine Strafen)', 'powerranking_enabled' => 'bool', 'deal_system_enabled' => 'bool', 'sticker_enabled' => 'bool'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/join',
                        'description' => 'Liga-Beitrittsanfrage stellen (status=requested); benachrichtigt alle Admins; 403 wenn Liga visibility=private — Auth',
                        'path_params' => [':id' => 'UUID der Liga'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/accept',
                        'description' => 'Einladung annehmen (status invited→active); benachrichtigt alle Admins per E-Mail — Auth; 409 wenn keine ausstehende Einladung',
                        'path_params' => [':id' => 'UUID der Liga'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/decline',
                        'description' => 'Einladung ablehnen (status invited→denied) — Auth; 409 wenn keine ausstehende Einladung',
                        'path_params' => [':id' => 'UUID der Liga'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/invite',
                        'description' => 'Manager einladen (status=invited); benachrichtigt den Manager — Body: {manager_id} — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                        'body' => ['manager_id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/approve',
                        'description' => 'Beitrittsanfrage genehmigen (status requested→active); benachrichtigt Manager — Body: {manager_id} — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                        'body' => ['manager_id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/deny',
                        'description' => 'Mitgliedschaft ablehnen (status→denied) — Body: {manager_id} — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                        'body' => ['manager_id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/league/:id/draft_pool',
                        'description' => 'Spieler der Liga-Division ohne aktives Team in der angegebenen Saison (Pool für die Draft-Zuweisung); Spieler enthalten kicker_id (int, für Abgleich mit externen Draft-Exporten) — ?season_id erforderlich — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/:id/draft_assign',
                        'description' => 'Weist mehreren Teams auf einmal Spieler zu (player_in_team + transaction, Preis = exakter Marktwert von player_in_season); prüft Positionslimits (GK≤2/DEF≤6/MID≤6/FWD≤4) und Doppelvergabe und überspringt Verstöße mit Grund statt abzubrechen (skipped[{team_id,player_id,reason}]); 422 wenn Spieltag 1 der Division/Saison noch nicht angelegt ist — Body: {season_id, assignments:[{team_id, player_ids:[...]}]} — Admin',
                        'path_params' => [':id' => 'UUID der Liga'],
                        'body' => ['season_id' => 'UUID der Saison', 'assignments' => '[{team_id: UUID, player_ids: [UUID, ...]}]'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/league/conclude_season',
                        'description' => 'Saisonauszeichnungen vergeben (Meister, Goldene Bürste, Hölzerne Bank); idempotent — Body: { league_id, season_id } — Admin',
                        'body' => ['league_id' => 'UUID', 'season_id' => 'UUID'],
                    ],
                ],
            ]),

            new Route('all_time_standings', 'AllTimeStandings', [
                'title' => 'All-Time Standings',
                'description' => 'Total points per manager across all seasons — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/all_time_standings',
                        'description' => 'Returns { standings: [{id, manager_name, alias, total_points, seasons_played, matchdays_played, points_per_matchday}], top_matchdays: [{points, matchday_id, matchday_number, team_name, season_id, manager_name}] } — seasons_played = Anzahl Saisons mit eigenem Team (COUNT DISTINCT team.season_id); matchdays_played = Anzahl gewerteter Spieltage (team_rating, invalid=0) über alle Saisons; points_per_matchday = total_points / matchdays_played, gerundet auf 2 Nachkommastellen (0 ohne gewertete Spieltage)',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/all_time_standings/by_season',
                        'description' => 'Rang jedes Managers in der ewigen Tabelle nach jeder Saison (kumulierte Punkte über alle Saisons bis einschließlich dieser, Standard-Wettkampf-Rang unter allen Managern) — [{season_id, entries:[{manager_id,manager_name,rank,cumulative_points}]}] chronologisch, entries nur für Teilnehmer der jeweiligen Saison; Saisons, in denen die aktuelle Liga gar nicht gespielt hat (keine eigenen Teams), tauchen nicht als (leere) Spalte auf — fürs Ruhmeshalle-Bewegungs-Grid',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/all_time_standings/by_position',
                        'description' => 'Für jeden Tabellenplatz 1..12 das beste + schlechteste jemals dort erzielte Saisonergebnis — [{position, best:{team_id,team_name,color,color_secondary,points,season_id,season_label}|null, worst:{...}|null, average_points:float|null}] — [] falls die aktuelle Saison dieser Liga nicht exakt 12 Teams hat (Feature ist auf die feste 12er-Liga zugeschnitten) oder keine aktive Saison existiert; sonst zählen für best/worst/average_points nur (historische) Saisons mit exakt 12 teilnehmenden Teams, die aktuelle (laufende) Saison selbst ist davon ausgeschlossen (unfertiger Punktestand würde den schlechtesten Platz zu Saisonbeginn systematisch belegen); Platz per Standard-Wettkampf-Rang (punktgleiche Teams teilen sich denselben Platz) innerhalb jeder qualifizierenden Saison; average_points = Mittelwert aller (nicht nur best/worst) Punktzahlen an diesem Platz über alle qualifizierenden Saisons, gerundet auf 1 Nachkommastelle; best/worst/average_points null, falls kein Team je diesen Platz belegt hat — fürs Ruhmeshalle-"Bestes/Schlechtestes Ergebnis je Platz"-Grid',
                    ],
                ],
            ]),

            new Route('session', 'Session', [
                'title' => 'Session',
                'description' => 'Näherungsweise Sitzungsdauer-Erfassung per Heartbeat (jeder authentifizierte Request verlängert/eröffnet eine manager_session; ab 10 min ohne Interaktion — idle im Header X-Client-Info — endet die Session rückwirkend 1 min nach der letzten Interaktion und wird nicht mehr verlängert) — Admin-Report',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/session',
                        'description' => 'Nutzungsdauer je Manager, gebucketed nach Zeitraum (Heatmap-Rohdaten) — {range, managers[{manager_id,manager_name,alias,buckets:{key:Sekunden},mobile_seconds:{key:Sekunden},desktop_seconds:{key:Sekunden}}], online_managers:[{manager_id,idle_seconds}]} sortiert nach Gesamtnutzung DESC; managers[].streak = laufende Online-Serie (Tage in Folge mit Tages-Pack wie in der Topbar; wer heute noch nicht online war, zählt bis gestern; 0 ohne Serie), managers[].streak_today = heute schon online (false = Serie lässt sich heute noch verlängern); online_managers = gerade online (letzter Session-Heartbeat manager_session.ended_at vor < 3 Minuten, unabhängig von range), idle_seconds = Sekunden seit diesem Heartbeat; buckets-Schlüssel je range: day="YYYY-MM-DDTHH:00:00" (Stunde), month="YYYY-MM-DD" (Tag), year="YYYY-MM-DD" (Montag der Woche), all="YYYY-MM-DD" (1. des Monats); mobile_seconds/desktop_seconds = dieselben Buckets, aber je nur eine Gerätekategorie (device_type mobile/tablet bzw. desktop/unbekannt), unabhängig voneinander dedupliziert; Mobile-Anteil für Färbung = mobile_seconds/(mobile_seconds+desktop_seconds), nicht gegen buckets (kann bei gleichzeitiger Mehrgeräte-Nutzung > buckets-Wert liegen) — Admin; ?profile=hour|weekday (nur mit range month|year|all, sonst month) = Profil statt Verlauf: derselbe Zeitraum nach Tageszeit (Bucket-Schlüssel "00".."23") bzw. Wochentag ("1" = Montag .. "7") aufsummiert, hineinragende Sessions zählen erst ab Fensterbeginn; Antwort dann zusätzlich profile + since (YYYY-MM-DD: Fensterbeginn, bei all Tag der frühesten Session — Frontend rechnet daraus "Ø pro Tag")',
                        'query_params' => ['range' => '"today" (heute seit 0 Uhr, stündlich) | "day" (letzte 24h, stündlich, default) | "month" (letzte 30 Tage, täglich) | "weeks" (letzte 12 Wochen ab Montag, wöchentlich, Schlüssel = Montag) | "months" (letzte 12 Monate, monatlich, Schlüssel = 1. des Monats) | "year" (letzte 52 Wochen, wöchentlich) | "all" (seit der allerersten Session, monatlich) | "custom" (eigener Zeitraum from–to, täglich wie month; Sessions auf beide Grenzen gekappt; Antwort zusätzlich from/to)', 'from' => 'YYYY-MM-DD — nur mit range=custom, Pflicht, eingeschlossen', 'to' => 'YYYY-MM-DD — nur mit range=custom, Pflicht, eingeschlossen; from ≤ to (sonst 400), höchstens 366 Tage (sonst 422)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/session/devices',
                        'description' => 'Geräte je Manager im Zeitraum ("Geräte & Erscheinung" auf /verwaltung/nutzung) — {range, managers:[{manager_id,manager_name,devices:[{device_type,os,browser,os_version,device_model,screen,theme_pref,theme,system_theme,standalone,sessions,seconds,last_seen}]}]}; Gerät = gleiche Kombination aus device_type/os/browser/device_model/screen (keine echte Geräte-ID); nur Sessions mit Geräte-Infos (theme_pref gesetzt, also ab dem Release der Erfassung) — ältere Sessions ohne screen würden dasselbe Gerät sonst doppelt zeigen; theme_pref (Wahl light|dark|system), theme (angezeigt), system_theme (Systemeinstellung des Geräts), standalone (als App installiert), os_version, device_model (nur Android per Client Hints), screen ("kurz×lang@Pixeldichte") stammen aus der jüngsten Session des Geräts, die sie gesetzt hat (Header X-Client-Info, siehe Guard) — null ohne Daten/vor der Migration; seconds = Summe der Session-Dauern; Geräte nach seconds, Manager nach Gesamtzeit sortiert — Admin',
                        'query_params' => ['range' => '"today" | "day" | "month" (default) | "weeks" | "months" | "year" | "all" | "custom" (mit from/to: Sessions, die den Zeitraum berühren) — gleiche Fenster wie GET /session', 'from' => 'YYYY-MM-DD — nur mit range=custom', 'to' => 'YYYY-MM-DD — nur mit range=custom'],
                    ],
                ],
            ]),

            new Route('country', 'Country', [
                'title' => 'Country',
                'description' => 'ISO Alpha-2 Ländercodes',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/country',
                        'description' => 'Alle Länder, sortiert nach rank (NULL ans Ende), dann alphabetisch; enthält rank (INT?, rein fürs Sortieren von Country-Cards im Frontend, keine sonstige fachliche Bedeutung)',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/country/:id',
                        'description' => 'Ein Land per ISO Alpha-2 Code',
                        'path_params' => [':id' => 'ISO Alpha-2 Code, z.B. DE'],
                    ],
                ],
            ]),

            new Route('lukaten', 'Lukaten', [
                'title' => 'Lukaten',
                'description' => 'Lukaten-Konto (Konzept docs/lukaten-economy-concept.md): Lukaten sind das eine Zahlungsmittel der App — ein Konto je Manager, unabhängig von Liga und Saison. Kontostand = Kontobuch (lukaten_transaction: Startbonus, Einträge, Euro-Käufe, Pack-Käufe, Spielhalle) + Tipps (live aus h2h_prediction aller Ligen, in denen der Manager aktives Mitglied ist: −Einsätze + Einsatz×Quote der gewonnenen) − alte Shop-Käufe (sticker_shop_purchase der Liga-DBs), gezählt ab der Saison der Umstellung. Regeln und Preise in LukatenAccountTrait::lukatenAccountConfig(), Referenz 1 Eintrag = 1 Lukate ≈ 1 Cent: 1 Lukate je Eintrag (gebucht beim Spieltagsabschluss, siehe PATCH /matchday/:id), Startbonus 100 je Manager und Saison (einer, egal in wie vielen Ligen), Pack-Preise 100/200/500/300, Lukaten-Bündel gegen Euro, Gewinn-Obergrenze beim Tippen (vorerst aus).',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/lukaten',
                        'description' => 'Eigener Kontostand → {ready (Kontobuch vorhanden), balance (sonst null)}. Der Abruf bringt das Kontobuch auf den Stand (wie jeder Kontoabruf): Startbonus je Manager und Saison (Schlüssel season:{season_id}) — einer, egal in wie vielen Ligen er spielt, nur für Manager mit aktiver Liga. Wer in einer Liga spielt, hat beim Start so viele Lukaten wie vorher; bei mehreren Ligen gehen die Tipps und Käufe aller Ligen von dem einen Startbonus ab (kann ins Minus führen) — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/lukaten/account',
                        'description' => 'Das Konto im Einzelnen (Seite /lukaten) → {ready, balance, totals:{start,entries,eur,packs,stakes,payouts,slot} (Ausgaben negativ; slot = Spielhalle, Gewinne − Einsätze), pending_entries:{count,by_type:{participation,note,stats}} (eigene Einträge auf noch nicht abgeschlossenen Spieltagen — noch nicht gebucht), transactions:[{source (season_bonus|entries|eur|eur_cancel|pack|slot|wheel),amount,created_at,season_start,matchday_number,pack_name,club_name,spins}] (neueste 50 Buchungen des Kontobuchs; die Drehs der Spielhalle je Tag zu einer Zeile zusammengefasst — source slot, spins = Anzahl Drehs, amount = Summe, created_at = letzter Dreh des Tags; Tipps stehen nicht darin, nur in totals), rules:{season_bonus,max_payout,packs:[{kind,name,size,price}],eur_bundles:[{key,amount_cents,lukaten}]}, eur:{available,paypal_me,pending:[{id,offer_key,amount_cents,code,created_at,paypal_url}]} (eigene unbezahlte Lukaten-Käufe)}; ohne Kontobuch nur {ready:false, balance:null} — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/lukaten/overview',
                        'description' => 'Alle Konten (aktive Manager mit Liga) → {ready, accounts:[{manager_id,manager_name,balance,start,entries,wheel,eur,packs,bets,slot}] (wheel = Glücksrad "Dreh den Nils": was es zu den Einträgen dazu- bzw. abgezogen hat, getrennt von entries) (nach Kontostand absteigend; bets = Tippgewinne − Einsätze, slot = Spielhalle: Gewinne − Einsätze), totals:{in_circulation,start,entries,wheel,eur,packs,bets,slot,stakes,payouts,slot_stakes,slot_payouts}} (slot_stakes/slot_payouts = alle Einsätze und ausgezahlten Gewinne der Spielhalle aus slot_spin — das Kontobuch kennt je Dreh nur netto) — stakes/payouts = alle Einsätze (auch offene) und alle ausgezahlten Tippgewinne dieser Konten: die Bank als Gegenseite der Tipps hat stakes eingenommen und payouts ausgezahlt, der Shop −packs eingenommen, die Spielhalle −slot; in_circulation + Bank + Shop + Spielhalle = alles je Entstandene (start + entries + wheel + eur). Bringt dabei jedes Konto auf den Stand; Grundlage, um Preise und die Gewinn-Obergrenze festzulegen; dazu price_level:{level,factor,day,avg_circulation,set_at (Zeitpunkt der Festlegung),stored,avg_now,forecast,days,down_margin,levels:[{from,to,factor}],packs:[{key,kind,name,size,base,prices:[je Stufe]}]} — Preisstufe der Lukaten-Packs (`getLukatenPriceLevel()`): Grundpreis × Faktor nach den Lukaten im Umlauf (alle Kontostände zusammen), Stufen in `lukatenAccountConfig()` → price_levels (bis 4.000 ×1, ab 4.000 ×1,25, ab 8.000 ×1,5, ab 12.000 ×2); träge: neue Stufe täglich beim ersten Abruf des Tags und nach jedem Spieltagsabschluss (PATCH /matchday/:id completed=true, nach dem Gutschreiben der Einträge — dann kommen die meisten Lukaten dazu), maßgeblich das Mittel der letzten 7 Tagesstände bis zur Festlegung einschließlich (Tagesstände wie GET /lukaten/history), höchstens eine Stufe pro Tag, zurück erst 10 % unter der Schwelle; gespeichert in lukaten_price_level (je Tag) (ohne Tabelle direkt aus dem Mittel, stored=false); avg_now/forecast = Mittel bis heute und voraussichtliche Stufe ab morgen — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/lukaten/history',
                        'description' => 'Verlauf für /verwaltung/lukaten (Chart "Lukaten im Umlauf") → {ready, since (Stichtag = Start der Saison der Umstellung), days:[YYYY-MM-DD] (jeder Tag vom Stichtag bis heute), managers:[{manager_id,manager_name,balance:[Stand am Tagesende je Tag]}] (aktive Manager mit Liga, nach heutigem Stand absteigend), bank:[je Tag] (Gegenseite der Tipps: Einsätze − ausgezahlte Gewinne), shop:[je Tag] (für Packs ausgegebene Lukaten), arcade:[je Tag] (Spielhalle: Einsätze − ausgezahlte Gewinne)} — aus denselben Quellen wie der Kontostand, nach Tag aufsummiert: Kontobuch am Tag der Buchung (der Startbonus am ersten Tag seiner Saison), Tipp-Einsätze am Tag der Abgabe, Tippgewinne am Tag des Anpfiffs des Spieltags (einen Zeitpunkt der Auswertung gibt es nicht — Näherung), alte Shop-Käufe am Tag des Kaufs; der letzte Tag entspricht GET /lukaten/overview — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/lukaten/buy_eur',
                        'description' => 'Lukaten gegen Euro über denselben PayPal.me-Ablauf wie die Euro-Packs (sticker_eur_purchase, Kauf-Code DK-XXXX): lk-200 1,99 € → 200, lk-300 2,99 € → 320, lk-550 4,99 € → 550, lk-800 6,99 € → 800. Der Kauf ist zunächst nur vorgemerkt: gutgeschrieben wird erst, wenn ein Admin die Zahlung bestätigt (PATCH /sticker/shop/purchases/:id confirm → Buchung eur:{purchase_id}); ein Storno davor bucht nichts. balance in der Antwort ist deshalb der unveränderte Kontostand. Immer nur ein offener Euro-Kauf (zusammen mit den Euro-Packs): der nächste geht erst, wenn der offene bestätigt oder storniert ist; In-App-Benachrichtigung an alle Admins → {status, purchase_id, code, amount_cents, paypal_url, lukaten, balance}; 400 ohne offer_key, 409 ohne Migration/aktive Saison oder bei zu vielen offenen Zahlungen, 422 unbekanntes Angebot — Auth',
                        'body' => ['offer_key' => 'lk-200|lk-300|lk-550|lk-800'],
                    ],
                ],
            ]),

            new Route('slot', 'Slot', [
                'title' => 'Spielhalle (Slot)',
                'description' => 'Einarmiger Bandit auf /spielo (SlotTrait): klassischer 3-Walzen-Automat (Symbol-Schlüssel wie bei Früchte-Automaten, angezeigt als Icons aus img/slot/: seven Stern, bell Kleeblatt, plum Tor, orange Vorlage, lemon Weiße Weste, cherry Geld, blank Geist), eine Gewinnlinie, je Walze 20 Stopps (1× seven, 2× bell, 3× plum, 4× orange, 5× lemon, 2× cherry, 3× blank). Einsatz 1, 2 oder 3 Lukaten vom Lukaten-Konto, gewürfelt wird nur auf dem Server, ein Gewinn wird sofort gutgeschrieben. Gewinn = Faktor × Einsatz: 3× seven 500 (mit 3 Lukaten Jackpot 2000), 3× bell 80, 3× cherry 40 (zwei cherry von links schon 3 — Sondersymbol, das seltenste der vier unteren), 3× plum 20, 3× orange 11, 3× lemon 7, drei beliebige aus plum/orange/lemon 2 (in dieser Reihenfolge auch die Gewinntabelle). Auszahlungsquote 85,2 % (87,3 % beim Höchsteinsatz), Trefferquote 22,7 % — der Automat zieht Lukaten aus dem Umlauf. Regeln in SlotTrait::slotConfig(), nachgerechnet in api/tests/Unit/SlotPaytableTest.php. Je Dreh eine Zeile slot_spin und eine Buchung im Kontobuch (source slot, Schlüssel slot:{spin_id}, Betrag = Gewinn − Einsatz).',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/slot',
                        'description' => 'Der Automat → {ready (Tabelle slot_spin + Kontobuch vorhanden), balance (Stand des Lukaten-Kontos, null ohne), stakes:[1,2,3], reels:[[Symbol je Stopp] × 3], paytable:[{key,match (three|any3|left2),symbols,multiplier}] (erste passende Zeile gewinnt), jackpot:{key,stake,payout}, recent:[{stops,symbols,stake,win_key,payout,created_at}] (eigene letzte 10 Drehs), stats:{spins,staked,won} (eigene Bilanz insgesamt)} — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/slot/spin',
                        'description' => 'Einmal drehen: Kontostand prüfen, je Walze einen Stopp würfeln, Gewinn auswerten, slot_spin + Buchung in einer Transaktion (Named Lock je Manager wie beim Pack-Kauf und Tipp-Einsatz) → {status, stops:[je Walze Index], symbols, win:{key,multiplier,payout,jackpot}|null, payout, balance (Kontostand danach), test}; test=true (nur Admin, sonst 403) = Test-Dreh: gewürfelt und ausgewertet wie echt, aber nichts gespeichert, kein Einsatz abgebucht, kein Gewinn gutgeschrieben (geht auch ohne Migration und ohne Guthaben, balance = unveränderter Kontostand); 400 ohne stake (Ganzzahl), 409 ohne Migration (2026-10-27_slot_spin.sql), ohne aktive Liga oder während gerade eine andere Lukaten-Buchung desselben Managers läuft (Lock nicht binnen 5 s), 422 Einsatz nicht 1–3 oder nicht genug Lukaten — Auth',
                        'body' => ['stake' => '1|2|3 — Einsatz in Lukaten', 'test' => 'bool (optional, nur Admin) — Test-Dreh ohne Buchung'],
                    ],
                ],
            ]),

            new Route('wrapped', 'Wrapped', [
                'title' => 'Wrapped (Jahresrückblick)',
                'description' => 'Persönlicher Jahresrückblick in der Weihnachtszeit auf /wrapped (WrappedTrait): Slides über das Kalenderjahr (Spieltage mit Anpfiff im Jahr — zweite Hälfte der einen, erste Hälfte der nächsten Saison zusammen), je Kategorie Wert, Durchschnitt und Platz unter den Managern der Liga. Nur für eine Liga (wrappedConfig() → league = slug die-bestesten), unabhängig davon, in welche Liga der Manager gerade eingeloggt ist (eigene Verbindung zu deren DB); angeboten aktiven Mitgliedern dieser Liga; Vergleichsgruppe = alle Manager mit mindestens einem gewerteten Spieltag im Jahr dort. Zeitfenster in wrappedConfig(): 14.12.2026 09:00 bis 04.01.2027 (ganzer Tag, deutsche Zeit). Ein großes Banner bewirbt es genau einmal je Konto (wrapped_view.banner_dismissed_at — gesetzt beim Ansehen wie beim Überspringen), ansehen geht im Zeitfenster beliebig oft (view_count). Titel und Texte der Slides stehen in der Webapp (wrapped/wrapped-slides.ts), die API liefert nur Zahlen. Ohne Migration 2026-12-09_wrapped_view.sql merkt sich die API nichts (ready=false, die Webapp merkt sich das Banner dann je Gerät).',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/wrapped/status',
                        'description' => 'Leichtgewichtig, beim App-Start → {ready (Tabelle wrapped_view vorhanden), year, available (jetzt im Zeitfenster), starts_at, ends_at (ISO 8601), banner_seen, view_count, has_data (aktives Mitglied der Liga des Wrapped mit mindestens einem gewerteten Spieltag dort im Jahr; außerhalb des Zeitfensters immer false)} — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/wrapped/managers',
                        'description' => 'Vergleichsgruppe für die Manager-Auswahl im UI-Test → [{manager_id, manager_name}] nach Name — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/wrapped/overview',
                        'description' => 'Übersicht für den UI-Test (/verwaltung/ui-tests?test=wrapped): alle Werte je Kategorie, um die Titel-Gruppen zu prüfen → {year, managers:[{manager_id, manager_name}], stats:{key:{average, min, max, count, above, values:[{manager_id, value, rank, tier}] (nach Wert absteigend)}}} — dieselbe Rechnung wie GET /wrapped (rank, tier); liest nur, unabhängig vom Zeitfenster — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/wrapped',
                        'description' => 'Das eigene Wrapped → {year, league:{id,name}, manager:{id,manager_name}, teams:[{id,team_name,color,season_id}] (Teams der Saisons des Jahres), managers_count (Größe der Vergleichsgruppe), matchdays (eigene gewertete Spieltage im Jahr), top_players:[{player_id, displayname, position, points, matchdays, photo_season_id}] (persönliches Best-of ohne Vergleich: die drei punktbesten Spieler — nur Punkte, die sie aufgestellt für dieses Team geholt haben, matchdays = so oft aufgestellt mit Bewertung, photo_season_id = jüngste Saison mit Foto, position aus der jüngsten Saison des Jahres), best_xi:{formation (z.B. "4-3-3"), points, players:[wie top_players, Tor → Sturm]}|null (beste gültige Aufstellung aus allen im Jahr aufgestellten Spielern, jeder einmal; je Spieler zählt nur sein bester Spieltag für dieses Team, points = dessen Punkte; Vergleich in stats.best_xi — je erlaubter Formation die punktbesten je Position, die Formation mit der höchsten Summe), rivals:{overbid, overbid_by} (Bieterduelle: wen er am häufigsten überboten hat bzw. wer ihn — je {manager_id, manager_name, count, players} oder null; überboten = sein Gebot gewann in einer Transferphase mit Ende im Jahr, das des anderen auf denselben Spieler verlor und war nicht höher), stats:{key:{value,average,rank (Wettkampf-Rang, 1 = höchster Wert),count,min,max,above (so viele auf oder über dem Durchschnitt),tier (Gruppe für den Titel: 1 = höchste … 4 = niedrigste Werte — Liga am Durchschnitt geteilt, jede Seite in der Mitte ihres Wertebereichs (Durchschnitt … max bzw. min … Durchschnitt) — nach Werten, nicht nach Plätzen, ein Ausreißer kann also allein in der äußeren Gruppe stehen; genau auf der Grenze = die höhere Gruppe)}}} — Kategorien bisher: points, best_matchday / worst_matchday (Punkte des besten bzw. schlechtesten gewerteten Spieltags, invalid=0; zusätzlich matchday:{number, season_id, season ("2025/26")} — welcher Spieltag, bei Gleichstand der jüngere), matchday_wins / matchday_last (wie oft Erster bzw. Letzter am Spieltag unter den gewerteten Teams, Gleichstand zählt für alle), goals, assists, clean_sheets, sds, red_cards, yellow_red_cards (Summen aus team_rating), sending_offs (Platzverweise = red_cards + yellow_red_cards), bench_points (Punkte auf der Bank: positive player_rating.points von Kaderspielern, die an dem Spieltag nicht aufgestellt waren), bench_goals (Banktore: Tore von Kaderspielern, die an dem Spieltag nicht aufgestellt waren — team_lineup nominated=0 × player_rating.goals), purchases (gekaufte Spieler: Buchungen "Spielerkauf…" mit Datum im Jahr — Gebot, Sofortkauf, Direktangebot, ohne Zulosung und Tausch; dazu market:{sales, spent, earned, top_buy:{displayname,price}|null} = Verkäufe, Summen in Euro und der teuerste Kauf), bets (Trefferquote im Bestico in % = richtige der ausgewerteten Tipps auf H2H-Matches der Spieltage des Jahres, 1 Nachkommastelle — verglichen nur unter Managern mit mind. 5 ausgewerteten Tipps (wrappedConfig() bets_min); mit 1–4 die eigene Quote ohne Vergleich (rank 0, count 0, tier 0 — Slide ohne Vergleichssatz/Skala, eigener Titel), ohne Tipp fehlt die Kategorie in stats und die Slide entfällt; dazu betting:{tips, correct, evaluated, stakes, payouts} = Tipps, davon richtig, ausgewertet, Einsätze und Gewinne (Einsatz × Quote) in Lukaten), trade_rejections (Körbe: eigene, im Jahr verschickte Angebote in der Sticker-Tauschbörse, die der Empfänger abgelehnt hat — verglichen unter Managern mit mind. einem Angebot, ohne Angebot fehlt die Kategorie und die Slide entfällt; dazu trading:{offers, declined, top_decliners:[{manager_id, manager_name, count}]} = verschickte Angebote und wer am häufigsten abgelehnt hat, mehrere bei Gleichstand), entries (Einträge auf /daten/ratings an Spieltagen mit Anpfiff im Jahr, alle Divisionen — aus maintainer_contribution, es zählt, was jetzt gilt; dazu entries:{participation, note, stats} = nach Art); schreibt nichts; 403 {available:false} außerhalb des Zeitfensters (Admins jederzeit), 404 ohne gewerteten Spieltag im Jahr — Auth',
                        'query_params' => ['manager_id' => 'UUID (optional, nur Admin) — Vorschau des Wrapped eines anderen Managers'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/wrapped/banner',
                        'description' => 'Banner gesehen — beim Ansehen wie beim Überspringen, danach erscheint es auf keinem Gerät mehr → {status, stored} (stored=false ohne Migration) — Auth',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/wrapped/viewed',
                        'description' => 'Wrapped einmal angesehen: view_count +1, first_viewed_at/last_viewed_at → {status, stored} — Auth',
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/wrapped/banner',
                        'description' => 'Eigene Banner-Markierung zurücksetzen (UI-Test auf /verwaltung/ui-tests) → {status, stored} — Admin',
                    ],
                ],
            ]),

            new Route('season', 'Season', [
                'title' => 'Season',
                'description' => 'Saisons — die aktive Saison hat das höchste start_date',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/season',
                        'description' => 'Alle Saisons, neueste zuerst',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/season/active',
                        'description' => 'Die aktuell aktive Saison',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/season/:id',
                        'description' => 'Eine Saison per ID',
                        'path_params' => [':id' => 'UUID der Saison'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/season',
                        'description' => 'Neue Saison anlegen — {start_date} → {id}; 500 bei doppeltem start_date (UNIQUE) — Admin',
                        'body' => ['start_date' => 'YYYY-MM-DD (erforderlich)'],
                    ],
                ],
            ]),

            new Route('matchday', 'Matchday', [
                'title' => 'Matchday',
                'description' => 'Spieltage — divisionsspezifisch; jede Liga pflegt eigene Spieltage',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/matchday',
                        'description' => 'Alle Spieltage, optional gefiltert nach Saison; mit season_id: filtert nach Division (division_id-Param oder Division der aktiven Liga als Default), enthält has_ratings (bool) — Auth',
                        'query_params' => [
                            'season_id' => 'UUID der Saison (optional)',
                            'division_id' => 'UUID der Division (optional) — überschreibt die Division der aktiven Liga, z.B. für Admins, die Spieltage anderer Ligen verwalten',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/matchday/:id',
                        'description' => 'Ein Spieltag per ID — Auth',
                        'path_params' => [':id' => 'UUID des Spieltags'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/matchday',
                        'description' => 'Neuen Spieltag anlegen — Body: { season_id, number, start_date, kickoff_date, division_id? }; division_id optional, Default = Division der aktiven Liga; 409 bei Duplikat, 422 wenn keine Division konfiguriert oder division_id ungültig — Admin',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/matchday/:id',
                        'description' => 'Entweder completed-Status setzen — Body: { completed: bool }; bei completed=true: team_rating + Transaktionen für alle Teams erstellen, Lukaten für die Einträge dieses Spieltags gutschreiben (1 je Eintrag in maintainer_contribution — es zählt, was beim Abschluss gilt: Einsatz und Note gehören dem, der den gültigen Wert eingetragen hat, einen Statistik-Eintrag hat jeder, von dem eine gültige Angabe stammt, siehe PATCH /player_rating/:id; eine Buchung entries:{matchday_id} je Manager mit Systemnachricht, nur Spieltage mit Anpfiff ab entries_since, siehe /lukaten), maintainer_contribution vom Typ "create" für Spieler ohne gesetzte participation (also nicht eingesetzte Kaderspieler) wieder löschen — /player_rating/init vergibt "create" zunächst für den kompletten gültigen Kader, da die echte Aufstellung zu diesem Zeitpunkt noch unbekannt ist, siehe maintainer_contribution in CLAUDE.md —, h2h_prediction.result der H2H-Matches dieses Spieltags auswerten (won/lost je nach tatsächlichem Ergebnis), Achievements auswerten, Notifications senden, je Manager die Spieltags-Zusammenfassung festhalten (matchday_summary, Einblendung in der Webapp — siehe /matchday_summary), Zusammenfassungs-E-Mail an alle Admins mit hinterlegter E-Mail-Adresse senden — Admin. Oder Stammdaten bearbeiten — Body: beliebige Kombination aus number, start_date, kickoff_date; 404 wenn nicht gefunden, 409 wenn Spieltag bereits completed oder Nummer bereits vergeben, 422 wenn kickoff_date vor start_date liegt — Admin',
                        'path_params' => [':id' => 'UUID des Spieltags'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/matchday/:id',
                        'description' => 'Spieltag löschen — 404 wenn nicht gefunden, 409 wenn bereits completed oder bereits in der Liga verwendet (Aufstellungen, Ratings, Transaktionen, H2H) oder noch von Bewertungen/Transferfenstern referenziert — Admin',
                        'path_params' => [':id' => 'UUID des Spieltags'],
                    ],
                ],
            ]),

            new Route('club', 'Club', [
                'title' => 'Club',
                'description' => 'Fußballvereine',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/club',
                        'description' => 'Alle Clubs, optional gefiltert nach Land — enthält aktuelles Stadion als stadium-Objekt (oder null) sowie primary_color/secondary_color (Hex #rrggbb oder null)',
                        'query_params' => ['country_id' => 'ISO Alpha-2 Code (optional)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/club/:id',
                        'description' => 'Ein Club per ID — enthält aktuelles Stadion als stadium-Objekt (oder null)',
                        'path_params' => [':id' => 'UUID des Clubs'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/club',
                        'description' => 'Neuen Club anlegen — {country_id, name, short_name?} → {id}; 409 bei Namensduplikat — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/club/:id/logo',
                        'description' => 'Vereinswappen hochladen (multipart/form-data, Feld "image", PNG) — setzt club.logo_uploaded — Maintainer+',
                        'path_params' => [':id' => 'UUID des Clubs'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/club/:id',
                        'description' => 'Vereinsfarben setzen — {primary_color?, secondary_color?} (mind. eines; Hex #rrggbb, null/"" löscht die Farbe); 400 ohne Felder, 404 wenn Club nicht gefunden, 422 bei ungültigem Farbwert — Maintainer+',
                        'path_params' => [':id' => 'UUID des Clubs'],
                        'body' => ['primary_color' => 'Hex #rrggbb oder null', 'secondary_color' => 'Hex #rrggbb oder null'],
                    ],
                ],
            ]),

            new Route('stadium', 'Stadium', [
                'title' => 'Stadium',
                'description' => 'Stadien — werden per club_stadium mit einem Club verknüpft',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/stadium',
                        'description' => 'Alle Stadien inkl. lat/lng, capacity, other_visitors ([{id,manager_name}] anderer Manager, die das Stadion besucht haben, eingeloggter Manager ausgeschlossen) und aktuell verknüpftem Club ({id,name,logo_uploaded} oder null) — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/stadium',
                        'description' => 'Neues Stadion anlegen und direkt als aktuelles Stadion eines Clubs verknüpfen (club_stadium, to_date NULL) — Admin',
                        'body' => [
                            'club_id' => 'UUID des Clubs (erforderlich)',
                            'official_name' => 'Offizieller Name (erforderlich)',
                            'name' => 'Spitzname (optional)',
                            'capacity' => 'Zuschauerkapazität (optional)',
                            'lat' => 'Breitengrad (optional)',
                            'lng' => 'Längengrad (optional)',
                            'from_date' => 'Seit wann der Club dieses Stadion nutzt YYYY-MM-DD (optional, Default heute)',
                        ],
                    ],
                ],
            ]),

            new Route('manager_stadium', 'ManagerStadium', [
                'title' => 'ManagerStadium',
                'description' => 'Von einem Manager als besucht markierte Stadien',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/manager_stadium',
                        'description' => 'Stadion-IDs, die der eingeloggte Manager als besucht markiert hat — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager_stadium',
                        'description' => 'Stadion als besucht markieren (idempotent); schreibt zusätzlich das Land des Vereins als Länderpunkt gut (siehe /manager_country) — Auth',
                        'body' => ['stadium_id' => 'UUID des Stadions (erforderlich)'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/manager_stadium/:stadium_id',
                        'description' => 'Markierung als besucht wieder entfernen (idempotent) — Auth',
                        'path_params' => [':stadium_id' => 'UUID des Stadions'],
                    ],
                ],
            ]),

            new Route('manager_country', 'ManagerCountry', [
                'title' => 'ManagerCountry',
                'description' => 'Länderpunkte auf der Karte (/karte): von einem Manager als besucht markierte Länder (Tabelle manager_country)',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/manager_country',
                        'description' => 'Länder-IDs (ISO Alpha-2 wie country.id), die der eingeloggte Manager als besucht markiert hat; [] solange die Migration fehlt; ?all=1 → Länderpunkte aller Manager [{manager_id, manager_name, countries:[country_id]}] (nur Manager mit ≥ 1 Land, für das Ranking auf der Karte) — Auth',
                        'query_params' => ['all' => '1 = alle Manager statt nur der eigenen'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager_country',
                        'description' => 'Land als besucht markieren ("Länderpunkt eintragen", idempotent); 400 ungültige country_id, 404 Land nicht gefunden, 409 Migration fehlt — Auth',
                        'body' => ['country_id' => 'ISO Alpha-2 (country.id, erforderlich)'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/manager_country/:country_id',
                        'description' => 'Länderpunkt wieder entfernen (idempotent) — Auth',
                        'path_params' => [':country_id' => 'ISO Alpha-2'],
                    ],
                ],
            ]),

            new Route('division', 'Division', [
                'title' => 'Division',
                'description' => 'Spielklassen (1. Bundesliga, 2. Bundesliga, …)',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/division',
                        'description' => 'Alle Divisionen, sortiert nach Level',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/division/:id',
                        'description' => 'Eine Division per ID',
                        'path_params' => [':id' => 'UUID der Division'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '\division:id',
                        'description' => 'Startbudget + Punkte-Bonus setzen — Admin',
                        'path_params' => [':id' => 'UUID der Division'],
                        'body' => ['starting_budget' => 'INT > 0 (Startbudget eines neuen Fantasy-Teams)', 'points_bonus' => 'INT > 0 (Marktwert-/Auszahlungs-Bonus pro Saisonpunkt)'],
                    ],
                ],
            ]),

            new Route('club_in_season', 'ClubInSeason', [
                'title' => 'ClubInSeason',
                'description' => 'Club-Saison-Zuordnungen mit Division und Tabellenplatz',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/club_in_season',
                        'description' => 'Einträge nach Club (neueste zuerst) oder nach Saison (nach Platz sortiert)',
                        'query_params' => [
                            'club_id' => 'UUID des Clubs',
                            'season_id' => 'UUID der Saison',
                        ],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/club_in_season',
                        'description' => 'Neuen Eintrag anlegen — 409 bei doppelter club_id+season_id Kombination',
                        'query_params' => [
                            'club_id' => 'UUID des Clubs (erforderlich)',
                            'season_id' => 'UUID der Saison (erforderlich)',
                            'division_id' => 'UUID der Division (optional)',
                            'position' => 'Tabellenplatz als Integer, null erlaubt (optional)',
                        ],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/club_in_season/:id',
                        'description' => 'Division und/oder Tabellenplatz eines Eintrags aktualisieren',
                        'path_params' => [':id' => 'UUID des Eintrags'],
                        'query_params' => [
                            'division_id' => 'UUID der neuen Division (optional)',
                            'position' => 'Neuer Tabellenplatz, null erlaubt (optional)',
                        ],
                    ],
                ],
            ]),

            new Route('transferwindow', 'Transferwindow', [
                'title' => 'Transferwindow',
                'description' => 'Transferfenster je Spieltag — üblicherweise 2, selten 4 pro Spieltag',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/transferwindow',
                        'description' => 'Alle Transferfenster, optional gefiltert nach Spieltag oder Saison; jedes Fenster enthält offer_count (Anzahl Gebote inkl. stornierter), bid_count (Anzahl Gebote ohne stornierte — bei geschlossenen Fenstern = erfolgreiche + unterlegene; bei laufenden/kommenden Fenstern ist die Gebotsanzahl geheim: bid_count immer null, offer_count null außer für Admins) und deal_count (Anzahl in diesem Fenster angenommener Direktdeals, siehe /player_offer)',
                        'query_params' => [
                            'matchday_id' => 'UUID des Spieltags (optional)',
                            'season_id' => 'UUID der Saison (optional) — gibt alle TF der Saison zurück',
                            'division_id' => 'UUID der Division (optional, nur mit season_id) — überschreibt die Division der aktiven Liga',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/transferwindow/:id',
                        'description' => 'Ein Transferfenster per ID',
                        'path_params' => [':id' => 'UUID des Transferfensters'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/transferwindow',
                        'description' => 'Neues Transferfenster anlegen — Body: { matchday_id, start_date, end_date }; muss innerhalb Spieltag-Start und -Anpfiff liegen, darf sich nicht mit bestehenden Fenstern überschneiden — Maintainer+',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/transferwindow/:id',
                        'description' => 'Start/Ende bearbeiten — Body: beliebige Kombination aus start_date, end_date; gleiche Validierung wie beim Anlegen (422 bei Regelverstoß, 409 bei Überschneidung) — Admin',
                        'path_params' => [':id' => 'UUID des Transferfensters'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/transferwindow/:id',
                        'description' => 'Transferfenster löschen — 409 wenn bereits Gebote (offer) oder Verkäufe (sell) darauf existieren — Admin',
                        'path_params' => [':id' => 'UUID des Transferfensters'],
                    ],
                ],
            ]),

            new Route('player_rating', 'PlayerRating', [
                'title' => 'PlayerRating',
                'description' => 'Spieler-Bewertungen pro Spieltag erfassen und abrufen',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/player_rating',
                        'description' => 'Alle Ratings eines Clubs an einem Spieltag (mit Spieler-Infos inkl. price, starting_count); sortiert nach starting_count DESC, position, price DESC; jedes Rating enthält contributors[{manager_id,manager_name,types[]}] — wem die Einträge dieser Zeile gehören (types ⊆ participation/stats/note, siehe maintainer_contribution) — Auth',
                        'query_params' => [
                            'matchday_id' => 'UUID des Spieltags (erforderlich)',
                            'club_id' => 'UUID des Clubs (erforderlich)',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_rating/live',
                        'description' => 'Gemeinsames Eintragen auf /daten/ratings (Delta-Polling, die Webapp fragt alle 3 s, solange ein Verein offen, der Spieltag nicht abgeschlossen und der Tab sichtbar ist) → {server_time, full, ratings[], viewers[{manager_id,manager_name,club_id}]} — ratings = Zeilen des Vereins im Format von GET /player_rating, die sich seit since geändert haben (player_rating.updated_at > since; ohne since bzw. ohne Migration alle Zeilen, full=true); server_time = Zeitpunkt der DB (NOW(6)), den der Client beim nächsten Abruf als since mitschickt; vermerkt dabei, dass der Manager diesen Verein gerade offen hat (rating_presence) ; ohne club_id (Vereinsauswahl) keine ratings und der eigene Eintrag dort wird gelöscht — viewers = alle anderen Manager, die an diesem Spieltag in den letzten 15 s einen Verein offen hatten, je mit club_id (Webapp: kleine Fotos in der Vereins-Kachel; [] ohne Migration) — Auth',
                        'query_params' => [
                            'matchday_id' => 'UUID des Spieltags (erforderlich)',
                            'club_id' => 'UUID des offenen Clubs (optional — ohne: nur viewers)',
                            'since' => 'optional: server_time des vorherigen Abrufs (YYYY-MM-DD HH:MM:SS[.ffffff])',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_rating/best_xi',
                        'description' => 'Beste valide 11 für einen Spieltag (Formationen 343/352/433/442/451/532/541, maximale Gesamtpunkte) — gibt {formation, players[{player_id,displayname,position,points,grade,club_id,club_name,club_short_name}], total_points} zurück; free_agents_only=1 schließt Spieler in Fantasy-Teams aus — Auth',
                        'query_params' => [
                            'matchday_id'     => 'UUID des Spieltags (erforderlich)',
                            'free_agents_only' => '1 = nur vereinslose Spieler (optional, default 0)',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_rating/status',
                        'description' => 'Aggregierter Bewertungsstatus aller Clubs für einen Spieltag — gibt [{club_id, rating_count, starter_count, grade_count}] zurück',
                        'query_params' => [
                            'matchday_id' => 'UUID des Spieltags (erforderlich)',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_rating/contribution_summary',
                        'description' => 'Aggregierte Contribution-Übersicht eines ganzen Spieltags (alle Clubs) oder mit scope=season der ganzen Saison (alle Spieltage derselben Saison + Division) — gibt [{manager_id, manager_name, total, by_type:{participation,stats,note}}] zurück, absteigend nach total sortiert — Auth',
                        'query_params' => [
                            'matchday_id' => 'UUID des Spieltags (erforderlich)',
                            'scope' => 'optional: season → alle Spieltage der Saison + Division des Spieltags statt nur dieses einen',
                        ],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_rating/init',
                        'description' => 'Erstellt leere Ratings für alle aktuellen Spieler eines Clubs mit gültigem player_in_season (Position gesetzt — auch mit Mondpreis, siehe /player_in_season) in der Saison des Spieltags — Body: { matchday_id, club_id }; 409 wenn completed oder früher als 1 Stunde vor kickoff_date (PlayerRatingTrait::ratingsUnlocked(); gilt für alle Rollen inkl. Admin — eine Stunde vorher stehen die Aufstellungen fest, früher wird nichts angelegt); gibt created-Count + existing-Liste zurück — Contributor+',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_rating/validate-csv',
                        'description' => 'CSV-Punkte mit DB-Punkten vergleichen — multipart/form-data: matchday_id + csv-Datei (Semikolon-getrennt, Spalte 4 = Angezeigter Name, Spalte 8 = Punkte); gibt {ok: true, checked: N} oder {ok: false, mismatches: [{displayname, csv_points, db_points}]} zurück — Contributor+',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/player_rating/:id',
                        'description' => 'Einzelne Bewertung aktualisieren — Body: beliebige Kombination aus grade, participation, goals, assists, clean_sheet, sds, red_card, yellow_red_card; points wird immer serverseitig berechnet; ordnet die Einträge der berührten Arten in maintainer_contribution neu zu (participation = Einsatz, note = Note, stats = Statistik). Grundsatz: Ein Eintrag gehört dem, dessen Wert jetzt gilt; Speichern ohne Änderung zählt nicht; ein leerer Wert gehört niemandem. Einsatz und Note haben einen Besitzer — ändert sich der Wert, geht der Eintrag an den über, der ihn geändert hat, und der Vorgänger verliert ihn; hat denselben Wert schon früher jemand so eingetragen (Verlauf maintainer_contribution_log), bleibt es dessen Eintrag. Bei der Statistik hat jeder Manager einen Eintrag, von dem mindestens eine gültige Angabe stammt (jedes Tor, jede Vorlage, Weiße Weste, SdS, jede Karte gehört dem, der sie als Erster eingetragen hat): trägt A das erste Tor ein und B das zweite, haben beide einen Eintrag. Für jeden Eintrag gibt es beim Spieltagsabschluss 1 Lukate. Konfliktprüfung ("first wins"): optional expected:{feld: Wert, den der Client gerade anzeigt} — weicht der aktuelle Wert eines dieser Felder ab (jemand anderes war schneller), wird nichts geschrieben und die API antwortet 409 {conflict:true, by (Name des letzten Änderers aus maintainer_contribution_log oder null), rating (aktuelle Zeile)}; die Zeile wird dafür in einer Transaktion gesperrt gelesen (FOR UPDATE). Antwort sonst {status:true, changed (false = Speichern ohne Änderung), rating (aktuelle Zeile)}; 404 nur, wenn die Zeile fehlt — Contributor+',
                        'path_params' => [':id' => 'UUID der player_rating-Zeile'],
                    ],
                ],
            ]),

            new Route('team_rating', 'TeamRating', [
                'title' => 'TeamRating',
                'description' => 'Team-Bewertungen pro Spieltag — letzter abgeschlossener Spieltag der Saison',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/team_rating',
                        'description' => 'Ratings aller Teams für den letzten gestarteten Spieltag (laufender Spieltag: alle Teams der Saison, weniger als 11 aufgestellt = invalid mit 0 Punkten wie beim Abschluss; gestartet = ab 1 Stunde vor dem Anpfiff, ab dann wird eingetragen; gilt auch für matchday_number und max_matchday_number; vor dem Anpfiff zählen leere player_rating-Zeilen in status_counts als waiting) — gibt { matchday, ratings[], sds_player, max_matchday_number } zurück; ratings[] enthält red_cards (echte Platzverweise) und yellow_red_cards (Gelb-Rote Karten) als separate Felder sowie status_counts:{starting,substitute,not_used,waiting} (Anzahl nominierter Spieler je Einsatz-Status; waiting = noch kein player_rating vorhanden); bei nicht-abgeschlossenem Spieltag werden Live-Punkte aus player_rating + team_lineup berechnet (fine = 0) — bei nicht-abgeschlossenem Spieltag enthält jedes ratings[]-Element zusätzlich points_goalkeeper/defender/midfielder/forward (Live-Punkte je Mannschaftsteil) und point_sources:{note,goals,assists,sds,clean_sheet,participation,deductions} (gleiche Zerlegung wie GET /team_rating/season → point_sources, nur für den laufenden Spieltag) — für die Live-Ansicht von /liga/tabelle',
                        'query_params' => ['season_id' => 'UUID der Saison (erforderlich)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team_rating/season',
                        'description' => 'Saisontabelle — aggregierte Summen (Punkte, Tore, Assists, SdS, total_red_cards, total_yellow_red_cards, total_points_goalkeeper/defender/midfielder/forward — Saison-Summe der pro Spieltag denormalisierten team_rating.points_goalkeeper/defender/midfielder/forward, Grundlage für die "Punkte nach Mannschaftsteil"-Card auf /liga/tabelle, …) aller Teams inkl. manager_id, sortiert nach Punkten; zusätzliches Feld point_sources:[{team_id,team_name,color,season_id,note,goals,assists,sds,clean_sheet,participation,deductions}] — je Team, woher die Punkte der nominierten Spieler stammen (Summen über alle Spieltage; note = positive Notenpunkte round((3,5-Note)*4), goals/assists/sds/clean_sheet = Stat-Punkte, participation = Einsatzpunkte Startelf 2/Eingewechselt 1, jeweils nur positive Beiträge — Grundlage für Prozentanteile; deductions = negative Summe aus schlechten Noten und Karten), absteigend nach Noten-Anteil sortiert — für die "Punkte-Herkunft"-Card auf /liga/tabelle; zusätzliches Feld participation:[{team_id,team_name,color,season_id,starting,substitute,none,total,starting_pct,substitute_pct,none_pct}] — je Team, wie sich die über die Saison nominierten Spieler (team_lineup.nominated=1) auf player_rating.participation verteilen (starting/substitute/kein Einsatz, inkl. fehlender player_rating-Zeile), absteigend nach starting_pct sortiert — für die Einsatzquote-Card auf /liga/tabelle; ?from_matchday_number/?to_matchday_number (beide optional, inklusiv) grenzen ALLE zurückgegebenen Werte (Standings, fine, luck, chart, participation) auf nur die abgeschlossenen Spieltage in diesem Nummernbereich ein — für die "Zeitraum"-Ansicht auf /liga/tabelle; ohne Angabe unverändert die ganze Saison (Default)',
                        'query_params' => ['season_id' => 'UUID der Saison (erforderlich)', 'from_matchday_number' => 'INT (optional) — erster einzuschließender Spieltag', 'to_matchday_number' => 'INT (optional) — letzter einzuschließender Spieltag'],
                    ],
                ],
            ]),

            new Route('achievement', 'Achievement', [
                'title' => 'Achievement',
                'description' => 'Achievements — alle Definitionen mit earned-Status für den aktuellen Manager',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/achievement',
                        'description' => 'Alle Achievements mit earned_at (null = nicht verdient) für den eingeloggten Manager — Auth; ?all=true → Alle Achievements inkl. threshold_bronze/silver/gold und Manager-Liste mit earned-Status — Admin; ?preview_revocations=1 → [{achievement_id,achievement_name,condition_key,to_revoke:[{manager_id,manager_name,reason,level}]}] — rein lesende Vorschau, welche aktuell vergebenen Achievements bei einer Neuauswertung mit der jetzigen check_*()-Logik entzogen würden (Manager erfüllt die Bedingung nicht mehr, ohne dass tatsächlich geschrieben wird); nur Achievements mit mindestens einem betroffenen Manager enthalten — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/achievement/evaluate',
                        'description' => 'Achievement-Auswertung für alle Manager anstoßen (Backfill) — Admin; /:id → Einzelnes Achievement neu auswerten inkl. Entzug bei nicht mehr erfüllten Anforderungen — Admin; bei jeder neu vergebenen Zeile werden sowohl der Empfänger (respektiert dessen notification_preference \'achievement_earned\') als auch — unabhängig davon, immer — alle Admins außer dem Empfänger selbst benachrichtigt (siehe auch PATCH /matchday/:id completed=true, das intern dieselbe Auswertung mit Benachrichtigung anstößt)',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/achievement/seen',
                        'description' => 'Alle noch nicht gesehenen Achievements (seen_at IS NULL) des eingeloggten Managers als gesehen markieren — Auth',
                    ],
                ],
            ]),

            new Route('notification', 'Notification', [
                'title' => 'Notification',
                'description' => 'In-App-Benachrichtigungen — Manager-to-Manager oder Systemnachrichten',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/notification',
                        'description' => 'Alle Benachrichtigungen des eingeloggten Managers, neueste zuerst — [{id,sender_id,sender_name,receiver_id,title,message,created_at,read_at,matchday_summary_id}]; matchday_summary_id = Spieltags-Zusammenfassung, die zu dieser Benachrichtigung gehört (Button "Zusammenfassung ansehen", siehe GET /matchday_summary/:id), sonst null — Auth',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/notification/:id',
                        'description' => 'Einzelne Notification als gelesen markieren (read_at = NOW()); 403 wenn nicht eigene — Auth',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/notification/read_all',
                        'description' => 'Alle ungelesenen Notifications des eingeloggten Managers als gelesen markieren — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/notification',
                        'description' => 'Neue Notification erstellen {receiver_id, title, message?, sender_id?}; sender_id=null → Systemnachricht — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/notification/preferences',
                        'description' => 'Benachrichtigungs-Einstellungen des eingeloggten Managers — {matchday_completed, achievement_earned, h2h_draw, direct_offer, sticker_pack, sticker_trade, overlay_achievement, overlay_pack, overlay_matchday} (je bool); sticker_trade = Benachrichtigung bei neuem/beantwortetem Sticker-Tauschangebot; sticker_pack = Zähler ungeöffneter Sticker-Packs in der Topbar (Badge am Sticker-Symbol, im Benutzermenü und in der Avatar-Summe); overlay_* = Einblendungen im Frontend (groß über der Seite: neues Achievement, neues Sticker-Pack, Spieltags-Zusammenfassung); fehlende Einträge = true (default ON). — Auth',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/notification/preferences',
                        'description' => 'Einzelne Präferenz setzen — Body: {event_type: matchday_completed|achievement_earned|h2h_draw|direct_offer|sticker_pack|sticker_trade|overlay_achievement|overlay_pack|overlay_matchday, enabled: bool}; 422 bei unbekanntem event_type — Auth',
                    ],
                ],
            ]),

            new Route('appearance', 'Appearance', [
                'title' => 'Appearance',
                'description' => 'Erscheinungs-Einstellungen je Nutzer (Tabelle appearance_preference, AppearanceTrait): wie die App für diesen Manager aussieht, unabhängig vom Gerät — bewusst getrennt von den Benachrichtigungs-Einstellungen. Bisher: welche Einträge rechts in der Topbar stehen, getrennt für Desktop und Handy — Schlüssel topbar_{desktop|mobile}_{lukaten|streak|karte|klebrigsten|achievements|benachrichtigungen}; Standard: topbar_desktop_* an, auf dem Handy nur topbar_mobile_lukaten (dort ist nur Platz für einen Eintrag: die Einstellungen lassen nur einen zu, die Webapp nimmt bei mehreren den ersten). Was nicht in der Topbar steht, liegt im Benutzermenü. Hell/Dunkel bleibt pro Gerät (localStorage).',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/appearance',
                        'description' => 'Alle Einstellungen des eingeloggten Managers als {key: bool}; fehlt eine Zeile, der Standard; ohne Tabelle (Migration 2026-10-09_appearance_preference.sql) überall der Standard — Auth',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/appearance',
                        'description' => 'Eine Einstellung setzen → {status}; 422 bei unbekanntem key oder fehlendem enabled, 409 ohne Tabelle — Auth',
                        'body' => ['key' => 'z.B. topbar_desktop_karte', 'enabled' => 'bool'],
                    ],
                ],
            ]),

            new Route('matchday_summary', 'MatchdaySummary', [
                'title' => 'Matchday Summary',
                'description' => 'Spieltags-Zusammenfassung: beim Abschluss eines Spieltags (PATCH /matchday/:id completed=true) hält die API je Manager und Liga fest, was er an dem Spieltag geholt hat (Tabelle matchday_summary, Inhalt als JSON). Die Webapp blendet die noch nicht gesehenen der letzten 5 Tage (MatchdaySummaryTrait::matchdaySummaryConfig() → show_days) einmal groß ein und markiert sie dabei als gesehen; über die Benachrichtigung "Spieltag N abgeschlossen" lässt sich die Zusammenfassung später wieder öffnen. Eine Zusammenfassung: {id, created_at, seen_at, version, matchday:{id,number,season_id}, league:{id,name}, team:{id,team_name,color,season_id}|null, result:{valid, points, max_points, rank (Platz am Spieltag unter den gewerteten Teams, null bei ungültiger Aufstellung), teams, table_rank, table_rank_before (Tabellenplatz nach dem vorherigen Spieltag, null am ersten), table_points, table_teams, stats:{goals,assists,clean_sheets,sds,red_cards,yellow_red_cards}, highlights:[{player_id,displayname,position,photo_season_id,goals,assists,sds,points}] (aufgestellte Spieler mit Tor, Vorlage oder SdS), income (Spieltagseinnahmen fürs Budget), fine (Strafe in Euro, 0 = keine), h2h:{match_id,phase,home,opponent:{team_id,team_name,color,season_id},goals_for,goals_against,outcome (win|draw|loss)}|null}|null, extras:{lukaten_entries:{amount,by_type:{participation,note,stats}}|null (Buchung entries:{matchday_id}), bets:{tips,correct,stakes,payouts}|null (Tipps auf die H2H-Matches des Spieltags in dieser Liga), packs:[{source (matchday_best|milestone),milestone_points,size}], achievements:[{name,icon,level,reason}] (beim Abschluss neu vergeben)}, wheel:{segments:[Faktor je Feld], spin:{segment,multiplier,base,bonus,total,created_at}|null}|null}. team/result sind null für Manager ohne Team in der Liga, die aber Lukaten für Einträge bekommen oder getippt haben. wheel = Glücksrad "Dreh den Nils" (live ergänzt, nicht im gespeicherten Inhalt): nur wenn ein Admin es für Spieltag und Liga freigeschaltet hat (PATCH /matchday_summary/wheel) und der Manager mehr als 1 Lukate für Einträge bekommen hat; ein schon gedrehtes bleibt sichtbar; in der Vorschau immer (ab 2 Lukaten), dort dreht die Webapp nur im Browser. Ohne Migration (2026-10-08_matchday_summary.sql) schreibt der Abschluss nichts.',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/matchday_summary',
                        'description' => 'Was eingeblendet wird → {ready (Tabelle vorhanden), show_days, summaries:[…]} — die noch nicht gesehenen Zusammenfassungen des Managers aus den letzten show_days Tagen, alle seine Ligen, älteste zuerst — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/matchday_summary/:id',
                        'description' => 'Eine eigene Zusammenfassung, egal wie alt (zum Wieder-Öffnen aus der Benachrichtigung, siehe GET /notification → matchday_summary_id); 404 wenn unbekannt oder fremd — Auth',
                        'path_params' => [':id' => 'UUID der Zusammenfassung'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/matchday_summary/preview',
                        'description' => 'Vorschau für die Verwaltung (/verwaltung/ui-tests, Test "Spieltags-Abschluss"): die Zusammenfassung eines Managers für einen abgeschlossenen Spieltag der aktuellen Liga, live berechnet — schreibt nichts und zeigt niemandem etwas an; id/created_at/seen_at sind null. Achievements kommen aus einer bereits festgehaltenen Zusammenfassung dieses Spieltags (nachträglich nicht herleitbar), sonst leer. 400 ohne Parameter, 404 wenn es für den Manager an dem Spieltag nichts zu zeigen gibt — Admin',
                        'query_params' => ['manager_id' => 'UUID des Managers (erforderlich)', 'matchday_id' => 'UUID des Spieltags (erforderlich)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/matchday_summary/wheel',
                        'description' => 'Glücksrad "Dreh den Nils" (MatchdayWheelTrait): ist es für den Spieltag in der Liga des Requests freigeschaltet? → {ready (Migration 2026-12-18_matchday_wheel.sql + Kontobuch), enabled, league:{id,name}, spins:[{manager_id,manager_name,entries,seen,spin:{multiplier,base,bonus,total,created_at}|null}], totals:{eligible,spun,base,bonus}} — für den Schalter auf /daten/ratings; spins = wer an dem Spieltag in dieser Liga das Rad bekommt (Zusammenfassung mit mind. 2 Lukaten für Einträge) oder schon gedreht hat, spin null = noch nicht gedreht, seen = Zusammenfassung schon eingeblendet; gedrehte zuerst (neueste oben); leer vor dem Abschluss; totals = so viele bekommen/gedreht, Summe der Einträge und was das Rad dazu (bonus, ± Lukaten) gebucht hat; 400 ohne matchday_id — Admin',
                        'query_params' => ['matchday_id' => 'UUID des Spieltags (erforderlich)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/matchday_summary/wheel',
                        'description' => 'Glücksrad für einen Spieltag in der Liga des Requests an- oder ausschalten (Standard: aus; Tabelle matchday_wheel) → {status, enabled}; geht vor wie nach dem Abschluss, Ausschalten verhindert nur neue Drehs; 400 ohne Felder, 404 Spieltag unbekannt, 409 ohne Migration — Admin',
                        'body' => ['matchday_id' => 'UUID des Spieltags', 'enabled' => 'bool'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/matchday_summary/:id/wheel',
                        'description' => 'Einmal am Glücksrad der eigenen Zusammenfassung drehen: nur wenn das Rad für Spieltag und Liga der Zusammenfassung freigeschaltet ist und sie mehr als 1 Lukate für Einträge zeigt (extras.lukaten_entries.amount ≥ min_base 2); je Manager und Spieltag ein Dreh. Gewürfelt wird ein Feld aus matchdayWheelConfig() → segments (10 Felder: 5× ×1, 3× ×2, 1× ×3, 1× ×0,75), die Differenz round(base × multiplier) − base sofort gebucht (lukaten_transaction source wheel, Schlüssel wheel:{matchday_id}; bei ×1 keine Buchung), Dreh in matchday_wheel_spin, alles in einer Transaktion unter dem Lukaten-Lock je Manager → {status, segment, multiplier, base, bonus, total, balance}; 403 Rad nicht freigeschaltet, 404 Zusammenfassung unbekannt oder fremd, 409 ohne Migration, schon gedreht oder Lock nicht binnen 5 s, 422 zu wenig Lukaten für Einträge oder Guthaben deckt den schlechtesten Fall (×0,75) nicht — die Lukaten für Einträge sind beim Abschluss schon gebucht und evtl. ausgegeben, geprüft vor dem Würfeln — Auth',
                        'path_params' => [':id' => 'UUID der Zusammenfassung'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/matchday_summary/seen',
                        'description' => 'Eigene Zusammenfassungen als gesehen markieren (beim Einblenden, geräteübergreifend) → {status, updated}; 400 ohne ids — Auth',
                        'body' => ['ids' => 'Array der UUIDs'],
                    ],
                ],
            ]),

            new Route('color', 'Color', [
                'title' => 'Color',
                'description' => 'Globale Farbpalette — lesbar ohne Auth, Hex-Änderung kaskadiert auf team.color aller Teams in dieser Liga',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/color',
                        'description' => 'Alle Farben der Palette [{id, name, hex}] — kein Auth erforderlich',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/color/:id',
                        'description' => 'Hex-Wert einer Farbe ändern — kaskadiert automatisch auf team.color aller Teams, die diese Farbe nutzen — Admin',
                        'path_params' => [':id' => 'Name der Farbe (PK), z.B. "red"'],
                        'body' => ['hex' => '#rrggbb (erforderlich)'],
                    ],
                ],
            ]),

            new Route('award', 'Award', [
                'title' => 'Award',
                'description' => 'Award-Typen und Gewinner pro Saison',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/award',
                        'description' => 'Alle Awards mit Gewinnern pro Saison inkl. Statistikwerte (total_points, total_gap, min_matchday_points) am winner-Objekt — Auth',
                    ],
                ],
            ]),

            new Route('transaction', 'Transaction', [
                'title' => 'Transaction',
                'description' => 'Kontoauszug und Budget eines Teams — nur eigenes Team abrufbar (Datenschutz)',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/transaction',
                        'description' => 'Budget und alle Transaktionen des eigenen Teams — gibt { budget, transactions[] } zurück; 403 bei fremdem Team — Auth',
                        'query_params' => ['team_id' => 'UUID des Teams (erforderlich)'],
                    ],
                ],
            ]),

            new Route('sell', 'Sell', [
                'title' => 'Sell',
                'description' => 'Spieler aus eigenem Team verkaufen — nur während offenem Transferfenster',
                'endpoints' => [
                    [
                        'method' => 'POST',
                        'path' => '/sell',
                        'description' => 'Spieler verkaufen: erstellt sell + transaction, schließt player_in_team, entfernt nur den eigenen team_lineup-Eintrag des Spielers für alle noch nicht abgeschlossenen Spieltage (nicht nur den des Transferfensters) — übrige nominierte Spieler bleiben unverändert stehen, es entsteht kein Bank-Reset — war der verkaufte Spieler aufgestellt, rückt automatisch der günstigste Bankspieler derselben Position auf seinen Platz (position_index) nach, damit die Aufstellung vollständig bleibt (SellTrait::fillLineupGap(); ohne passenden Bankspieler bleibt die Lücke) — Auth',
                        'body' => ['team_id' => 'UUID des Teams', 'player_id' => 'UUID des Spielers', 'transferwindow_id' => 'UUID des offenen Transferfensters'],
                    ],
                ],
            ]),

            new Route('offer', 'Offer', [
                'title' => 'Offer',
                'description' => 'Gebote auf vereinslose Spieler abgeben — nur während offenem Transferfenster',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/offer',
                        'description' => 'Eigene Gebote abrufen + pending_sum (?team_id) — oder alle Gebote einer geschlossenen Transferphase (?transferwindow_id); triggert Lazy Settlement falls noch pending-Gebote vorhanden; bei noch offener/kommender Phase nur die bereits vollzogenen Direktdeals (Gebote geheim, kein Settlement) — Auth',
                        'query_params' => [
                            'team_id' => 'UUID des Teams → eigene Gebote + pending_sum; jedes Gebot enthält displayname, position, photo_uploaded, club_id, club_logo_uploaded, season_id, losers (für success/lost: [{team_id,team_color,team_season_id,is_winner}]); stornierte Gebote (status=cancelled) werden nicht zurückgegeben',
                            'transferwindow_id' => 'UUID der Transferphase → {window,offers,direct_deals,is_open}: alle Gebote gruppiert nach Spieler; ist das Fenster noch offen (oder hat noch nicht begonnen), is_open=true und offers=[] (Gebote bleiben bis Phasenende geheim, kein Lazy Settlement), direct_deals aber bereits live gefüllt; enthält zusätzlich direct_deals:[{id,player_id,season_id,displayname,position,photo_uploaded,club_id,club_logo_uploaded,seller:{team_id,team_name,color,season_id,manager_name},buyer:{…},price,price_snapshot,accepted_at}] — nur VOLLZOGENE Direktdeals (siehe /player_offer), die in diesem Fenster angenommen wurden ("Hinterzimmerdeals"); abgelehnte/abgelaufene bleiben privat',
                        ],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/offer',
                        'description' => 'Bei Mondpreis (player_in_season.price NULL, noch kein Marktwert) 409; wird der Preis vor der Auswertung auf NULL zurückgesetzt, verlieren alle Gebote. Gebot abgeben — 409 wenn Spieler in Team, noch nicht verfügbar (soon_available, siehe /player_in_season/available_players) oder Positionslimit erreicht (inkl. offene Gebote; GK≤2, DEF≤6, MID≤6, FWD≤4), 422 wenn Fenster zu / Gebot < Marktwert / Budget überschritten — Auth',
                        'body' => [
                            'team_id' => 'UUID des Teams',
                            'player_id' => 'UUID des Spielers',
                            'transferwindow_id' => 'UUID des offenen Transferfensters',
                            'offer_value' => 'Gebotswert (INT, min. Marktwert)',
                        ],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/offer/:id',
                        'description' => 'Gebotswert eines pending-Gebots ändern — setzt offer.updated_at auf den aktuellen Zeitpunkt (NULL solange ein Gebot noch nie bearbeitet wurde) — 422 wenn < Marktwert oder Budget überschritten — nur eigenes Team — Auth',
                        'body' => [
                            'team_id' => 'UUID des Teams',
                            'offer_value' => 'Neuer Gebotswert (INT, min. Marktwert)',
                        ],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/offer/:id',
                        'description' => 'Offenes Gebot stornieren (status → cancelled) — nur eigenes Team — Auth',
                        'body' => ['team_id' => 'UUID des Teams'],
                    ],
                ],
            ]),

            new Route('player_offer', 'PlayerOffer', [
                'title' => 'Player Offer (Direktangebote)',
                'description' => 'Direktangebote ("Hinterzimmerdeals") auf Spieler, die gerade im Team eines anderen Managers sind. Anlegen jederzeit; Annehmen/Ablehnen durch den Verkäufer nur innerhalb einer offenen Transferphase; Annahme wird sofort vollzogen (Spieler wechselt, Budget beider Teams gebucht). Angebote gelten bis Ende der laufenden (sonst nächsten) Transferphase und laufen danach automatisch ab — live berechnet, kein Cron. Offene Angebote reservieren das Budget des Bieters.',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/player_offer',
                        'description' => 'Direktangebote eines Teams (nur eigenes Team) — gibt {offers:[{id,player_id,displayname,position,photo_uploaded,club_id,club_logo_uploaded,season_id,counterpart:{team_id,team_name,color,season_id,manager_name}|null,kind:offer|counter,parent_offer_id,offered_players:[{player_id,displayname,position,photo_uploaded,club_id,club_logo_uploaded,market_value}] (Phase 3: zusätzlich angebotene eigene Spieler des Bieters),offer_value,price_snapshot,market_value (aktueller Marktwert, nur bei pending),status,expires_at,created_at,responded_at}],window_open} zurück; counterpart = Initiator (incoming) bzw. Empfänger (outgoing); kind=counter = Gegenangebot des Verkäufers (Phase 2); abgelaufene Angebote werden dabei live auf expired gesetzt — Auth',
                        'query_params' => [
                            'team_id' => 'UUID des eigenen Teams (erforderlich)',
                            'direction' => 'incoming (Default) = offene Angebote anderer Manager für Spieler dieses Teams (nur pending); outgoing = alle von diesem Team abgegebenen Angebote/Gegenangebote außer selbst stornierten (jeder andere Status inkl. countered, neueste zuerst, max. 50); incoming = offene Angebote, auf die dieses Team antworten darf (beim Gegenangebot ist das der Bieter)',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_offer/quote',
                        'description' => 'Grundlage für den "Angebot machen"-Button auf der Spielerseite — gibt {can_offer,reason,market_value (serverseitig, Verkaufsformel: Grundpreis + Saisonpunkte * points_bonus),available_budget (Budget − Reservierungen),seller_team|null,target_window:{id,start_date,end_date,is_open}|null,existing_offer_id|null} zurück; position,position_full (Kader des eigenen Teams auf dieser Position voll — sperrt nicht mehr, ein Tausch mit einem Spieler derselben Position behebt es); reason (wenn can_offer=false): disabled (siehe league.deal_system_enabled)|no_season|not_owned|own_player|no_market_value|already_offered|no_window — Auth',
                        'query_params' => ['team_id' => 'UUID des eigenen Teams', 'player_id' => 'UUID des Spielers'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_offer/squad',
                        'description' => 'Aktueller Kader des eigenen Teams als Auswahl für "Spieler anbieten" (Phase 3) — gibt [{player_id,displayname,position,photo_uploaded,club_id,club_logo_uploaded,season_id,market_value}] zurück, sortiert nach Position, dann Marktwert; market_value serverseitig (Verkaufsformel) — nur eigenes Team — Auth',
                        'query_params' => ['team_id' => 'UUID des eigenen Teams'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_offer/eligibility',
                        'description' => 'Team-weite Bedingungen für Direktangebote, gebündelt für Listen (z.B. /markt/spieler) — gibt {enabled (league.deal_system_enabled — false: alle übrigen Felder leer/null),target_window:{id,start_date,end_date,is_open}|null,available_budget,full_positions:[GOALKEEPER|DEFENDER|MIDFIELDER|FORWARD],open_player_ids:[UUID]} zurück; die spielerbezogenen Bedingungen (Besitzer, Marktwert) prüft der Client anhand seiner Listendaten, maßgeblich bleiben /player_offer/quote und POST /player_offer — Auth',
                        'query_params' => ['team_id' => 'UUID des eigenen Teams'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_offer',
                        'description' => 'Direktangebot abgeben — Betrag min. Marktwert (Verkaufsformel), max. verfügbares Budget (Budget − offene Gebote − offene Direktangebote); 409 wenn Spieler in keinem Team / bereits ein offenes Angebot des Teams für den Spieler / Positionslimit des Bieters (Nettoeffekt: angebotene Spieler derselben Position machen Plätze frei, inkl. offener Gebote und Direktangebote) oder des Verkäufers (bekommt die angebotenen Spieler); 422 wenn eigener Spieler, unter Marktwert, Budget nicht ausreichend oder keine offene/kommende Transferphase geplant (Ablauf-Fenster nicht bestimmbar); benachrichtigt den Verkäufer (Event direct_offer) — Auth',
                        'body' => [
                            'team_id' => 'UUID des bietenden Teams',
                            'player_id' => 'UUID des Spielers',
                            'offer_value' => 'Geldbetrag in € (INT, unveränderlich nach dem Anlegen; 0 erlaubt, wenn offered_player_ids gesetzt ist = reiner Tausch)',
                            'offered_player_ids' => 'optional: [UUID] eigene Kaderspieler als Gegenwert (Phase 3) — ihr Marktwert zählt als Geldäquivalent: Geld + Marktwerte müssen den Marktwert des Zielspielers erreichen; beim Annehmen wechseln sie zum Verkäufer-Team (Positionslimits als Nettoeffekt für beide Teams, Buchungen "Spielertausch: {displayname}" über 0 €, Lineups beider Teams bereinigt); ein Spielerwechsel macht andere offene Angebote, die den Spieler als Ziel oder als angebotenen Spieler enthalten, hinfällig',
                        ],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/player_offer/:id',
                        'description' => 'Empfänger antwortet (beim normalen Angebot der Verkäufer, beim Gegenangebot der Bieter) — accept: vollzieht den Deal sofort (unter Named-Locks auf Spieler + beide Teams, alle Vorbedingungen unter dem Lock erneut geprüft: Besitz, Budget inkl. anderer Reservierungen, Positionslimit; dann in einer Transaktion Stint des Verkäufers schließen, Stint des Käufers öffnen, Käufer −Betrag / Verkäufer +Betrag buchen ("Spielerkauf (Angebot): …" / "Spielerverkauf (Angebot): …"), Lineup des Verkäufers für nicht abgeschlossene Spieltage bereinigen (mit Nachrücken von der Bank wie bei POST /sell), andere offene Angebote auf den Spieler auf void setzen); decline: lehnt ab; counter (nur der Verkäufer, nur auf ein normales Angebot; body offer_value): Gegenangebot mit höherem Betrag (> ursprüngliches Angebot, ≥ aktueller Marktwert) — das ursprüngliche Angebot wird countered (gibt die Budgetreservierung frei), es entsteht ein neues Angebot mit proposed_by=seller, das kein Budget reserviert (Budget wird beim Annehmen geprüft), bis Ende der laufenden Phase gilt und nicht erneut gekontert werden kann; alles nur innerhalb einer offenen Transferphase (403 sonst), nur für das antwortberechtigte Team; 404 wenn nicht gefunden/bereits beantwortet, 409 wenn sich der Zustand geändert hat — Auth',
                        'body' => ['team_id' => 'UUID des antwortenden Teams', 'action' => 'accept | decline | counter', 'offer_value' => 'nur bei counter: Betrag in € (INT)'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/player_offer/:id',
                        'description' => 'Initiator storniert sein offenes Angebot bzw. Gegenangebot (status → cancelled, gibt eine Budgetreservierung frei) — jederzeit — nur eigenes Team — Auth',
                        'body' => ['team_id' => 'UUID des bietenden Teams'],
                    ],
                ],
            ]),

            new Route('team', 'Team', [
                'title' => 'Team',
                'description' => 'Fantasy-Teams pro Manager und Saison',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/team',
                        'description' => 'Alle Teams einer Saison — gibt [{id,team_name,color,color_secondary,season_id,manager_id,manager_name,alias,squad_valid,total_value,position_counts:{GOALKEEPER,DEFENDER,MIDFIELDER,FORWARD},bought,sold,drafted_points,drafted_active_count,season_points}] sortiert nach team_name zurück; squad_valid = Mindestanforderungen erfüllt (GK≥1/DEF≥5/MID≥5/FWD≥3), position_counts = aktuelle Kaderbesetzung je Position; bought/sold = Kauf-/Verkaufszahlen der ganzen Saison über alle player_in_team-Stints (nicht nur aktive) — Zulosungen (POST /league/:id/draft_assign) zählen nicht als bought, und als sold nur dann, wenn der Verkauf nach Spieltag 1 erfolgte statt noch am selben Spieltag wie die Zulosung; drafted_points = Saisonpunkte-Summe ALLER jemals per Zulosung erhaltenen Spieler dieses Teams (unabhängig ob/wann verkauft — gleiche Menge wie GET /player_in_team?include_former=1s drafted_squad[]); drafted_active_count = wie viele davon noch aktiv im Kader stehen; season_points = Gesamtpunktzahl des Teams in der Saison (SUM(team_rating.points)) — Vergleichswert fürs Frontend, um den Anteil des zugelosten Kaders an der tatsächlichen Team-Punktzahl einzuordnen — Auth',
                        'query_params' => ['season_id' => 'UUID der Saison (erforderlich)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/clubs',
                        'description' => 'Alle Vereine der Liga-Division (Fallback: höchste deutsche Division) mit ALLEN Teams, die die meisten aktuellen Kaderspieler dieses Vereins führen (bei Gleichstand mehrere) — gibt [{id,name,short_name,logo_uploaded,leading_count,leading_teams:[{id,team_name,color,color_secondary,players:[{name}]}]}] sortiert nach leading_count absteigend (dann Vereinsname) zurück; leading_count=0 und leading_teams=[] wenn kein Team Kaderspieler dieses Vereins hat; players alphabetisch, leading_teams nach team_name sortiert; Kaderspieler mit aktuellem player_in_season-Preis von exakt 500.000 € in der 1. Liga (level=1, country=DE) zählen nicht mit — bloße Auffüller zum Erreichen der Kader-Mindestanforderungen, keine bewussten Käufe — Auth',
                        'query_params' => ['season_id' => 'UUID der Saison (erforderlich)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/leading_clubs',
                        'description' => 'Für jedes Team der Saison ALLE Vereine, aus denen die meisten aktuellen Kaderspieler stammen (bei Gleichstand mehrere) — gibt [{id,team_name,color,color_secondary,leading_count,leading_clubs:[{id,name,short_name,logo_uploaded,players:[{name}]}]}] zurück; leading_count=0 und leading_clubs=[] wenn kein zuordenbarer Kaderspieler; players alphabetisch, leading_clubs nach Vereinsname sortiert; Kaderspieler mit aktuellem player_in_season-Preis von exakt 500.000 € in der 1. Liga (level=1, country=DE) zählen nicht mit — bloße Auffüller zum Erreichen der Kader-Mindestanforderungen, keine bewussten Käufe — Auth',
                        'query_params' => ['season_id' => 'UUID der Saison (erforderlich)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/mine',
                        'description' => 'Eigenes Team der aktiven Saison — gibt { id, team_name, season_id, color } zurück; 404 wenn kein Team vorhanden — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/:id',
                        'description' => 'Ein Team per ID — enthält manager_name, alias, total_points, matchdays_played. Mit ?include_ratings=1 zusätzlich alle team_ratings sortiert nach matchday_number',
                        'path_params' => [':id' => 'UUID des Teams'],
                        'query_params' => ['include_ratings' => '1 → ratings[] anhängen'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/:id/highlights',
                        'description' => 'Spieler hinter den Icons eines Spieltags auf der Team-Übersicht (Tooltips über SdS, Toren, Vorlagen, Weißer Weste, Karten — die Webapp lädt sie erst beim Hover und merkt sie sich je Spieltag) → [{player_id,displayname,position,photo_season_id,grade,points,sds,goals,assists,clean_sheet,red_card,yellow_red_card}] — aufgestellte Spieler dieses Teams (team_lineup nominated=1) mit SdS, Tor, Vorlage, Weißer Weste oder Karte an dem Spieltag, nach Punkten absteigend; photo_season_id = Saison des Fotos (null ohne Foto); 400 ohne matchday_id, 404 Team unbekannt — Auth',
                        'path_params' => [':id' => 'UUID des Teams'],
                        'query_params' => ['matchday_id' => 'UUID des Spieltags (erforderlich)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/team',
                        'description' => 'Team für die aktive Saison anlegen — {team_name, color_name?, color_secondary_name?} → {id}; color_name referenziert global.color.name; benachrichtigt alle Admins per E-Mail; 409 wenn Manager bereits ein Team hat — Auth',
                        'body' => ['team_name' => 'string (required)', 'color_name' => 'Name aus GET /color, z.B. "red" (optional)', 'color_secondary_name' => 'Name aus GET /color (optional)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/previous',
                        'description' => 'Letztes Team des eingeloggten Managers aus einer Vorsaison — {id,team_name,color,season_id}; 404 wenn kein Vorsaison-Team vorhanden — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/team/check-name',
                        'description' => 'Prüft ob ein Teamname in der aktiven Saison verfügbar ist — { available: bool }; 400 wenn Name < 3 Zeichen — Auth',
                        'query_params' => ['name' => 'Teamname (min. 3 Zeichen)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/team/:id/logo',
                        'description' => 'Team-Logo hochladen (multipart/form-data, Feld "image", PNG) — nur eigenes Team — Auth',
                        'path_params' => [':id' => 'UUID des Teams'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/team/:id/logo/takeover',
                        'description' => 'Übernimmt das Logo aus dem Vorsaison-Team desselben Managers für dieses Team — nur eigenes Team; 404 wenn kein Vorsaison-Team — Auth',
                        'path_params' => [':id' => 'UUID des Teams'],
                    ],
                ],
            ]),

            new Route('manager', 'Manager', [
                'title' => 'Manager',
                'description' => 'Eigenes Manager-Konto verwalten (Profil, Passwort, Account löschen) — Rollenvergabe + Neuanlage/Einladung nur Admin',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/manager',
                        'description' => 'Alle Manager global mit Rollen und Ligen — [{id, manager_name, alias, status, email, last_activity, stadiums_visited, roles[], tier (free|pro), leagues[{id,name}]}] — stadiums_visited = Anzahl per manager_stadium als besucht markierter Stadien — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager',
                        'description' => 'Neuen Manager per E-Mail-Einladung anlegen — Body: { manager_name, first_name?, email, league_id } → { id, invite_link }; status=invited (zufälliges, unbenutzbares Platzhalter-Passwort), manager_league sofort status=active (Liga bereits vom Admin zugewiesen, kein separater Einladungs-Schritt nötig); sendet Einladungs-Mail mit Link (7 Tage gültig) zu /login/accept-invite — nach Passwort-Setzen automatischer Login inkl. league_id im JWT; 400 bei fehlenden/ungültigen Feldern, 404 wenn league_id nicht existiert, 409 bei bereits vergebenem manager_name oder email — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager/:id/resend-invite',
                        'description' => 'Einladungslink erneut senden (alter Token wird invalidiert, neuer 7 Tage gültig) → { invite_link } — 404 wenn Manager nicht existiert, 409 wenn status != invited — Admin',
                        'path_params' => [':id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/manager/me',
                        'description' => 'Eigenes Profil abrufen (id, manager_name, first_name, alias, email, roles[], tier, entitlements[], status) — tier = free|pro (getrennt von den Rollen), entitlements = Features, die sein Tier freischaltet (TierTrait::tierConfig())',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/manager/leagues',
                        'description' => 'Alle Ligen des eingeloggten Managers — gibt [{id, name, slug}] zurück — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/manager/:id',
                        'description' => 'Manager per ID — enthält teams[] mit season_id, team_name, total_points, matchdays_played',
                        'path_params' => [':id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/manager/:id/roles',
                        'description' => 'Rollen eines Managers abrufen — gibt roles[] zurück — Admin',
                        'path_params' => [':id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager/:id/roles',
                        'description' => 'Rolle setzen (Upsert — ersetzt eine evtl. vorhandene Rolle, max. 1 pro Manager, hierarchisch: admin ⊇ maintainer ⊇ contributor ⊇ manager) — Body: { role: "contributor"|"maintainer"|"admin" } — gibt aktualisierte roles[] zurück — Admin',
                        'path_params' => [':id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager/:id/tier',
                        'description' => 'Tier setzen — keine Rolle, sondern welche Features jemand nutzen darf (TierTrait): Body: { tier: "free"|"pro" } → { tier }; free nimmt Pro wieder weg (löscht die Zeile in manager_tier), granted_by = der Admin; 400 unbekanntes Tier, 404 Manager unbekannt, 409 ohne Migration 2026-11-20_manager_tier.sql — Admin',
                        'path_params' => [':id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/manager/:id/roles/:role',
                        'description' => 'Rolle entziehen — gibt aktualisierte roles[] zurück — Admin',
                        'path_params' => [':id' => 'UUID des Managers', ':role' => 'Rollenname (contributor|maintainer|admin)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/manager/me/photo',
                        'description' => 'Eigenes Profilfoto hochladen (multipart/form-data, Feld "image", JPEG)',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/manager/me',
                        'description' => 'Profil aktualisieren — Body: { current_password, new_password } für Passwort; { current_password, email } für E-Mail (aktuelles Passwort als Bestätigung nötig, da die E-Mail den Passwort-Reset steuert; 422 ungültiges Format, 409 bereits bei einem anderen Manager hinterlegt); { first_name } allein ohne Passwort; 400 fehlende Felder / Passwort falsch',
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/manager/me',
                        'description' => 'Konto-Löschung anfragen — Body: { password } — setzt status=deleted und sendet Mail an Admin',
                    ],
                ],
            ]),

            new Route('player_in_season', 'PlayerInSeason', [
                'title' => 'PlayerInSeason',
                'description' => 'Spieler-Saison-Zuordnungen und Auswertungen',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/player_in_season/bundesliga_count',
                        'description' => 'Anzahl der Spieler in der 1. Bundesliga (Level 1, DE) einer Saison',
                        'query_params' => ['season_id' => 'UUID der Saison (optional, default: aktive Saison)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player_in_season/available_players',
                        'description' => 'Alle Bundesliga-Spieler der aktiven Saison ohne Fantasy-Team, auch mit Mondpreis (price null: noch kein Marktwert, nicht kauf-/bietbar) — {players[{id,displayname,position,price,season_points,photo_uploaded,club_id,club_name,club_short_name,club_logo_uploaded,season_id,current_team_id,current_team_name,current_team_season_id,new_on_market,sold_by_team_id,sold_by_team_name,sold_by_team_season_id,soon_available}]}; ?include_all=1 → auch Spieler mit Fantasy-Team, current_team_* dann gesetzt (sonst null); new_on_market=true wenn aktuell vereinslos und entweder während des offenen Transferfensters von einem anderen Team verkauft (sell-Tabelle) oder im direkt vorherigen Fenster soon_available war und jetzt erstmals freigeschaltet ist (jeweils nur für genau ein Fenster); sold_by_team_* (nur beim Verkaufsfall, sonst null) = zuletzt verkaufendes Team; soon_available=true wenn player_in_season.last_updated ≥ Beginn des offenen Transferfensters (Zeile erst seit Fensterbeginn erstellt/geändert) — bleibt in der Antwort enthalten, ist aber bis zum nächsten Fenster nicht bietbar (POST /offer → 409)',
                        'query_params' => ['season_id' => 'UUID der Saison (optional, default: aktive Saison)', 'include_all' => '1 → auch Spieler mit Fantasy-Team einschließen'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_in_season',
                        'description' => 'Neuen player_in_season Eintrag anlegen → {id}; division_id optional — ohne Angabe hergeleitet aus dem aktuellen Verein des Spielers (player_in_club → club_in_season), Fallback auf die Liga-Division; 400 falls auch das nicht auflösbar ist; 409 bei Duplikat (player_id + season_id + division_id) — normalerweise 1 Eintrag je Spieler+Saison, bei einem Divisionswechsel innerhalb der Saison (z.B. Winterwechsel) ein zweiter Eintrag für die neue Division, ohne den alten zu überschreiben — Maintainer+',
                        'body' => ['player_id' => 'UUID', 'season_id' => 'UUID', 'position' => 'GOALKEEPER|DEFENDER|MIDFIELDER|FORWARD', 'price' => 'int (€, 0 < price <= 50.000.000) — optional: leer/null = Mondpreis (noch kein Marktwert, nicht kaufbar), ein anderer Wert → 400', 'division_id' => 'UUID (optional, siehe description)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/player_in_season/:id',
                        'description' => 'Position und/oder Marktwert eines bestehenden Eintrags korrigieren; 404 wenn nicht gefunden — Maintainer+',
                        'path_params' => [':id' => 'UUID des player_in_season-Eintrags'],
                        'body' => ['position' => 'GOALKEEPER|DEFENDER|MIDFIELDER|FORWARD (optional)', 'price' => 'int (€, 0 < price <= 50.000.000, optional; null = zurück auf Mondpreis, Feld weglassen = unverändert)', '_hinweis' => 'mind. eines der beiden Felder erforderlich'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_in_season/preview_csv',
                        'description' => 'CSV parsen (;-getrennt: ID;Vorname;Nachname;Kurzname;Angezeigter Name;Verein;Position;Marktwert;Punkte;Notendurchschnitt) und gegen player (kicker_id) + club (Name, exakt mit Fuzzy-Fallback) abgleichen; division_id ist optional — bei fehlender division_id wird die Spielklasse per Mehrheitsentscheid aus den in der CSV enthaltenen, club_in_season-bekannten Vereinen automatisch erkannt (division_candidates[{division_id,count}] absteigend sortiert, division_auto_detected=true, division_id=null falls kein einziger Club einer Division zugeordnet werden konnte — dann bleiben rows/missing_players leer und der Aufruf muss mit einer explizit gewählten division_id wiederholt werden); erkennt zusätzlich Positions-/Marktwert-Abweichungen bei bestehenden player_in_season-Einträgen, Club-Abweichungen (aktueller player_in_club vs. CSV-Club), ob der gematchte Club laut club_in_season tatsächlich in der (übergebenen oder erkannten) Spielklasse spielt, und Spieler, die aktuell einem Club dieser Spielklasse zugeordnet sind aber in der CSV fehlen (missing_players); gibt {status,season_id,season_start_date,division_id,division_auto_detected,division_candidates,rows[{kicker_id,csv_*,matched_player_id,matched_displayname,matched_club_id,club_logo_uploaded,already_in_season,importable,existing_player_in_season_id,existing_position,existing_price,position_price_mismatch,current_player_in_club_id,current_club_id,current_club_name,current_club_logo_uploaded,club_mismatch,club_confirmed,club_unresolved,club_missing,division_mismatch,price_too_high,duplicate_candidate_player_id,duplicate_candidate_kicker_id,country_id,birth_city,date_of_birth,height_cm,weight_kg,has_current_photo}],missing_players[{player_id,player_in_club_id,displayname,club_id,club_name,club_logo_uploaded}],division_warning,division_mismatch_count,resolved_club_count} zurück; country_id/birth_city/date_of_birth/height_cm/weight_kg = aktuelle Stammdaten des gematchten Spielers (null wenn ungematcht oder Feld leer), has_current_photo = ob für die aktive Saison bereits ein Foto hochgeladen ist (player_in_season.photo_uploaded) — zusammen Grundlage für die Frontend-Unterscheidung "komplett fertig" (zusätzlich alle Stammdaten + Foto vorhanden) vs. "fast fertig" (Saison-Eintrag/Club/Position/Marktwert korrekt, aber mind. ein Stammdatum oder das Foto fehlt); importable ist nur true wenn zusätzlich weder club_mismatch noch club_unresolved noch club_missing noch division_mismatch vorliegt — der Marktwert blockiert nie: csv_price ist normalisiert (leer, 0 oder über 50.000.000 €, z.B. der Platzhalter 999 Mio. des Datenanbieters → null = Mondpreis, moon_price=true, Rohwert in csv_raw_price, price_too_high = Rohwert über 50 Mio.), die Zeile wird dann ohne Marktwert importiert — club_mismatch = expliziter Widerspruch (aktueller player_in_club-Club bekannt und abweichend vom CSV-Club), club_unresolved = CSV-Vereinsname konnte keinem Club zugeordnet werden (kein exakter/eindeutiger Fuzzy-Treffer), club_missing = CSV-Club aufgelöst und Spieler gematcht, aber kein aktueller player_in_club bekannt (blockiert seit Einführung, da /player_in_season/available_players zwingend einen aktuellen player_in_club-Eintrag voraussetzt — ohne ihn wäre der neu angelegte player_in_season-Eintrag auf dem Transfermarkt unsichtbar), division_mismatch = gematchter Club spielt laut club_in_season der aktiven Saison nachweislich in einer anderen Division als der verwendeten (unbekannt/nicht gepflegt blockiert NICHT), price_too_high = CSV-Marktwert > 50.000.000 € (unrealistisch, würde beim Insert ohnehin an der DECIMAL(10,2)-Spaltengrenze scheitern) — alle fünf verhindern player_in_season-Anlage; club_confirmed ist rein informativ (beide Clubs bekannt und identisch); division_warning = true wenn mehr als die Hälfte der aufgelösten CSV-Clubs (division_mismatch_count von resolved_club_count) nicht zur verwendeten Division gehören — relevant v.a. wenn der Client eine von der Erkennung abweichende division_id übergibt; für Zeilen ohne kicker_id-Treffer wird zusätzlich per exaktem Vor-+Nachnamen (nicht Displayname/Kurzname — der ist oft nur der Nachname und würde bei häufigen Nachnamen wie "Gomez" massenhaft falsch anschlagen) nach einem evtl. bereits vorhandenen Spieler unter anderer kicker_id gesucht (duplicate_candidate_*) — Hinweis auf falsche/geänderte kicker_id in der CSV; schreibt nichts — Maintainer+',
                        'body' => ['csv' => 'multipart/form-data Datei', 'division_id' => 'UUID der Spielklasse (optional — ohne wird sie aus der CSV automatisch erkannt)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player_in_season/import_csv',
                        'description' => 'Erstellt player_in_season-Einträge für die aktive Saison aus bestätigten preview_csv-Zeilen; division_id gilt für den gesamten Batch (ein Import bezieht sich immer auf genau eine, in preview_csv bestätigte Division); already_in_season ist division_id-scoped — ein Spieler mit bereits vorhandener Zeile in einer ANDEREN Division dieser Saison (z.B. Winterwechsel) wird nicht blockiert, sondern bekommt eine zweite, divisionsspezifische Zeile; überspringt Zeilen mit bereits vorhandenem player_in_season in dieser Division (reason=already_in_season) oder ungültigen Daten (reason=invalid_row) statt 409/500 zu werfen; price leer, 0 oder über 50.000.000 € wird als Mondpreis (NULL) importiert; gibt {status,season_id,created[{player_id,id}],created_count,skipped[{player_id,reason}]} zurück — Maintainer+',
                        'body' => ['division_id' => 'UUID', 'rows' => '[{player_id, position, price}]'],
                    ],
                ],
            ]),

            new Route('team_lineup', 'TeamLineup', [
                'title' => 'TeamLineup',
                'description' => 'Aufstellung eines Teams für einen Spieltag — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/team_lineup',
                        'description' => 'Aufstellung eines Teams — gibt { matchday, matchdays[], nominated[], bench[], previous_formation, sold_players, invalid } zurück; invalid = weniger als 11 aufgestellt (bei abgeschlossenen Spieltagen die gespeicherte Wertung team_rating.invalid), dann points 0; previous_formation = [TOR,ABW,MIT,STU] der Aufstellung am vorherigen Spieltag, nur bei weniger als 11 aufgestellten und nur wenn dort genau 11 standen (sonst null) — die Webapp setzt die leeren Plätze einer unvollständigen Aufstellung danach (meist fehlt ein verkaufter Spieler), sonst auf die nächste an 4-4-2; sold_players = Namen der Spieler, die am vorherigen Spieltag aufgestellt waren und jetzt fehlen, weil sie nicht mehr im Kader sind (verkauft) — nur wenn alle jetzt Aufgestellten dort auf demselben Platz (position_index) standen, sonst [] (Webapp: "<Name> verkauft" unter dem Hinweis); jeder Spieler enthält u.a. points (dieser Spieltag), season_points (Saison-Gesamtpunkte) und has_rating (bool — ob bereits eine player_rating-Zeile für diesen Spieltag existiert, unabhängig von deren Inhalt (vor dem Anpfiff zählt eine noch leere Zeile ohne Einsatz nicht — Eintragen ist schon 1 Stunde vorher möglich); unterscheidet "ausstehend" von "nicht eingesetzt" im Frontend), is_new (bool — der Spieler gehörte am vorherigen Spieltag noch nicht zum Kader dieses Teams, d.h. kein team_lineup-Eintrag dort; false am ersten Spieltag bzw. ohne Kader am vorherigen; die Aufstellung zeigt bei aufgestellten Spielern dann links neben dem Status ein hochkant gestelltes "Neu", weiß auf Blau); nominated[] sortiert nach Position dann position_index, bench[] nach Position dann season_points DESC dann price DESC; matchday_id optional (default: aktueller Spieltag nach start_date; Auto-Init wenn noch keine Einträge — heilt dabei auch alle übrigen Teams derselben Saison ohne Einträge für diesen Spieltag mit, Lineup vom vorherigen Spieltag 1:1 übernommen, außer ein zuletzt nominierter Spieler hat das Team inzwischen verlassen — dann wird dieses Team übersprungen); bei nicht abgeschlossenem Spieltag werden team_lineup-Einträge von zwischenzeitlich nicht mehr aktiven Spielern (z. B. verkauft) automatisch gelöscht und nicht zurückgegeben, UND eine nicht mehr erreichbare Formation (Sanity-Check, siehe PATCH) automatisch auf Bank zurückgesetzt (nominated=0 für alle) — abgeschlossene Spieltage bleiben unangetastet. Pro (Entitlement lineup_form, siehe Tier): je Spieler zusätzlich form (gewichteter Punkteschnitt der letzten 5 abgeschlossenen Spieltage vor dem angezeigten in Saison + Division der Liga — jüngster × 5, davor × 4 … × 1, geteilt durch die Summe der Gewichte; ohne Bewertung an einem Spieltag = 0 Punkte; am Saisonanfang über die vorhandenen; null ohne abgeschlossenen Spieltag davor) und form_points:[{number,points}] (jüngster zuerst) — `TeamLineupTrait::lineupFormConfig()`; für Betrachter ohne Pro fehlen beide Felder; Webapp: Pille "Ø 7,4" am Spielerfoto auf dem Feld bzw. unter dem Namen auf der Bank, Tooltip mit den Spieltagen. Alternativ: player_id + season_id → [{matchday_number, nominated}] für alle Spieltage eines Spielers',
                        'query_params' => [
                            'team_id' => 'UUID des Teams (erforderlich, außer bei player_id + season_id)',
                            'matchday_id' => 'UUID des Spieltags (optional)',
                            'player_id' => 'UUID des Spielers (kombiniert mit season_id)',
                            'season_id' => 'UUID der Saison (kombiniert mit player_id)',
                        ],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/team_lineup',
                        'description' => 'Aufstellung speichern — nur eigenes Team, nur während Editierfenster (start_date ≤ now < kickoff_date); 422 wenn die resultierende Formation durch keine der 7 gültigen Formationen (343/352/433/442/451/532/541) mehr erreichbar ist (Sanity-Check, z.B. zu viele Spieler auf einer Position) — {status:false, message, formation: {GOALKEEPER,DEFENDER,MIDFIELDER,FORWARD}}',
                        'body' => [
                            'team_id' => 'UUID des Teams',
                            'matchday_id' => 'UUID des Spieltags',
                            'players' => '[{ player_id, nominated: bool, position_index: int|null }]',
                        ],
                    ],
                ],
            ]),

            new Route('player_in_team', 'PlayerInTeam', [
                'title' => 'PlayerInTeam',
                'description' => 'Aktueller Kader eines Fantasy-Teams — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/player_in_team',
                        'description' => 'Alle aktiven Spieler eines Teams (to_matchday_id IS NULL) mit Position, Preis, Saison-Punkten (points, unabhängig vom Team), team_points (nur die Punkte, die der Spieler tatsächlich FÜR dieses Team geholt hat — Summe aus player_rating.points der Spieltage, an denen er im team_lineup dieses Teams nominiert/aufgestellt war), aktuellem Club, is_drafted (bool — Spieler per /league/:id/draft_assign zugelost statt gekauft/ersteigert, erkannt über transaction.reason=\'Draft-Zuweisung: {displayname}\' bei diesem Team, unabhängig vom Matchday — gleiche Erkennung auch im former[]-Kader); ?include_former=1 → {current, former, drafted_squad} — drafted_squad[] enthält ALLE jemals per Zulosung erhaltenen Spieler dieses Teams, die inzwischen abgegangen sind (in_squad=false, gleiche Felder wie former[], inkl. is_drafted=true), unabhängig davon ob/wann sie verkauft wurden — plus alle aktuell noch im Kader stehenden zugelosten Spieler (in_squad=true, gleiche Felder wie current[]); drafted_squad[] ist nach Position/Punkte/Marktwert sortiert (wie current[]/former[]), nicht nach in_squad-Status gruppiert; former[] ist enger gefasst und enthält nur "echte" Abgänge (Spieler, die eine Weile im Kader waren) — ein zugeloster Spieler, dessen Zulosungs-Stint noch am Spieltag 1 selbst (from_matchday_id === to_matchday_id, beides Spieltag 1 der Division/Saison) wieder verkauft wurde, zählt dort NICHT als echter Abgang und wird ausgeschlossen (steht aber trotzdem in drafted_squad[]); hat derselbe Spieler daneben noch einen späteren, separaten Kauf+Verkauf beim selben Team, bleibt er zusätzlich in former[] stehen (kann also in beiden Arrays vorkommen); ?player_id → aktuelles Team oder null; ?player_id + ?season_id → Teamhistorie des Spielers in dieser Saison [{team_id,team_name,color,manager_name,alias,from_matchday_number,to_matchday_number,price_paid,is_drafted}] — price_paid = Kaufpreis (aus transaction ermittelt über team_id+from_matchday_id+Reason-Text; null falls keine passende Transaktion gefunden, z.B. bei sehr alten/manuell angelegten Daten); is_drafted = ob genau dieser Team-Stint per /league/:id/draft_assign zugelost statt gekauft/ersteigert wurde (reason=\'Draft-Zuweisung: {displayname}\')',
                        'query_params' => ['team_id' => 'UUID des Teams (erforderlich)', 'include_former' => '1 → gibt {current, former, drafted_squad} zurück', 'player_id' => 'UUID des Spielers', 'season_id' => 'UUID der Saison — kombiniert mit player_id: gibt Teamhistorie zurück'],
                    ],
                ],
            ]),

            new Route('player', 'Player', [
                'title' => 'Player',
                'description' => 'Spieler mit eingebetteten aktuellen Club- und Saisondaten im Detailabruf',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/player',
                        'description' => 'Alle Spieler mit aggregierten Punkten der Saison; oder aktueller Kader eines Clubs (mit Saisonposition) wenn club_id angegeben',
                        'query_params' => [
                            'country_id' => 'ISO Alpha-2 Code (optional)',
                            'season_id' => 'UUID der Saison (optional, default: aktive Saison)',
                            'club_id' => 'UUID des Clubs — gibt aktuellen Kader zurück (player_in_club.to_date IS NULL) mit season_position',
                        ],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/player/:id',
                        'description' => 'Ein Spieler mit aktuellem Club, Saisondaten und Spieltagsbewertungen; clubs[] enthält je Eintrag zusätzlich die player_in_club-id; seasons[] kann pro Saison mehr als einen Eintrag enthalten (einen je Division, in der der Spieler innerhalb der Saison gespielt hat — normalerweise 1, bei einem Divisionswechsel z.B. Winterwechsel 2. Liga → 1. Liga 2), jeder Eintrag enthält zusätzlich division_id, player_in_season_id (für PATCH /player_in_season/:id) und soon_available (wie /player_in_season/available_players — true nur für die aktive Saison, wenn deren player_in_season-Zeile seit Beginn des gerade offenen Transferfensters erstellt/geändert wurde; ältere Saisons immer false); current_season ist auf die Division des AKTUELLEN Vereins des Spielers eingeschränkt (Fallback: keine Einschränkung, falls kein aktueller Verein auflösbar ist); ratings[] ist auf die Division der anfragenden Liga eingeschränkt (Fallback: höchste deutsche Division) — ein Spieler, der innerhalb einer Saison in mehreren Divisionen gespielt hat, zeigt sonst teils doppelte matchday_number-Werte aus der jeweils anderen Division',
                        'path_params' => [':id' => 'UUID des Spielers'],
                        'query_params' => ['season_id' => 'UUID der Saison (optional, default: aktive Saison)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/player/:id',
                        'description' => 'Stammdaten eines bestehenden Spielers korrigieren — beliebige Kombination aus first_name, last_name, displayname, country_id, birth_city, date_of_birth, height_cm, weight_kg (mind. eines erforderlich); erstellt keine neuen Spieler (dafür weiterhin nur der CSV-Import bzw. POST /player/create); 400 wenn keine Felder oder displayname leer, 409 bei displayname-Duplikat, 404 wenn Spieler nicht gefunden, 422 wenn height_cm/weight_kg <= 0 — Maintainer+',
                        'path_params' => [':id' => 'UUID des Spielers'],
                        'body' => [
                            'first_name'    => 'string (optional)',
                            'last_name'     => 'string (optional)',
                            'displayname'   => 'string (optional, muss UNIQUE sein)',
                            'country_id'    => 'ISO Alpha-2 Code oder null (optional)',
                            'birth_city'    => 'string oder null (optional)',
                            'date_of_birth' => 'YYYY-MM-DD oder null (optional)',
                            'height_cm'     => 'int > 0 oder null (optional)',
                            'weight_kg'     => 'int > 0 oder null (optional)',
                        ],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player/:id/photo',
                        'description' => 'Spielerfoto hochladen (multipart/form-data, Feld "image", PNG; Body-Feld season_id — UUID, sonst 400) — setzt player_in_season.photo_uploaded für diese Saison — Maintainer+; 403 wenn bereits ein Foto für diese Saison existiert und der Aufrufer kein Admin ist (Überschreiben nur Admin)',
                        'path_params' => [':id' => 'UUID des Spielers'],
                        'body' => ['season_id' => 'UUID der Saison'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player/create',
                        'description' => 'Erstellt einen neuen Spieler mit Saison- und optional Club-Zuweisung — gibt {id, displayname} zurück; displayname ist meist identisch zum übergebenen Wert, weicht aber ab, wenn dieser (z.B. CSV-Kurzname, oft nur der Nachname) bereits vergeben ist: automatischer Ausweich-Name "1. Buchstabe Vorname + Nachname" (z.B. "J. Gomez"), 409 wenn selbst dieser Ausweichname schon existiert; division_id ist Pflicht, sofern nicht aus club_id herleitbar — ist club_id angegeben und division_id weggelassen, wird sie aus dessen tatsächlicher Division dieser Saison hergeleitet; sind beide angegeben, müssen sie zusammenpassen (422 bei Widerspruch); ohne club_id UND ohne division_id: 400; price fehlt, 0 oder über 50.000.000 (Platzhalter des Datenanbieters) → Mondpreis (NULL) — Maintainer+',
                        'body' => [
                            'kicker_id'   => 'int — Kicker-ID (z.B. 30669)',
                            'first_name'  => 'string',
                            'last_name'   => 'string',
                            'displayname' => 'string — Wunschname; bei Kollision automatischer Ausweich-Name, siehe description',
                            'season_id'   => 'UUID der Saison',
                            'position'    => 'GOALKEEPER|DEFENDER|MIDFIELDER|FORWARD',
                            'price'       => 'int — Marktwert in € (0 < price <= 50.000.000), optional — fehlt/0/darüber = Mondpreis (NULL)',
                            'division_id' => 'UUID der Division, in der Position/Preis gelten (optional, sofern aus club_id herleitbar — siehe description)',
                            'club_id'     => 'UUID des Clubs (optional) — erstellt player_in_club-Eintrag',
                            'from_date'   => 'DATE YYYY-MM-DD (optional, default: heute) — Vertragsbeginn',
                        ],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/player/create_manual',
                        'description' => 'Notfall-Anlage eines neuen Spielers ohne kicker_id (z.B. wenn der externe CSV-Dienstleister einen Spieler, der am Wochenende gespielt und Punkte geholt hat, noch nicht kennt und der Spieltag sonst nicht mit vollständigen 11 Startern abgeschlossen werden kann) — gibt {id} zurück; kicker_id bleibt NULL, division_id wird serverseitig aus club_id (Pflichtfeld hier) + season_id hergeleitet (422 wenn der Verein laut club_in_season in keiner Division dieser Saison spielt), Marktwert bleibt leer (Mondpreis, NULL — der Spieler wird bewertet, ist aber für keinen Manager kaufbar, bis CSV-Import bzw. PATCH /player_in_season den echten Marktwert setzt); 409 bei displayname-Duplikat — Admin',
                        'body' => [
                            'first_name'  => 'string',
                            'last_name'   => 'string',
                            'displayname' => 'string (muss UNIQUE sein)',
                            'season_id'   => 'UUID der Saison',
                            'position'    => 'GOALKEEPER|DEFENDER|MIDFIELDER|FORWARD',
                            'club_id'     => 'UUID des Clubs — erstellt player_in_club-Eintrag mit from_date=heute; bestimmt zugleich division_id',
                        ],
                    ],
                ],
            ]),

            new Route('player_in_club', 'PlayerInClub', [
                'title' => 'Vereinszuordnung',
                'description' => 'Zuordnung eines Spielers zu einem Verein',
                'endpoints' => [
                    [
                        'method' => 'POST',
                        'path' => '/player_in_club',
                        'description' => 'Fügt einem Spieler einen neuen Vereinseintrag hinzu — gibt {id} zurück; 409 wenn der Spieler bei diesem Verein schon eine offene Zugehörigkeit (to_date NULL) hat und die neue ebenfalls offen wäre (Doppelerfassung) — Maintainer+',
                        'body' => [
                            'player_id' => 'UUID des Spielers',
                            'club_id'   => 'UUID des Vereins',
                            'from_date' => 'DATE YYYY-MM-DD',
                            'on_loan'   => 'bool (optional, default false)',
                        ],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/player_in_club/:id',
                        'description' => 'Aktualisiert einen bestehenden Vereinseintrag — beliebige Kombination aus {club_id, from_date, to_date, on_loan}, mind. eines erforderlich (400 sonst); to_date=null ist explizit erlaubt (öffnet eine beendete Zugehörigkeit wieder); 404 wenn nicht gefunden, 422 wenn resultierendes to_date vor from_date liegt — Maintainer+',
                        'path_params' => [':id' => 'UUID des player_in_club-Eintrags'],
                        'body' => [
                            'club_id'   => 'UUID des Vereins (optional)',
                            'from_date' => 'DATE YYYY-MM-DD (optional)',
                            'to_date'   => 'DATE YYYY-MM-DD | null (optional)',
                            'on_loan'   => 'bool (optional)',
                        ],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/player_in_club/:id',
                        'description' => 'Löscht einen Vereinseintrag; 404 wenn nicht gefunden — Maintainer+',
                        'path_params' => [':id' => 'UUID des player_in_club-Eintrags'],
                    ],
                ],
            ]),

            new Route('watchlist', 'Watchlist', [
                'title' => 'Watchlist',
                'description' => 'Spieler-Beobachtungsliste eines Teams — privat, nur eigenes Team sichtbar',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/watchlist',
                        'description' => 'Beobachtete Spieler des eigenen Teams mit Spieler- und Clubdaten, season_points (Saisonpunkte) sowie aktuellem Fantasy-Team — Auth',
                        'query_params' => ['team_id' => 'UUID des eigenen Teams (erforderlich)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/watchlist',
                        'description' => 'Spieler zur Beobachtungsliste hinzufügen — gibt {id} zurück — Auth',
                        'body' => ['team_id' => 'UUID des eigenen Teams', 'player_id' => 'UUID des Spielers'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/watchlist/:id',
                        'description' => 'Spieler von der Beobachtungsliste entfernen — Auth',
                        'path_params' => [':id' => 'UUID des Watchlist-Eintrags'],
                        'body' => ['team_id' => 'UUID des eigenen Teams'],
                    ],
                ],
            ]),

            new Route('powerranking', 'Powerranking', [
                'title' => 'Powerranking',
                'description' => 'Kicker-Stecktabelle: Manager tippen die Endreihenfolge der Fantasy-Teams der aktiven Saison — Auth; 403 wenn league.powerranking_enabled=false (siehe PATCH /league/:id)',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/powerranking',
                        'description' => 'Vor Anpfiff Spieltag 1: { locked:false, season_id, kickoff_date, my_picks:[{team_id,position}], submitted_count, total_managers } — eigener Tipp, andere Tipps unsichtbar; submitted_count/total_managers = wie viele Manager der Saison bereits (irgend)einen Tipp abgegeben haben von wie vielen insgesamt. Nach Anpfiff Spieltag 1 (oder mit ?preview=1 als Admin): { locked:bool, preview:bool, season_id, kickoff_date, standings:[{team_id,team_name,color,manager_id,manager_name,season_id,total_points,actual_position}], entries:[{manager_id,manager_name,alias,total_deviation,picks:[{team_id,predicted_position,actual_position,deviation}]}] } sortiert nach total_deviation ASC — standings = aktuelle Live-Saisontabelle wie /team_rating/season; actual_position = Standard-Wettkampf-Rang (1224), punktgleiche Teams (z.B. alle 0 Punkte vor Saisonstart) teilen sich denselben Platz statt willkürlich durchnummeriert zu werden; preview=true = Reveal-Ansicht wird nur wegen Admin-Vorschau vor dem eigentlichen Lock gezeigt (locked bleibt false); 403 wenn für die Liga deaktiviert — Auth',
                        'query_params' => ['season_id' => 'UUID der Saison (optional, default: aktive Saison)', 'preview' => '"1" — Admin sieht die Reveal-Ansicht (alle Tipps + Tabelle) schon vor Anpfiff Spieltag 1; für Nicht-Admins wirkungslos'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/powerranking',
                        'description' => 'Eigenen Tipp abgeben/überschreiben (ersetzt alle vorherigen Picks des Managers für diese Saison komplett) — nur vor Anpfiff Spieltag 1; 403 nach Anpfiff oder wenn für die Liga deaktiviert, 422 wenn picks nicht exakt eine 1..N-Permutation aller aktuellen Teams der Saison ist — Auth',
                        'body' => ['season_id' => 'UUID der Saison', 'picks' => '[{team_id: UUID, position: INT (1..Teamanzahl, je einmal)}]'],
                    ],
                ],
            ]),

            new Route('h2h', 'H2H', [
                'title' => 'H2H',
                'description' => 'Head-to-Head Turniermodus — Gruppenphase + K.o.-Runde — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/h2h',
                        'description' => 'Turnier-Übersicht: Gruppen mit Standings + Matches, K.o.-Matches — Auth',
                        'query_params' => ['season_id' => 'UUID (optional, default=aktiv)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h/status',
                        'description' => 'Ob die Liga jemals ein H2H-Turnier generiert hat (beliebige Saison) → {exists} — für die Sichtbarkeit des H2H-Menüpunkts im Frontend — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h/:id',
                        'description' => 'Match-Detail: beide Teams, home_previous_formation/away_previous_formation und home_sold_players/away_sold_players (wie GET /team_lineup previous_formation/sold_players, je Team; Bank auch bei unvollständiger Aufstellung sichtbar), Lineups mit Spieler-Einzelpunkten (inkl. price/season_points je Spieler sowie has_rating — bool, ob bereits eine player_rating-Zeile für diesen Spieltag existiert, unabhängig von deren Inhalt (vor dem Anpfiff zählt eine noch leere Zeile ohne Einsatz nicht — Eintragen ist schon 1 Stunde vorher möglich); unterscheidet analog zu /team_lineup "ausstehend" (kein Rating vorhanden) von "nicht eingesetzt" (Rating vorhanden, aber participation weder starting noch substitute) im Frontend), odds (Pseudo-Quote Heim/Unentschieden/Auswärts aus Marktwert+Saisonpunkten+projizierter Tordifferenz der jeweils aufgestellten Spieler ("Modell-Quote"), zusätzlich an die bisher für dieses Match abgegebenen Tipps angeglichen ("Crowd-Adjustment"), zweistufig und auf max. 70% des Gesamtgewichts gedeckelt: Beteiligungs-Faktor (S-Kurve über den Anteil bereits abgegebener Tipps an den stimmberechtigten Managern — Teams der Saison minus die 2 am Match beteiligten —, Kipppunkt bei 65% Beteiligung: die ersten paar Tipps bewegen so gut wie nichts, danach beschleunigt sich der Effekt) × Einigkeits-Faktor (Herfindahl-Index über die Tipp-Verteilung Heim/Unentschieden/Auswärts, 0 bei Patt, 1 bei Einstimmigkeit — ein knapper Split wie 4:2 bewegt dadurch selbst bei hoher Beteiligung kaum etwas, ein klarer Konsens wie 9:1 dagegen stark), gedeckelt auf max. 70% — die ursprünglichen statistischen Werte behalten so selbst bei völliger Einstimmigkeit mind. 30% Einfluss — der eigene aktive Tipp des anfragenden Managers zählt dabei NICHT mit, sonst könnte er die Quote durch (Um-)Setzen des eigenen Tipps zu seinen Gunsten verschieben und sich anschließend darauf eindecken — keine echten Einsätze, nur Orientierung "wer ist auf dem Papier stärker + was glaubt die Liga"; Unentschieden-Wahrscheinlichkeit bei ausgeglichenen Teams bis zu 35%; enthält eine Buchmacher-Marge von 6%, siehe calculateH2HOdds()), predictions (Tipp-Status, siehe POST /h2h_prediction), head_to_head (alle abgeschlossenen H2H-Matches zwischen genau den beiden Managern dieses Matches, liga- und saisonübergreifend über alle Ligen der Instanz hinweg, absteigend nach kickoff_date, ohne das aktuelle Match selbst) — Auth; odds_breakdown (nur Admin, sonst null — unabhängig vom ?preview-Parameter) enthält zusätzlich model_prob_home/draw/away (reine Modell-Wahrscheinlichkeit vor Crowd-Adjustment), pick_count_home/draw/away (bisherige Tipp-Verteilung), eligible_manager_count, participation_share/participation_weight (Beteiligungs-Faktor) und conviction/crowd_weight (Einigkeits-Faktor bzw. finales Produkt aus beiden Faktoren); predictions enthält vor Anpfiff zusätzlich is_current_matchday (bool, nur bei true ist Tippen möglich, bei zukünftigen Spieltagen bleibt die Tipp-Karte im Frontend komplett unsichtbar) und is_own_match (bool, true wenn der eingeloggte Manager eines der beiden Teams führt — Tippen dann ebenfalls nicht möglich, da sonst über die eigene Aufstellung manipulierbar), sowie submitted_count (Anzahl bereits abgegebener Tipps für dieses Match, ohne die Tipps selbst preiszugeben), my_stake (eigener aktueller Einsatz in Lukaten für dieses Match, null ohne Einsatz) und budget (Stand des Lukaten-Kontos des eingeloggten Managers, siehe /lukaten) sowie max_payout (Obergrenze für Einsatz × Quote eines Tipps, null = keine); nach Anpfiff enthalten predictions.entries[] (bzw. preview_entries[]) je Eintrag zusätzlich stake (Einsatz in Lukaten, null ohne), payout (stake*odds, nur bei result=won) und result (open/won/lost) — Grundlage für das 3-Spalten-Layout (1/X/2 mit Manager-Fotos je Tipper) auf der Match-Detailseite; ?preview=1 (nur Admin) liefert predictions.preview_entries testweise schon vor Anpfiff mit, ohne locked/my_pick zu verändern',
                        'query_params' => ['preview' => '"1" — Admin-Vorschau der Tipp-Auswertung vor Anpfiff (optional)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h',
                        'description' => 'Match anlegen → {id} — Admin',
                        'body' => ['season_id' => 'UUID', 'phase' => 'group|quarterfinal|semifinal|final', 'leg' => '1|2', 'home_team_id' => 'UUID', 'away_team_id' => 'UUID', 'matchday_id' => 'UUID', 'group_id' => 'UUID (optional)', 'sort_index' => 'INT (optional)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/h2h/:id',
                        'description' => 'Match aktualisieren — Admin',
                        'body' => ['home_team_id' => 'UUID (optional)', 'away_team_id' => 'UUID (optional)', 'matchday_id' => 'UUID (optional)', 'group_id' => 'UUID (optional)', 'sort_index' => 'INT (optional)'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/h2h/:id',
                        'description' => 'Match löschen — Admin',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h/generate',
                        'description' => 'H2H-Gruppenphase nach festem Template generieren, abhängig von der Team-Zahl der Saison (nur 9 oder 12 Teams unterstützt): 12 Teams → 4 Gruppen à 3, 24 Matches; 9 Teams → 3 Gruppen à 3, 18 Matches; je Snake-Seeding nach Vorjahresrang, auf Spieltage 1–18 der Division der Liga (Fallback: höchste deutsche Division, falls keine gesetzt); 400 wenn dort Spieltage 1–18 fehlen → {status,groups,matches}; sendet allgemeine Gruppen-Notification + individuelle Spiele-Notification an alle Manager — Admin',
                        'body' => ['league_id' => 'UUID', 'season_id' => 'UUID'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h/draw_quarterfinals',
                        'description' => 'Viertelfinale auslosen aus Gruppenständen (nur 12-Team-Format mit 4 Gruppen; Bed.: Spieltag 18 der Liga-Division abgeschlossen, Spieltage 20–27 dort vorhanden) → {matches:8}; sendet Notification an alle Manager — Admin',
                        'body' => ['league_id' => 'UUID', 'season_id' => 'UUID'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h/draw_semifinals',
                        'description' => 'Halbfinale auslosen; 12-Team-Format (4 Gruppen): aus VF-Siegern (Aggregat-Tore, Tiebreaker: Gesamtpunkte; Bed.: Spieltag 27 der Liga-Division abgeschlossen); 9-Team-Format (3 Gruppen): direkt aus Gruppenständen (3 Gruppensieger + bester Gruppenzweiter nach Punkten/Tordifferenz/Toren, Bed.: Spieltag 18 der Liga-Division abgeschlossen); Spieltage 29–32 müssen dort vorhanden sein → {matches:4}; sendet Notification an alle Manager — Admin',
                        'body' => ['league_id' => 'UUID', 'season_id' => 'UUID'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h/draw_final',
                        'description' => 'Finale auslosen aus HF-Siegern (Aggregat-Tore, Tiebreaker: Gesamtpunkte; Bed.: Spieltag 32 der Liga-Division abgeschlossen, Spieltag 34 dort vorhanden) → {matches:1} — Admin',
                        'body' => ['league_id' => 'UUID', 'season_id' => 'UUID'],
                    ],
                ],
            ]),

            new Route('h2h_group', 'H2HGroup', [
                'title' => 'H2H Group',
                'description' => 'H2H-Gruppen verwalten — Admin',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/h2h_group',
                        'description' => 'Alle Gruppen der Saison mit Team-IDs — Auth',
                        'query_params' => ['season_id' => 'UUID (optional, default=aktiv)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h_group',
                        'description' => 'Gruppe anlegen → {id} — Admin',
                        'body' => ['season_id' => 'UUID', 'name' => 'string', 'sort_index' => 'INT (optional)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/h2h_group/:id',
                        'description' => 'Gruppe aktualisieren; teams[] ersetzt alle Zuordnungen — Admin',
                        'body' => ['name' => 'string (optional)', 'sort_index' => 'INT (optional)', 'teams' => '[team_id,...] (optional)'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/h2h_group/:id',
                        'description' => 'Gruppe + Team-Zuordnungen löschen, Matches behalten (group_id → NULL) — Admin',
                    ],
                ],
            ]),

            new Route('h2h_prediction', 'H2HPrediction', [
                'title' => 'H2H Prediction',
                'description' => 'Tipp eines Managers auf ein H2H-Match (Sieger/Unentschieden) — bis Anpfiff der Matchday privat/änderbar, danach für alle sichtbar (siehe GET /h2h/:id → predictions) — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/h2h_prediction/mine',
                        'description' => 'Alle eigenen Tipps über alle Saisons/Matches hinweg, fürs Wettbüro — je Tipp Partie (Teams), Endergebnis (home_goals/away_goals, null solange unentschieden/noch nicht gespielt; bei bereits angepfiffenem, noch nicht abgeschlossenem Spieltag live aus player_rating x team_lineup geschätzt), live (bool, Spieltag angepfiffen aber noch nicht abgeschlossen — fürs gelb hervorgehobene Live-Ergebnis analog /liga/h2h), eigener pick, odds-Snapshot, stake (Einsatz in Lukaten, null wenn ohne Einsatz getippt), payout (voller Rückzahlungsbetrag stake*odds bei result=won, sonst null) und result (open/won/lost); absteigend nach Anpfiff sortiert (neueste zuerst) — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h_prediction/standings',
                        'description' => 'Alle Manager, die bereits mindestens einen ausgewerteten H2H-Tipp haben (result won/lost, offene zählen nicht), mit wins (Anzahl result=won) und won_matches ([{match_id,season_id,home_team_id,home_team_name,home_color,away_team_id,away_team_name,away_color,home_goals,away_goals,pick,odds}] je Sieg, für Reward-Icon-Tooltips im Frontend: Logos via home_team_id/away_team_id+season_id, Endergebnis via home_goals/away_goals) — fürs Wettbüro; absteigend nach wins sortiert — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h_prediction/available',
                        'description' => 'Aktuell bebettbare H2H-Matches der aktiven Saison (aktueller Spieltag, beide Teams haben eine vollständige gültige Aufstellung mit 11 nominierten Spielern, Manager führt keines der beiden Teams selbst und hat noch nicht getippt) — home_team/away_team/odds identisch zu GET /h2h/:id — fürs Wettbüro, dort mit derselben Quoten+Buttons-UI wie die H2H-Match-Detailseite — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h_prediction/budget',
                        'description' => 'Lukaten-Guthaben des eingeloggten Managers fürs Tippen → {budget, max_payout}: budget = Stand des Lukaten-Kontos (siehe /lukaten: ein Konto je Manager, nicht je Liga oder Saison; alle gesetzten Einsätze sind abgezogen, auch offene), max_payout = Obergrenze für die mögliche Auszahlung eines Tipps (Einsatz × Quote), null = keine — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/h2h_prediction/budget_standings',
                        'description' => 'Tipp-Saldo der aktiven Saison in dieser Liga (Bestico) → [{manager_id,kind,manager_name,alias,stakes,payouts,saldo}] (kind = manager|bank), absteigend nach saldo — je Manager mit mindestens einem Einsatz: stakes = Summe der Einsätze, payouts = Summe Einsatz×Quote der gewonnenen Tipps, saldo = payouts − stakes. Bewusst kein Kontostand: wie viele Lukaten jemand insgesamt hat, zeigen nur sein eigenes Konto und GET /lukaten/overview. Es zählen nur Einsätze auf bereits angepfiffene Matches (offene Tipps sind noch änderbar und für andere geheim); zusätzlich eine synthetische "Bank"-Zeile (manager_id und alias null) als Gegenseite aller Wetten: stakes = alle Einsätze, payouts = alle Auszahlungen, saldo = stakes − payouts — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/h2h_prediction',
                        'description' => 'Tipp setzen/ändern (Upsert, beliebig oft bis Anpfiff). Die Quote legt der Server fest: gespeichert wird, was er in diesem Moment für den Pick berechnet (dieselbe wie GET /h2h/:id → odds; ein mitgeschicktes odds wird ignoriert — Einsatz × Quote ist die Auszahlung in Lukaten). Sie kann sich bis Anpfiff noch ändern, gespeichert bleibt der Stand bei der Abgabe; gibt {status, odds, budget} zurück (gespeicherte Quote, Stand des Lukaten-Kontos danach); 404 wenn Match nicht gefunden, 403 wenn Anpfiff der zugehörigen Matchday bereits erfolgt ist, die Matchday nicht die aktuelle ist (kleinste noch nicht abgeschlossene number in Saison+Division), der Manager eines der beiden beteiligten Teams selbst führt (Quote sonst über die eigene Aufstellung manipulierbar) oder noch nicht beide Teams eine vollständige Aufstellung haben, 409 wenn ein Einsatz gesetzt ist, es aber keine Quote gibt, oder während gerade eine andere Lukaten-Buchung desselben Managers läuft (Lock nicht binnen 5 s), 422 wenn stake < 1 ist, das Guthaben übersteigt (eigener bestehender Einsatz auf dasselbe Match zählt dabei nicht mit) oder stake × Quote über der Gewinn-Obergrenze max_payout liegt — Auth',
                        'body' => ['match_id' => 'UUID des H2H-Matches', 'pick' => 'home|draw|away', 'stake' => 'INT (optional) — Einsatz in Lukaten, min 1, max Stand des Lukaten-Kontos (422 bei Verstoß); null lässt den Tipp ohne Einsatz zu'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/h2h_prediction/:id',
                        'description' => 'Eigenen Tipp wieder entfernen (:id = UUID des H2H-Matches, nicht die Tipp-Zeile selbst) — nur bis Anpfiff, danach wie POST gesperrt (403); 404 wenn Match nicht gefunden; idempotent, kein Fehler wenn ohnehin kein eigener Tipp vorhanden war; ein evtl. gesetzter Einsatz wird automatisch freigegeben — Response wie bei POST {status, budget} — Auth',
                        'path_params' => [':id' => 'UUID des H2H-Matches'],
                    ],
                ],
            ]),

            new Route('noten', 'Noten', [
                'title' => 'Noten',
                'description' => 'Öffentliche Noten-Übersicht (/noten-Seite im Frontend) — kein Login nötig',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/noten',
                        'description' => 'Noten + Punkte aller Spieler der 1. Bundesliga (level=1, country=DE — fest, unabhängig von einer evtl. konfigurierten Liga-Division) für einen Spieltag der aktiven Saison → {season_id, matchdays:[{id,number,start_date,kickoff_date}], matchday:{id,number,start_date,kickoff_date}|null, clubs:[{id,name,short_name,logo_uploaded,players:[{id,displayname,position,grade,points,participation,own,sds,goals,assists,clean_sheet,red_card,yellow_red_card}]}]}; bewusst kein Foto-Feld — Spielerbilder werden auf dieser Guest-Seite nie ausgespielt; own = Spieler steht im aktiven Kader des eingeloggten Managers (dessen Team der aktiven Saison in der zum JWT gehörigen Liga-DB) — bei mitgeschicktem, gültigem Token wird dieser optional dekodiert (Guest-Endpunkt, siehe guard.php); ohne Token/für Gäste immer false; matchdays enthält nur Spieltage ab 1 Stunde vor dem Anpfiff (kickoff_date <= now + 1 h — ab dann wird eingetragen, ratingsUnlockMinutes()); ohne matchday_id wird automatisch der letzte angepfiffene Spieltag gewählt; players nur mit participation starting/substitute, sortiert nach participation (starting vor substitute), dann Position (TOR/ABW/MIT/STU), dann player_in_season.price absteigend; clubs sortiert nach Tabellenplatz der Vorsaison (club_in_season.position, unplatzierte ans Ende); matchday=null (clubs=[]) falls in der aktiven Saison noch kein Spieltag angepfiffen wurde — Guest',
                        'query_params' => ['matchday_id' => 'UUID des Spieltags (optional) — Default: letzter angepfiffener Spieltag'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/noten/track',
                        'description' => 'Anonymes Aufruf-Tracking der Gast-Seite (noten_guest_visit) — anon_id nur nach Zustimmung im Consent-Banner vom Client gesetzt (localStorage); ohne anon_id wird ohne Wiedererkennungs-ID getrackt (reiner, nicht verknüpfbarer Seitenaufruf-Zähler, daher ohne Einwilligung nach § 25 TDDDG zulässig) — mit anon_id wird wie bei manager_session die jüngste offene Zeile der letzten 2 Minuten verlängert statt eine neue angelegt — Guest',
                        'body' => ['anon_id' => 'optional: UUID aus localStorage, nur nach Consent gesetzt'],
                    ],
                ],
            ]),

            new Route('sticker', 'Sticker', [
                'title' => 'Sticker ("Die Klebrigsten")',
                'description' => 'Sticker-Album-Feature: ein globales Album je Manager + Saison, aktiv für Manager in mind. einer Liga mit league.sticker_enabled. Packs aus drei Quellen (tägliches Pack beim App-Öffnen, Punkte-Meilensteine je Team, Spieltagsbester) — Karten werden erst beim Öffnen serverseitig gewürfelt (Gewicht = Marktwert^-α, garantiert neu: bei Meilenstein-/Spieltagsbester-Packs alle Karten, beim Tages-Pack keine, sonst die 1., Holo Silber/Gold je Karte). Regeln (Packgrößen, Meilenstein-Intervall, α, Holo-Chancen) vorerst als Variablen in StickerPackTrait::stickerConfig(). Vergabe erst, wenn das Album der Saison eingefroren ist (POST /sticker/album/sync); der Abgleich holt zurückliegende Meilensteine und Spieltagssiege der Saison nach (Tages-Packs nicht).',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/sticker/album',
                        'description' => 'Eingefrorenes Album der aktiven Saison (Tabelle sticker) im selben Format wie /sticker/album_preview; players[].price = eingefrorener Gewichtungs-Marktwert, clubs[].sticker_price = Gewichtungs-Marktwert der Vereins-Sticker (Wappen/Stadion); clubs=[] solange das Album noch nicht eingefroren wurde — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/me',
                        'description' => 'Eigener Album-Status → {enabled, album_ready, season_id, streak:{days,every} (laufende Online-Serie: Tage in Folge mit Tages-Pack, heute eingeschlossen; every = Streak-Pack alle so viele Tage — Anzeige mit Flamme in der Topbar), packs:[{id,source,size,created_at,league_name,announced,milestone_points,matchday_number,shop_offer,pack_kind,club_id}], collection:[{key,count,silver,gold,first_at,locked}], ignored_days}; pack_kind = Pack-Art bei Shop-Packs (normal|big|club|special, bestimmt Design + Inhalt; null bei älteren Käufen/anderen Quellen); locked = davon aus noch unbezahlten Euro-Käufen (bis zur Bestätigung nicht tauschbar); enabled = Manager spielt in mind. einer Liga mit sticker_enabled; vergibt beim Aufruf idempotent das tägliche Pack (source_key daily:YYYY-MM-DD nach deutscher Zeit, "App öffnen" — Frontend ruft das beim App-Start und bei Datumswechsel ab); packs = ungeöffnete Packs der aktiven Saison (milestone_points = erreichte Punkte-Schwelle bei Meilenstein-Packs, matchday_number = Spieltag bei Spieltagsbester-Packs, sonst null; announced = bereits groß angekündigt, siehe PATCH /sticker/pack/announced) (source daily|milestone|matchday_best|admin|shop|birthday|christmas|streak|kegeln, league_name bei Meilenstein/Spieltagsbester); vergibt außerdem idempotent die Sonder-Packs: birthday:{Jahr} wenn der jüngste Geburtstag (manager.date_of_birth, 29.2. → 28.2.) heute oder früher liegt, innerhalb der aktiven Saison (ab season.start_date) und ab birthday_since (Einführung) — wer an dem Tag nicht online war, bekommt es beim nächsten Abruf derselben Saison (Geburtstage vor dem Einfrieren des Albums am 1.9. werden danach nachgeholt), nach dem Saisonwechsel verfällt es; christmas:{Jahr} nur bei Abruf vom 24. bis 26.12. (deutsche Zeit); sowie das Streak-Pack streak:{Datum} (je volle 7 Tage einer ununterbrochenen Online-Serie eins, am 7., 14., 21. … Tag der Serie, Datum = dieser Tag; online = Tages-Pack an dem Tag, die Serie endet mit dem ersten Tag ohne; gezählt ab Serienbeginn, nicht ab Vergabe — fehlt das Pack des jüngsten erreichten 7er-Tags der laufenden Serie (schon vor Einführung begonnen), wird es beim nächsten Abruf nachgereicht, höchstens eins — ältere 7er-Tage nicht; kein Streak-Pack ohne Interesse: seit Beginn dieser 7 Tage muss mindestens ein Pack (egal welches) geöffnet worden sein, sonst wird es erst nachgereicht, sobald er eins öffnet (solange die Serie läuft und der nächste 7er-Tag nicht erreicht ist); 3 Sticker, 1. garantiert neu; streak_days/streak_pack_size); Kegel-Pack kegeln:{Datum}:{player_id} (jährliche Aktion am Kegel-Tag, stickerConfig() → kegeln → dates = wachsende Liste der Kegel-Tage, je Jahr ein Datum anhängen): wer am Kegel-Tag ab 06:00 bis zum Folgetag 03:00 (deutsche Zeit, from_time/until_time — der Tag + die Nacht danach) die Seite aufruft und aktives Mitglied der Liga die-bestesten (mit Album und Team in der aktiven Saison) ist, bekommt je Kegel-Tag einmal ein Pack mit genau 1 Sticker — dem Spieler seines aktuellen Kaders mit den meisten Punkten für sein Team (nur aufgestellt und nur abgeschlossene Spieltage der Saison; ohne Sticker im Album → der nächste; Gleichstand → höherer Sticker-Marktwert), festgelegt bei der Vergabe; die Karte ist immer Holo in der Variante stickerConfig() → kegeln.holo (festive = Holo Kegeln (Bier als Grund — goldenes Bier mit Blasen, Schaum oben — unter der Facetten-Folie), einmalige Variante nur aus diesem Pack; silver/gold möglich); ohne Migration 2026-12-04_sticker_pack_kegeln.sql kein Kegel-Pack; collection[].festive = Anzahl Holo Kegeln (Bier als Grund — goldenes Bier mit Blasen, Schaum oben — unter der Facetten-Folie); Größe/garantiert neu in StickerPackTrait::stickerConfig() (vorläufig 5/2), ohne Migration 2026-09-29_sticker_pack_special.sql keine Sonder-Packs; collection je gezogenem Sticker (key = player_id bzw. {club_id}-logo / {club_id}-stadium, count inkl. Doppelter, silver/gold = Holo-Anzahlen, first_at = erster Zug); packs/collection leer solange !enabled oder !album_ready; ignored_days = an wie vielen verschiedenen Tagen angekündigte Packs ungeöffnet weggeklickt wurden, gezählt seit dem zuletzt geöffneten Pack (Desinteresse-Signal: ab 3 bietet die Einblendung "Nicht mehr anzeigen" an); trades_incoming = offene Tauschangebote an mich (Badge der Tauschbörse); sale = Sale im Shop (Nacht- oder Weihnachts-Sale, kind) wie GET /sticker/shop → sale (nur mit eingefrorenem Album) — die Webapp blendet damit einmalig das Banner "Peitschig" bzw. das Weihnachts-Banner ein — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/history',
                        'description' => 'Verlauf der Sammlungen der aktiven Saison für den Vergleich auf /klebrigsten/simulation → {season_id, total (Sticker im Album), today, leagues:[{id,slug,name}] (Ligen mit Album), managers:[{manager_id,manager_name,league_ids (Ligen mit Album, in denen er aktiv ist),days:[{date,pack,shop,trade}]}]} — dieselben Manager wie GET /sticker/collectors (nach Name); days = je Tag, wie viele Sticker erstmals in die Sammlung kamen (frühestes Exemplar, das der Manager heute noch hat), aufgeteilt nach Herkunft dieses Exemplars: pack (Tages-/Event-Packs), shop (gekauftes Pack, Lukaten oder Euro), trade (eingetauscht); nur Tage mit Zugängen, aufsteigend; managers=[] solange das Album nicht eingefroren ist — Maintainer+',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/collectors',
                        'description' => 'Sammler-Rangliste der aktiven Saison: alle aktiven Manager mit Album (aktiv in mind. einer Liga mit sticker_enabled) → {season_id, total (Sticker im Album), collectors:[{manager_id,manager_name,have (verschiedene Sticker),pulled (alle gezogenen Karten inkl. Doppelter),silver,gold,trade_get,trade_give,unopened?,unopened_types?,packs?}]}, sortiert nach have absteigend, dann Name; trade_get = Doppelte dieses Sammlers, die dem eingeloggten Manager fehlen, trade_give = Doppelte des eingeloggten Managers, die diesem Sammler fehlen (beim eigenen Eintrag 0); unopened = Anzahl ungeöffneter Packs der aktiven Saison, unopened_types = [{type,count}] dieselben Packs nach Art (Shop-Packs: pack_kind normal|big|club|special, sonst source daily|milestone|matchday_best|admin), häufigste zuerst, packs = [{type,total,opened,cards}] (cards = aus den geöffneten Packs gezogene Karten) alle erhaltenen Packs der Saison je Art und davon geöffnete — alle drei nur für Admins enthalten (Indikator + Tooltip links, Chips "geöffnet/erhalten" rechts in der Klebebande); collectors=[] solange das Album nicht eingefroren ist — Auth',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/kegeln_preview',
                        'description' => 'Vorschau des Kegel-Packs für den UI-Test (/verwaltung/ui-tests → Sticker-Packs): je aktivem Mitglied der Kegel-Liga (stickerConfig() → kegeln.league) die Karte, die es jetzt bekäme — gleiche Berechnung wie die Vergabe bei GET /sticker/me → {season_id, league, holo (Variante aus der Konfiguration), managers:[{manager_id,manager_name,player_id (null = kein Team/kein Spieler mit Sticker),received (Kegel-Pack schon bekommen — dann der Spieler daraus)}]} nach Name; schreibt nichts; managers=[] ohne Album/Liga — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/trade',
                        'description' => 'Tauschbörse: eigene Tauschangebote der aktiven Saison → {available (Tabellen vorhanden), incoming:[…offen an mich], outgoing:[…offen von mir], history:[…alle abgeschlossenen der Saison, neueste zuerst], stats:{trades,partners,received,given} (Bilanz der Saison: angenommene Tausche, mit wie vielen Managern, Sticker bekommen/abgegeben), by_partner:[{manager_id,offers,accepted,received,given}] (je Tauschpartner der Saison: Angebote in beide Richtungen, davon angenommen, Sticker bekommen/abgegeben)} je {id,status (pending|accepted|declined|cancelled|void),direction (incoming|outgoing),partner{manager_id,manager_name},give:[sticker_key] (was ich abgebe),get:[sticker_key] (was ich bekomme),created_at,responded_at}; offene Angebote, bei denen ein Sticker inzwischen kein Doppelter mehr ist, werden dabei auf void (hinfällig) gesetzt — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/sticker/trade',
                        'description' => 'Tauschangebot machen: eigene Doppelte (give) gegen Doppelte des anderen (get) — nur Doppelte (das letzte Exemplar bleibt immer im Album), je Seite 1–10 Sticker, max. 20 offene eigene Angebote, keine Reservierung; genau dasselbe Angebot (gleiche Sticker auf beiden Seiten) an denselben Manager geht in der Saison nur einmal: wurde es abgelehnt, nie wieder, ist es noch offen, nicht doppelt → {status, id}; benachrichtigt den Empfänger (Einstellung sticker_trade); 400 fehlende Felder/leere Seite, 404 Empfänger ohne Album, 409 kein Doppelter / zu viele offene / dasselbe Angebot schon abgelehnt oder offen / Album fehlt / Tabellen fehlen, 422 unbekannter Sticker, zu viele Sticker oder Tausch mit sich selbst — Auth',
                        'body' => ['to_manager_id' => 'UUID des Tauschpartners', 'give' => 'Array eigener sticker_keys (Doppelte)', 'get' => 'Array sticker_keys des Partners (seine Doppelten)'],
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/sticker/trade/:id',
                        'description' => 'Empfänger nimmt an (accept: alle Karten wechseln in einer Transaktion den Besitzer — je Sticker wird eine normale Karte vor einer Holo abgegeben, Gold zuletzt; sticker_pull.manager_id = neuer Besitzer, trade_id gesetzt) oder lehnt ab (decline); ist beim Annehmen ein Sticker kein Doppelter mehr → 409 und das Angebot wird void; benachrichtigt den Anbieter; 404 fremd/unbekannt, 409 nicht mehr offen — Auth',
                        'body' => ['action' => 'accept|decline'],
                        'path_params' => [':id' => 'UUID des Tauschangebots'],
                    ],
                    [
                        'method' => 'DELETE',
                        'path' => '/sticker/trade/:id',
                        'description' => 'Eigenes offenes Tauschangebot zurückziehen (status cancelled); 404 fremd/unbekannt, 409 nicht mehr offen — Auth',
                        'path_params' => [':id' => 'UUID des Tauschangebots'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/collection/:manager_id',
                        'description' => 'Sammlung eines anderen Managers (nur ansehen) → {manager_id, manager_name, season_id, collection:[{key,count,silver,gold,first_at}]} (Format wie /sticker/me); 404 wenn der Manager kein Album hat — Auth',
                        'path_params' => [':manager_id' => 'UUID des Managers'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/shop',
                        'description' => 'Shop (Lukaten gegen Packs) → {budget:float|null, lukaten_available, prices:{offer_key: Lukaten}, regular_prices:{offer_key: Lukaten}, eur, sale} — prices = was jetzt bezahlt wird (im Sale rabattiert — StickerShopTrait::stickerSaleConfig(): Nacht-Sale "Peitschig" in den Nächten Fr→Sa und Sa→So von 2 bis 3 Uhr deutscher Zeit −10 % auf Lukaten-Pack-Preise, −20 % auf Euro-Pack-Angebote; Weihnachts-Sale vom 24.12. 0 Uhr bis 27.12. 0 Uhr −16 % auf beides, geht dem Nacht-Sale vor; gerundet auf ganze Lukaten bzw. Cent, die Lukaten-Bündel auf /lukaten sind ausgenommen), regular_prices = ohne Sale; eur zusätzlich prices/regular_prices {offer_key: Cent} ebenso; sale = {kind (night|christmas), active, starts_at, ends_at (ISO 8601 mit Zeitzone: laufendes bzw. nächstes Fenster — läuft der Weihnachts-Sale, immer er, sonst das als nächstes beginnende), lukaten_pct, eur_pct} — POST /sticker/shop/buy und /buy_eur berechnen zum Zeitpunkt des Kaufs denselben Preis; budget = Stand des Lukaten-Kontos (siehe /lukaten; null ohne Liga mit Sticker-Album oder ohne Kontobuch, dann lukaten_available false); eur = {available (Migration migrate_sticker_shop_eur.sql eingespielt), paypal_me, starter_available (Starter noch nicht gekauft), pending:[{id,offer_key,amount_cents,code,created_at,paypal_url}] (eigene, noch nicht bestätigte Euro-Käufe von Packs zum Bezahlen — Lukaten-Käufe stehen unter GET /lukaten/account)} — Auth',
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/sticker/shop/buy_eur',
                        'description' => 'Euro-Angebot kaufen (Preise serverseitig in StickerShopEurTrait::stickerShopEurOffers(): Kombinationen aus den festen Pack-Arten, siehe POST /sticker/shop/buy: e-starter 1,99 € 10 normal, einmal pro Saison; e-handful 2,99 € 5 normal; e-stack 4,99 € 4 normal + 3 big; e-crate 6,99 € 3 normal + 3 big + 1 special + 1 club; e-club 2,99 € 1 club; e-special 1,99 € 1 special; club_id nötig, sobald ein Vereins-Pack enthalten ist) — ohne Zahlungs-API: legt sticker_eur_purchase (pending, Kauf-Code DK-XXXX) und die Packs sofort an (sticker_pack source=shop, pack_kind, eur_purchase_id), bezahlt wird danach per PayPal.me (paypal_url mit Betrag, Code als Nachricht); bis ein Admin bestätigt, sind Karten aus diesen Packs nicht tauschbar; Mail + In-App-Benachrichtigung an alle Admins → {status, purchase_id, code, amount_cents, paypal_url, packs}; 400 ohne offer_key, 409 Tabellen fehlen / kein Album / Starter schon gekauft / bereits ein offener Euro-Kauf, 422 unbekanntes Angebot oder Verein fehlt/ungültig — Auth',
                        'body' => ['offer_key' => 'e-starter|e-handful|e-stack|e-crate|e-club|e-special', 'club_id' => 'UUID des Vereins (nur e-club, e-crate)'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/shop/purchases',
                        'description' => 'Alle Euro-Käufe der aktiven Saison (offene zuerst) → {available, purchases:[{id,manager_id,manager_name,offer_key,offer_name,lukaten,amount_cents,code,status (pending|paid|cancelled),created_at,handled_at,handled_by_name,packs_total,packs_opened}]} — auch Lukaten-Käufe (POST /lukaten/buy_eur): dann lukaten = gutgeschriebene Lukaten (sonst null) und packs_total 0 — Admin',
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/shop/lukaten',
                        'description' => 'Alle Pack-Käufe gegen Lukaten in der aktiven Saison (neueste zuerst; final, keine Bestätigung/kein Storno) → {purchases:[{pack_id,manager_id,manager_name,offer_key,pack_kind,offer_name,club_id,club_name,price,booked,league_name,created_at,opened}], total} — maßgeblich sind die Buchungen: das Kontobuch (lukaten_transaction, source pack) und, für Käufe vor der Umstellung aufs Lukaten-Konto, sticker_shop_purchase aller Liga-DBs (league_name = Liga, aus der damals bezahlt wurde, sonst null); Details (Pack-Art, Verein, geöffnet) aus sticker_pack; Shop-Packs (source_key shop:l-…) ohne Buchung erscheinen mit booked=false, price=null und zählen nicht zu total — Admin',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/sticker/shop/purchases/:id',
                        'description' => 'Euro-Kauf bearbeiten: confirm = Zahlung eingegangen (paid, Karten werden tauschbar), cancel = storniert (Packs + daraus gezogene Karten werden gelöscht; da Tauschen bis dahin gesperrt war, trifft das niemand anderen — bei einem Lukaten-Kauf werden stattdessen die Lukaten wieder abgebucht, Buchung eur_cancel:{purchase_id}); benachrichtigt den Käufer; 404 unbekannt, 409 nicht mehr offen — Admin',
                        'body' => ['action' => 'confirm|cancel'],
                        'path_params' => [':id' => 'UUID des Euro-Kaufs'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/sticker/shop/buy',
                        'description' => 'Lukaten-Angebot kaufen (je eine feste Pack-Art aus StickerShopTrait::stickerPackKinds(), Grundpreise in LukatenAccountTrait::lukatenAccountConfig() → pack_prices (es gilt Grundpreis × Faktor der Preisstufe des Tags, siehe GET /lukaten/overview → price_level): l-small = normal 100 Lukaten/3 Sticker/keiner garantiert neu, l-big = big 200/7/1, l-club = club 500/5/alle neu nur aus club_id, l-special = special 300/3/1 neu + mind. 1 Holo) — bezahlt vom Lukaten-Konto des Managers (siehe /lukaten): Pack (sticker_pack source=shop, pack_kind, league_id null, club_id/guaranteed_new/holo_min je Pack-Art) und Buchung (lukaten_transaction, source pack, Schlüssel pack:{pack_id}) entstehen in einer Transaktion, Named Lock je Manager gegen doppeltes Ausgeben (derselbe wie beim Tipp-Einsatz); das Pack landet ungeöffnet im Album und wird wie jedes neue Pack groß angekündigt; E-Mail an alle Admins mit E-Mail + In-App-Benachrichtigung an alle Admins (Absender = Käufer) → {status, pack_id, budget (Kontostand danach)}; 400 ohne offer_key, 409 keine Liga mit Album / Album fehlt / Kontobuch oder Shop-Tabellen fehlen (Migrationen) oder während gerade eine andere Lukaten-Buchung desselben Managers läuft (Lock nicht binnen 5 s), 422 unbekanntes Angebot, kein/ungültiger Verein beim Vereins-Pack oder nicht genug Lukaten — Auth',
                        'body' => ['offer_key' => 'l-small|l-big|l-club|l-special', 'club_id' => 'UUID des Vereins (nur l-club)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/sticker/album/sync',
                        'description' => 'Friert das Album der aktiven Saison ein bzw. ergänzt es (Grundlage: /sticker/album_preview): fehlende Spieler (z.B. Foto erst später hochgeladen) und Vereins-Sticker werden hinzugefügt, bestehende nie geändert oder gelöscht — Seltenheit bleibt stabil, gesammelte Karten bleiben gültig; danach werden in allen Ligen mit sticker_enabled die bisher erreichten Punkte-Meilensteine und Spieltagssiege der Saison rückwirkend als Packs vergeben (gleiche source_keys wie die Live-Vergabe → idempotent, nichts doppelt; Tages-Packs nicht nachholbar) → {status, season_id, added, total, packs:{milestone, matchday_best}} (packs = neu vergebene Packs) — Admin',
                    ],
                    [
                        'method' => 'PATCH',
                        'path' => '/sticker/pack/announced',
                        'description' => 'Eigene Packs als "groß angekündigt" markieren (sticker_pack.announced_at = jetzt) — der Ankündigungs-Dialog ruft das beim Einblenden für alle dann neuen Packs auf (auch die, die im selben Dialog per "Nächstes Pack" geöffnet werden), damit dasselbe Pack auf anderen Geräten nicht erneut groß erscheint; fremde/bereits markierte IDs werden ignoriert → {status, updated}; 400 ohne ids-Array — Auth',
                        'body' => ['ids' => 'Array von Pack-UUIDs (max. 500)'],
                    ],
                    [
                        'method' => 'POST',
                        'path' => '/sticker/pack/:id/open',
                        'description' => 'Eigenes, ungeöffnetes Pack öffnen: Karten werden jetzt serverseitig gewürfelt und gespeichert (garantiert neu: Meilenstein/Spieltagsbester alle, Shop-Packs laut sticker_pack.guaranteed_new, Tages-Pack keine, sonst die 1. — "neu" gemessen an der Sammlung bei der Ausgabe des Packs (sticker_pack.created_at), nicht beim Öffnen: Horten bringt keine sicheren Lücken, inzwischen Gesammeltes kommt dann doppelt; is_new = jetzt neu; Vereins-Pack mit club_id nur aus diesem Verein; sticker_pack.holo_min (Special Pack) = so viele Karten werden mindestens Holo, Gold-Anteil wie bei den normalen Holo-Chancen; Sonder-Packs birthday/christmas: sticker_pack.guaranteed_new garantiert neu und mind. 1 Karte "episch oder besser" (Gewichtungs-Marktwert > 3,5 Mio, stickerConfig() min_epic) — fehlt sie bis zu den letzten Plätzen, werden diese nur aus epischen gezogen) → {status, pack:{id,source,size}, cards:[{key,holo:"silver"|"gold"|"festive"|null,is_new}]} (Kegel-Pack: genau die bei der Vergabe festgelegte Karte, Holo laut stickerConfig() → kegeln.holo — fehlt der Wert noch in sticker_pull.holo, Silber); 404 fremdes/unbekanntes Pack, 409 bereits geöffnet (auch bei gleichzeitigem Doppelklick) oder Album der Saison fehlt — Auth',
                        'path_params' => [':id' => 'UUID des Packs'],
                    ],
                    [
                        'method' => 'GET',
                        'path' => '/sticker/album_preview',
                        'description' => 'Album der aktiven Saison: alle Spieler, die am Stichtag 1.9. (Startjahr der Saison) laut player_in_club bei einem Verein der 1. Bundesliga (level=1, country=DE) waren → {season_id, cutoff_date, matchdays:[{number,kickoff_date}], clubs:[{id,name,short_name,logo_uploaded,primary_color,secondary_color,stadium_name,players:[{id,displayname,first_name,last_name,position,price,photo_uploaded}]}]}; clubs nach Vorsaison-Tabellenplatz (Liga-Level der Vorsaison zuerst, d.h. Aufsteiger hinter allen Vorjahres-Bundesligisten; unplatzierte ans Ende) — die Reihenfolge bestimmt im Frontend auch die Seltenheit der Wappen-/Stadion-Sticker, players nach Position, dann price absteigend; jeder Spieler genau einmal (bei überlappenden Vereins-Stints am Stichtag zählt der jüngste); nur Spieler mit Foto (player_in_season.photo_uploaded der Bundesliga-Zeile) — ohne Foto kein Sticker; price = player_in_season.price der Bundesliga-Zeile, null wenn fehlend oder Platzhalter > 50 Mio (POST /player/create_manual); matchdays = alle Spieltage der Saison in der 1. Bundesliga (Zeitachse der Simulation) — Maintainer+',
                    ],
                ],
            ]),

            new Route('search', 'Search', [
                'title' => 'Search',
                'description' => 'Globale Live-Suche über Player, Club, Team und Manager — Auth',
                'endpoints' => [
                    [
                        'method' => 'GET',
                        'path' => '/search',
                        'description' => 'Sucht in displayname/first_name/last_name (player), name (club), team_name (team), manager_name/alias (manager) — min. 3 Zeichen, max. 8 Treffer pro Typ',
                        'query_params' => ['q' => 'Suchbegriff (min. 3 Zeichen)'],
                    ],
                ],
            ]),
        ];
    }

    public function getRoutes(): array
    {
        return $this->routes;
    }

    public function resolveClass(string $endpoint): ?string
    {
        foreach ($this->routes as $route) {
            if ($route->getName() === $endpoint) {
                return $route->getClass() . 'Controller';
            }
        }
        return null;
    }

    public function navigate(array $request): _BaseController
    {
        foreach ($this->routes as $route) {
            if ($route->getName() === $request['endpoint']) {
                $class = $route->getClass() . 'Controller';
                return new $class;
            }
        }

        http_response_code(404);
        echo json_encode(['status' => false, 'message' => 'Endpoint not found']);
        exit;
    }
}
