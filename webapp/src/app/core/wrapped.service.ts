import { Injectable, computed, inject, signal } from '@angular/core';
import { catchError, of } from 'rxjs';
import { ApiService } from './api.service';
import { AuthService } from '../auth/auth.service';

/** GET /wrapped/status */
export interface WrappedStatus {
  ready: boolean;
  year: number;
  available: boolean;
  starts_at: string;
  ends_at: string;
  banner_seen: boolean;
  view_count: number;
  has_data: boolean;
}

/** Eine Kategorie im Vergleich zur Liga (GET /wrapped → stats) */
export interface WrappedStat {
  value: number;
  average: number;
  /** Wettkampf-Rang, 1 = höchster Wert */
  rank: number;
  count: number;
  min: number;
  max: number;
  /** so viele Manager liegen auf oder über dem Durchschnitt */
  above: number;
  /**
   * Gruppe für den Titel: 1 = höchste … 4 = niedrigste Werte (am Durchschnitt geteilt, jede Seite in der Mitte ihres
   * Wertebereichs — nach Werten, nicht nach Plätzen);
   * 0 = nicht verglichen (count 0, z.B. zu wenige Tipps)
   */
  tier: 0 | 1 | 2 | 3 | 4;
  /** nur best_matchday / worst_matchday: welcher Spieltag (season = "2025/26") */
  matchday?: { number: number; season_id: string; season: string };
  /** nur bei Slides ohne Vergleich (Best-of): die punktbesten Spieler, bester zuerst */
  players?: WrappedPlayer[];
  /** nur purchases: Verkäufe, Summen in Euro und der teuerste Kauf */
  market?: { sales: number; spent: number; earned: number; top_buy: { displayname: string | null; price: number } | null };
  /** nur bets: Tipps im Bestico — Anzahl, davon richtig, ausgewertet, Einsätze und Gewinne (Einsatz × Quote) in Lukaten */
  betting?: { tips: number; correct: number; evaluated: number; stakes: number; payouts: number };
  /** nur trade_rejections: verschickte Tauschangebote, davon abgelehnt, wer am häufigsten abgelehnt hat (mehrere bei Gleichstand) */
  trading?: { offers: number; declined: number; top_decliners: { manager_id: string; manager_name: string; count: number }[] };
  /** nur entries: Einträge auf /daten/ratings nach Art */
  entries?: { participation: number; note: number; stats: number };
}

/** ein Spieler im persönlichen Best-of (GET /wrapped → top_players) */
export interface WrappedPlayer {
  player_id: string;
  displayname: string;
  /** Punkte, die er aufgestellt für dich geholt hat */
  points: number;
  /** so oft aufgestellt (mit Bewertung) */
  matchdays: number;
  /** Saison des Fotos, null ohne */
  photo_season_id: string | null;
  /** GOALKEEPER | DEFENDER | MIDFIELDER | FORWARD (fehlt bei älterer API) */
  position?: string;
}

/** GET /wrapped */
export interface Wrapped {
  year: number;
  league: { id: string | null; name: string | null };
  manager: { id: string; manager_name: string | null };
  teams: { id: string; team_name: string; color: string | null; season_id: string }[];
  managers_count: number;
  matchdays: number;
  stats: Record<string, WrappedStat>;
  /** persönliches Best-of ohne Vergleich: die drei punktbesten Spieler (fehlt bei älterer API) */
  top_players?: WrappedPlayer[];
  /** beste gültige Aufstellung aus allen im Jahr aufgestellten Spielern (jeder einmal), Tor → Sturm; null ohne */
  best_xi?: { formation: string; points: number; players: WrappedPlayer[] } | null;
  /** Bieterduelle: wen er am häufigsten überboten hat und wer ihn (fehlt bei älterer API) */
  rivals?: { overbid: WrappedDuel | null; overbid_by: WrappedDuel | null };
}

/** ein Bieterduell (GET /wrapped → rivals) */
export interface WrappedDuel {
  manager_id: string;
  manager_name: string | null;
  /** so oft überboten */
  count: number;
  /** Spieler dieser Duelle (bis zu 3, teuerstes Gebot zuerst) */
  players: string[];
}

/**
 * Wrapped — der Jahresrückblick in der Weihnachtszeit (Seite /wrapped, Banner shell/wrapped-banner).
 * Lädt GET /wrapped/status beim App-Start und wenn der Tab wieder angesehen wird; "verfügbar" springt zusätzlich per
 * Timer genau zu Beginn und Ende des Zeitfensters um. Das Banner erscheint genau einmal je Konto (Server), ohne
 * Migration je Gerät (localStorage) — gemerkt wird beides.
 */
@Injectable({ providedIn: 'root' })
export class WrappedService {
  private api = inject(ApiService);
  private auth = inject(AuthService);

  readonly status = signal<WrappedStatus | null>(null);
  /** Admin-Vorschau des Banners (UI-Test) — zeigt es auch, wenn es schon gesehen wurde, und merkt sich nichts */
  readonly bannerPreview = signal(false);

  private clock = signal(Date.now());
  private timers: ReturnType<typeof setTimeout>[] = [];
  private localSeen = signal(false);
  private started = false;

  /** Jetzt im Zeitfenster (nach Uhr des Geräts, Grenzen vom Server) */
  readonly available = computed(() => {
    const s = this.status();
    if (!s) return false;
    const now = this.clock();
    return now >= Date.parse(s.starts_at) && now < Date.parse(s.ends_at);
  });

  /** Menüeintrag zeigen: im Zeitfenster für alle mit Daten, Admins immer (Vorschau) */
  readonly showEntry = computed(() => this.auth.isAdmin() || (this.available() && !!this.status()?.has_data));

  readonly bannerSeen = computed(() => this.localSeen() || !!this.status()?.banner_seen);

  /** Banner fällig (ohne Rücksicht auf andere Einblendungen — das prüft das Banner selbst) */
  readonly bannerDue = computed(() => this.available() && !!this.status()?.has_data && !this.bannerSeen());

  start(): void {
    if (this.started) return;
    this.started = true;
    this.load();
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) return;
      this.clock.set(Date.now()); // Timer laufen im Hintergrund gedrosselt
      this.load();
    });
  }

  load(): void {
    this.api.get<WrappedStatus>('wrapped/status').pipe(catchError(() => of(null))).subscribe(s => {
      if (!s) return;
      this.localSeen.set(this.readLocalSeen(s.year));
      this.status.set(s);
      this.schedule(s);
    });
  }

  /** Banner gesehen — angesehen oder übersprungen. In der Vorschau nur schließen. */
  dismissBanner(): void {
    if (this.bannerPreview()) { this.bannerPreview.set(false); return; }
    const year = this.status()?.year;
    this.localSeen.set(true);
    if (year) try { localStorage.setItem(this.localKey(year), '1'); } catch { /* privates Fenster — dann eben je Sitzung */ }
    this.api.patch('wrapped/banner').pipe(catchError(() => of(null))).subscribe();
  }

  /** UI-Test (Admin): eigene Markierung zurücksetzen — Server + dieses Gerät */
  resetBanner(): void {
    const year = this.status()?.year;
    if (year) try { localStorage.removeItem(this.localKey(year)); } catch { /* egal */ }
    this.localSeen.set(false);
    this.api.delete('wrapped/banner').pipe(catchError(() => of(null))).subscribe(() => this.load());
  }

  markViewed(): void {
    this.api.patch('wrapped/viewed').pipe(catchError(() => of(null))).subscribe();
  }

  private localKey(year: number): string { return `wrapped_banner_${year}`; }

  private readLocalSeen(year: number): boolean {
    try { return localStorage.getItem(this.localKey(year)) === '1'; } catch { return false; }
  }

  private schedule(s: WrappedStatus): void {
    this.timers.forEach(clearTimeout);
    this.timers = [];
    this.clock.set(Date.now());
    for (const at of [Date.parse(s.starts_at), Date.parse(s.ends_at)]) {
      const ms = at - Date.now();
      // zum Beginn neu laden: has_data rechnet der Server erst im Zeitfenster aus
      if (ms > 0 && ms < 2 ** 31 - 1) this.timers.push(setTimeout(() => this.load(), ms + 500));
    }
  }
}
