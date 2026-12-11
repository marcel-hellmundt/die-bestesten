import { Injectable, computed, inject, signal } from '@angular/core';
import { Observable, tap } from 'rxjs';
import { ApiService } from './api.service';
import { AuthService } from '../auth/auth.service';

export type StickerPackSource = 'daily' | 'milestone' | 'matchday_best' | 'admin' | 'shop' | 'birthday' | 'christmas' | 'streak' | 'kegeln';

export interface StickerPack {
  id: string;
  source: StickerPackSource;
  size: number;
  created_at: string;
  league_name: string | null;
  announced: boolean;               // schon groß angekündigt (auf irgendeinem Gerät)
  milestone_points: number | null;  // Meilenstein-Pack: erreichte Punkte-Schwelle
  matchday_number: number | null;   // Spieltagsbester-Pack: Spieltag
  shop_offer?: string | null;       // Shop-Pack: gekauftes Angebot (offer key, siehe shop.model.ts)
  club_id?: string | null;          // Vereins-Pack: nur Sticker dieses Vereins
  pack_kind?: string | null;        // Shop-Pack: normal | big | club | special
}

/** Je gezogenem Sticker: key = player_id bzw. '{club_id}-logo' / '{club_id}-stadium'. */
export interface StickerCollectionEntry {
  key: string;
  count: number;
  silver: number;
  gold: number;
  festive?: number;  // Holo "Kegeln" (Bier-Grund, nur Kegel-Pack)
  first_at: string;
  locked?: number;   // davon aus noch unbezahlten Euro-Käufen (bis zur Bestätigung nicht tauschbar)
}

/** Response von GET /sticker/me. */
export interface StickerState {
  enabled: boolean;
  album_ready: boolean;
  season_id: string | null;
  packs: StickerPack[];
  collection: StickerCollectionEntry[];
  /** an wie vielen Tagen eingeblendete Packs ungeöffnet weggeklickt wurden (seit dem letzten geöffneten) */
  ignored_days?: number;
  /** offene Tauschangebote an mich */
  trades_incoming?: number;
  /** laufende Online-Serie (Tage in Folge mit Tages-Pack, heute eingeschlossen); every = Streak-Pack alle so viele Tage */
  streak?: { days: number; every: number };
  /** Sale im Shop (Nacht-Sale Sa + So 2–3 Uhr, Weihnachts-Sale 24.–26.12.): laufendes bzw. nächstes Fenster, siehe GET /sticker/shop → sale */
  sale?: StickerSale;
}

/** night = Nacht-Sale "Peitschig", christmas = Weihnachts-Sale */
export type StickerSaleKind = 'night' | 'christmas';

/**
 * Rabatte je Sale — nur Rückfall für die Admin-Vorschau, solange der Server diesen Sale gerade nicht meldet;
 * maßgeblich ist StickerShopTrait::stickerSaleConfig() (muss passen).
 */
export const SALE_DEFAULTS: Record<StickerSaleKind, { lukaten_pct: number; eur_pct: number; preview_ms: number }> = {
  night: { lukaten_pct: 10, eur_pct: 20, preview_ms: 3600_000 },              // 1 Stunde
  christmas: { lukaten_pct: 16, eur_pct: 16, preview_ms: 3 * 24 * 3600_000 }, // 3 Tage
};

export interface StickerSale {
  kind?: StickerSaleKind; // fehlt bei älterer API = night
  active: boolean;
  starts_at: string;    // ISO 8601 mit Zeitzone
  ends_at: string;
  lukaten_pct: number;  // Rabatt auf Lukaten-Preise in %
  eur_pct: number;      // Rabatt auf Euro-Preise in %
}

/** Response von GET /sticker/collectors (Sammler-Rangliste). */
export interface StickerCollectors {
  season_id: string | null;
  total: number;
  collectors: {
    manager_id: string; manager_name: string; have: number; pulled: number; silver: number; gold: number;
    trade_get?: number;   // seine Doppelten, die mir fehlen
    trade_give?: number;  // meine Doppelten, die ihm fehlen
    unopened?: number;    // ungeöffnete Packs — nur für Admins geliefert
    unopened_types?: { type: string; count: number }[]; // dieselben nach Art (Shop: pack_kind, sonst source) — nur Admins
    packs?: { type: string; total: number; opened: number; cards?: number }[]; // alle erhaltenen Packs je Art + davon geöffnet + daraus gezogene Karten — nur Admins
  }[];
}

/** Response von POST /sticker/shop/buy_eur. */
export interface EurPurchaseResult {
  purchase_id: string;
  code: string;          // Kauf-Code für den PayPal-Verwendungszweck, z.B. DK-4F2A
  amount_cents: number;
  paypal_url: string;    // PayPal.me-Link mit vorausgefülltem Betrag
  packs: number;
}

export type StickerTradeStatus = 'pending' | 'accepted' | 'declined' | 'cancelled' | 'void';

/** Tauschangebot aus eigener Sicht: give = was ich abgebe, get = was ich bekomme (sticker keys). */
export interface StickerTrade {
  id: string;
  status: StickerTradeStatus;
  direction: 'incoming' | 'outgoing';
  partner: { manager_id: string; manager_name: string };
  give: string[];
  get: string[];
  created_at: string;
  responded_at: string | null;
}

/** Response von GET /sticker/trade. */
export interface StickerTrades {
  available: boolean;
  incoming: StickerTrade[];
  outgoing: StickerTrade[];
  history: StickerTrade[];
  /** Bilanz der Saison aus allen angenommenen Tauschen (fehlt bei älterer API) */
  stats?: { trades: number; partners: number; received: number; given: number };
  /** dieselbe Bilanz je Tauschpartner: Angebote (beide Richtungen), davon angenommen, Sticker bekommen/abgegeben */
  by_partner?: { manager_id: string; offers: number; accepted: number; received: number; given: number }[];
}

/** Response von GET /sticker/collection/:manager_id (fremdes Album, nur ansehen). */
export interface OtherCollection {
  manager_id: string;
  manager_name: string;
  season_id: string | null;
  collection: StickerCollectionEntry[];
}

export interface OpenedPack {
  pack: { id: string; source: StickerPackSource; size: number };
  cards: { key: string; holo: 'silver' | 'gold' | 'festive' | null; is_new: boolean }[];
}

/** Streak-Pack: so viele Tage in Folge online — muss zu stickerConfig() im Backend passen (streak_days). */
export const STREAK_DAYS = 7;

export const PACK_SOURCE_LABEL: Record<StickerPackSource, string> = {
  daily: 'Tages-Pack',
  milestone: 'Meilenstein-Pack',
  matchday_best: 'Spieltagsbester-Pack',
  admin: 'Bonus-Pack',
  shop: 'Shop-Pack',
  birthday: 'Geburtstags-Pack',
  christmas: 'Weihnachts-Pack',
  streak: 'Streak-Pack',
  kegeln: 'Kegel-Pack',
};

/** Anlass eines Packs in Worten, z.B. "200 Punkte erreicht · Liga" oder "Spieltag 5 · Liga". */
export function packDetail(p: Pick<StickerPack, 'source' | 'milestone_points' | 'matchday_number' | 'league_name'>): string {
  const parts: string[] = [];
  if (p.source === 'daily') parts.push('fürs Vorbeischauen');
  if (p.source === 'milestone' && p.milestone_points) parts.push(`${p.milestone_points} Saisonpunkte erreicht`);
  if (p.source === 'matchday_best') parts.push(p.matchday_number ? `bestes Team an Spieltag ${p.matchday_number}` : 'bestes Team des Spieltags');
  if (p.source === 'admin') parts.push('vom Admin vergeben');
  if (p.source === 'shop') parts.push('im Shop gekauft');
  if (p.source === 'birthday') parts.push('alles Gute zum Geburtstag');
  if (p.source === 'christmas') parts.push('frohe Weihnachten');
  if (p.source === 'streak') parts.push(`${STREAK_DAYS} Tage in Folge online`);
  if (p.source === 'kegeln') parts.push('Gut Holz! Dein punktbester Spieler');
  if (p.league_name) parts.push(p.league_name);
  return parts.join(' · ');
}

/**
 * "Die Klebrigsten" — eigener Album-Status (GET /sticker/me). Beim App-Start abgefragt (Topbar) und
 * erneut, sobald ein neuer Tag beginnt: der Abruf vergibt serverseitig das tägliche Pack ("App öffnen").
 */
@Injectable({ providedIn: 'root' })
export class StickerStatusService {
  private api = inject(ApiService);
  private auth = inject(AuthService);

  readonly state = signal<StickerState | null>(null);
  readonly enabled = computed(() => this.state()?.enabled ?? false);
  readonly packs = computed(() => this.state()?.packs ?? []);
  readonly unopenedCount = computed(() => this.packs().length);
  readonly tradesIncoming = computed(() => this.state()?.trades_incoming ?? 0);
  /** Online-Serie für die Topbar — null ohne Album (dort gibt es keine Tages-Packs, also keine Serie) */
  readonly streak = computed(() => this.state()?.streak ?? null);

  /**
   * Sale (Nacht- oder Weihnachts-Sale): Fenster vom Server, "läuft gerade" rechnet der Client selbst aus den
   * Zeitpunkten — so schaltet es pünktlich, auch wenn die Seite schon vorher offen war (Timer auf Beginn und Ende;
   * das Fenster danach holt der Abruf beim Datumswechsel).
   */
  private saleClock = signal(Date.now());
  /** der echte Sale vom Server läuft gerade (ohne Admin-Vorschau) */
  readonly realSaleActive = computed(() => {
    const s = this.state()?.sale, now = this.saleClock();
    return !!s && now >= Date.parse(s.starts_at) && now < Date.parse(s.ends_at);
  });

  /**
   * Admin-Vorschau (/verwaltung/ui-tests → Nacht-Sale / Weihnachts-Sale): Sale-Card + Rabattpreise im Shop, als
   * liefe der Sale. Nur in diesem Tab, nichts gespeichert — gekauft wird weiter zum echten Preis, deshalb sperrt
   * der Shop in der Vorschau den Kauf.
   */
  readonly salePreview = signal<StickerSale | null>(null);
  /** Admin-Vorschau eines großen Banners — zeigt es auch, wenn es schon weggeklickt wurde, und merkt sich nichts */
  readonly saleBannerPreview = signal<StickerSaleKind | null>(null);

  readonly sale = computed(() => this.salePreview() ?? this.state()?.sale ?? null);
  readonly saleActive = computed(() => !!this.salePreview() || this.realSaleActive());
  /** welcher Sale gerade läuft (auch in der Vorschau) — null = keiner */
  readonly saleKind = computed<StickerSaleKind | null>(() => this.saleActive() ? (this.sale()?.kind ?? 'night') : null);
  /** der echte Sale läuft (ohne Vorschau) und ist von dieser Art — für die Banner */
  realSaleOf(kind: StickerSaleKind): boolean {
    return !this.salePreview() && this.realSaleActive() && (this.state()?.sale?.kind ?? 'night') === kind;
  }

  /** Sale dieser Art für eine Vorschau: der echte, wenn er gerade läuft, sonst ab jetzt (Rabatte aus SALE_DEFAULTS) */
  previewSale(kind: StickerSaleKind): StickerSale {
    const s = this.state()?.sale;
    if (s && (s.kind ?? 'night') === kind && this.realSaleActive()) return s;
    const d = SALE_DEFAULTS[kind];
    return { kind, active: true, starts_at: new Date().toISOString(), ends_at: new Date(Date.now() + d.preview_ms).toISOString(),
             lukaten_pct: d.lukaten_pct, eur_pct: d.eur_pct };
  }

  setSalePreview(kind: StickerSaleKind | null): void {
    this.salePreview.set(kind ? this.previewSale(kind) : null);
  }
  private saleTimers: ReturnType<typeof setTimeout>[] = [];

  private scheduleSale(s: StickerSale | undefined): void {
    this.saleTimers.forEach(clearTimeout);
    this.saleTimers = [];
    this.saleClock.set(Date.now());
    if (!s) return;
    for (const at of [Date.parse(s.starts_at), Date.parse(s.ends_at)]) {
      const ms = at - Date.now();
      if (ms > 0 && ms < 2 ** 31 - 1) this.saleTimers.push(setTimeout(() => this.saleClock.set(Date.now()), ms + 50));
    }
  }
  /** Große Pack-Einblendung zurückhalten (z.B. solange der Bezahl-Dialog eines Euro-Kaufs offen ist). */
  readonly announcePaused = signal(false);
  /** Die große Pack-Einblendung ist gerade offen — andere Einblendungen (Spieltags-Zusammenfassung) warten so lange. */
  readonly announcing = signal(false);

  /**
   * Tab wird gerade angesehen (nicht im Hintergrund/minimiert). Ein versteckter Tab holt kein Tages-Pack ab und
   * blendet keine Packs ein — sonst gälte ein Pack als angekündigt, das niemand gesehen hat.
   */
  readonly tabVisible = signal(!document.hidden);

  private started = false;
  private lastDay = '';

  constructor() {
    document.addEventListener('visibilitychange', () => {
      this.tabVisible.set(!document.hidden);
      this.saleClock.set(Date.now()); // Timer laufen im Hintergrund gedrosselt — beim Zurückkommen neu prüfen
      // Tageswechsel im Hintergrund verpasst → jetzt nachholen
      if (!document.hidden && this.started && this.today() !== this.lastDay) this.refresh();
    });
  }

  /** Einmalig beim App-Start; prüft danach minütlich auf Tageswechsel (tägliches Pack) — nur im sichtbaren Tab. */
  start(): void {
    if (this.started) return;
    this.started = true;
    this.refresh();
    setInterval(() => { if (!document.hidden && this.today() !== this.lastDay) this.refresh(); }, 60_000);
  }

  refresh(): void {
    if (!this.auth.getToken()) return;
    this.lastDay = this.today();
    this.api.get<StickerState>('sticker/me').subscribe({
      next: s => { this.state.set(s); this.scheduleSale(s.sale); },
      error: () => {}, // z.B. API ohne Sticker-Migration — Feature bleibt dann einfach aus
    });
  }

  /** Packs als groß angekündigt markieren (geräteübergreifend, siehe PATCH /sticker/pack/announced). */
  markAnnounced(ids: string[]): void {
    if (ids.length === 0) return;
    this.api.patch('sticker/pack/announced', { ids }).subscribe({ next: () => this.refresh(), error: () => {} });
  }

  openPack(packId: string): Observable<OpenedPack> {
    return this.api.post<OpenedPack>(`sticker/pack/${packId}/open`).pipe(tap(() => this.refresh()));
  }

  /** Euro-Angebot kaufen — Packs liegen sofort im Album, bezahlt wird danach per PayPal.me (Admin bestätigt). */
  buyShopEur(offerKey: string, clubId: string | null): Observable<EurPurchaseResult> {
    return this.api.post<EurPurchaseResult>('sticker/shop/buy_eur', { offer_key: offerKey, club_id: clubId })
      .pipe(tap(() => this.refresh()));
  }

  /** Lukaten-Angebot im Shop kaufen — das Pack liegt danach ungeöffnet im Album. */
  buyShopOffer(offerKey: string, clubId: string | null): Observable<{ pack_id: string; budget: number }> {
    return this.api.post<{ pack_id: string; budget: number }>('sticker/shop/buy', { offer_key: offerKey, club_id: clubId })
      .pipe(tap(() => this.refresh()));
  }

  // ── Tauschen (danach Sammlung + Badge neu laden) ──
  trades(): Observable<StickerTrades> {
    return this.api.get<StickerTrades>('sticker/trade');
  }

  offerTrade(toManagerId: string, give: string[], get: string[]): Observable<{ id: string }> {
    return this.api.post<{ id: string }>('sticker/trade', { to_manager_id: toManagerId, give, get });
  }

  respondTrade(id: string, action: 'accept' | 'decline'): Observable<unknown> {
    return this.api.patch(`sticker/trade/${id}`, { action }).pipe(tap(() => this.refresh()));
  }

  cancelTrade(id: string): Observable<unknown> {
    return this.api.delete(`sticker/trade/${id}`);
  }

  private today(): string {
    return new Date().toLocaleDateString('sv-SE'); // YYYY-MM-DD, lokale Zeit
  }
}
