import { Component, DestroyRef, HostListener, computed, effect, inject, signal, untracked } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, of, switchMap } from 'rxjs';
import { ApiService } from '../../core/api.service';
import { EurPurchaseResult, StickerStatusService } from '../../core/sticker-status.service';
import { LukatenService } from '../../core/lukaten.service';
import { AuthService } from '../../auth/auth.service';
import { ALBUM_SOURCE, StickerAlbumService } from '../album/sticker-album.service';
import { AlbumClub } from '../album/album.model';
import { PACK_ART } from '../album/pack.model';
import {
  ALL_SHOP_OFFERS, EUR_BUNDLES, EUR_SINGLES, EUR_STARTER, LUKATEN_OFFERS, PACK_KINDS, PackKind, ShopOffer,
  hasClub, offerKinds, offerValueEur, packsOf, stickerCount,
} from './shop.model';

/** Eigener, noch nicht bestätigter Euro-Kauf (bitte per PayPal bezahlen). */
interface EurPending {
  id: string;
  offer_key: string;
  amount_cents: number;
  code: string;
  created_at: string;
  paypal_url: string;
}

/** Response von GET /sticker/shop — Lukaten-Guthaben (Stand des Lukaten-Kontos), Preise und Euro-Käufe. */
interface ShopState {
  budget: number | null;              // null ohne Sticker-Album oder ohne Kontobuch
  lukaten_available?: boolean;        // Lukaten-Käufe möglich
  prices?: Record<string, number>;    // Preis je Lukaten-Angebot (offer key → Lukaten) — im Nacht-Sale rabattiert
  regular_prices?: Record<string, number>; // dieselben ohne Sale
  eur?: {
    available: boolean; paypal_me: string; starter_available: boolean; pending: EurPending[];
    prices?: Record<string, number>;          // Cent je Euro-Angebot — im Nacht-Sale rabattiert
    regular_prices?: Record<string, number>;  // dieselben ohne Sale
  };
}

/** Server-Preis (+ regulärer Preis, falls der Sale ihn senkt) auf ein Angebot aus shop.model.ts legen. */
function withPrice(o: ShopOffer, price: number | undefined, regular: number | undefined): ShopOffer {
  if (price == null) return o;
  return { ...o, price, regularPrice: regular != null && regular > price ? regular : undefined };
}

/** Admin-Liste GET /sticker/shop/purchases. */
interface EurPurchaseRow {
  id: string;
  manager_id: string;
  manager_name: string;
  offer_key: string;
  offer_name: string;
  amount_cents: number;
  code: string;
  status: 'pending' | 'paid' | 'cancelled';
  created_at: string;
  handled_at: string | null;
  handled_by_name: string | null;
  packs_total: number;
  packs_opened: number;
  lukaten?: number | null;  // Lukaten-Kauf (auf /lukaten) statt Packs: so viele Lukaten
}

/** Admin-Liste GET /sticker/shop/lukaten — Lukaten-Käufe sind final (keine Bestätigung/kein Storno). */
interface LukatenPurchaseRow {
  pack_id: string | null;
  manager_id: string;
  manager_name: string;
  offer_key: string;
  pack_kind: string | null;
  offer_name: string;
  club_id: string | null;
  club_name: string | null;
  price: number | null;     // bezahlte Lukaten (Buchung) — null bei Pack ohne Buchung
  booked: boolean;          // false = Shop-Pack ohne Buchung im Kontobuch (Unstimmigkeit)
  league_name: string | null; // nur alte Käufe: Liga, aus der damals bezahlt wurde
  created_at: string;
  opened: boolean;
}

const EUR_MAX_PENDING = 1; // wie im Backend (StickerShopEurTrait): immer nur ein offener Euro-Kauf

interface ClubChoice {
  club: AlbumClub;
  logo: string;
  total: number;
  missing: number;
}

/**
 * Shop (/klebrigsten/shop): Packs gegen Lukaten (bezahlt vom Lukaten-Konto, siehe /lukaten; Preise liefert
 * GET /sticker/shop; Kauf per POST /sticker/shop/buy) oder Euro
 * (POST /sticker/shop/buy_eur: Packs sofort, Zahlung per PayPal.me mit Kauf-Code, Admin bestätigt/storniert —
 * bis dahin sind Karten daraus nicht tauschbar). Admins sehen unten alle Euro-Käufe der Saison (auch die
 * Lukaten-Käufe von /lukaten) und darunter alle Pack-Käufe gegen Lukaten (final, nur Übersicht).
 */
@Component({
  selector: 'app-sticker-shop',
  standalone: false,
  templateUrl: './sticker-shop.component.html',
  styleUrl: './sticker-shop.component.scss',
  // Weihnachts-Sale: Rabatt-Pillen an den Preisen in Weihnachtsrot statt Neon-Pink
  host: { '[class.shop--christmas-sale]': "saleKind() === 'christmas'" },
  // Vereine + Sammlung fürs Vereins-Pack (welcher Verein, wie viele fehlen noch)
  providers: [{ provide: ALBUM_SOURCE, useValue: 'sticker/album' }, StickerAlbumService],
})
export class StickerShopComponent {
  private api = inject(ApiService);
  private auth = inject(AuthService);
  private album = inject(StickerAlbumService);
  private status = inject(StickerStatusService);
  private lukaten = inject(LukatenService);

  readonly kinds = PACK_KINDS;
  readonly stickerCount = stickerCount;
  readonly packsOf = packsOf;
  readonly offerKinds = offerKinds;
  readonly hasClub = hasClub;
  readonly offerValueEur = offerValueEur;

  /** eigenes Bild auf dem Pack (siehe PACK_ART), wie im Pack-Dialog */
  art(kind: PackKind) { return PACK_ART[kind] ?? null; }

  /**
   * Stapel je Angebot: bei gemischten Angeboten je Art ein Pack (vorne die "beste" Art), sonst bis zu 3 gleiche.
   * i = 0 ist das vorderste; gerendert wird von hinten nach vorne.
   */
  readonly stacks = new Map(ALL_SHOP_OFFERS.map(o => {
    const kinds = offerKinds(o).map(k => k.kind);
    const list = kinds.length > 1 ? [...kinds].reverse() : Array<PackKind>(Math.min(packsOf(o), 3)).fill(kinds[0]);
    return [o.key, list.map((kind, i) => ({ kind, i })).reverse()] as const;
  }));

  // undefined = lädt, null = Fehler — nach einem Kauf neu geladen
  private reloadTick = signal(0);
  private shop = toSignal(toObservable(this.reloadTick).pipe(
    switchMap(() => this.api.get<ShopState>('sticker/shop').pipe(catchError(() => of(null)))),
  ));
  loading = computed(() => this.shop() === undefined);
  budget  = computed(() => this.shop()?.budget ?? null);
  lukatenAvailable = computed(() => this.shop()?.lukaten_available ?? false);
  /** Lukaten-Angebote mit den Preisen des Servers — shop.model.ts ist nur der Rückfall */
  lukatenOffers = computed<ShopOffer[]>(() => {
    const s = this.shop();
    const pct = this.status.salePreview()?.lukaten_pct;
    return LUKATEN_OFFERS.map(o => this.previewPrice(
      withPrice(o, s?.prices?.[o.key], s?.regular_prices?.[o.key]), pct, p => Math.round(p)));
  });
  /** Euro-Angebote mit den Preisen des Servers (Cent → Euro) — shop.model.ts ist nur der Rückfall */
  private eurOffer(o: ShopOffer): ShopOffer {
    const e = this.shop()?.eur;
    const cents = e?.prices?.[o.key], regular = e?.regular_prices?.[o.key];
    const offer = withPrice(o, cents != null ? cents / 100 : undefined, regular != null ? regular / 100 : undefined);
    return this.previewPrice(offer, this.status.salePreview()?.eur_pct, p => Math.round(p * 100) / 100);
  }
  /** Admin-Vorschau des Sales: Rabattpreis nur zum Ansehen hier ausgerechnet (wie im Backend gerundet) */
  private previewPrice(o: ShopOffer, pct: number | undefined, round: (p: number) => number): ShopOffer {
    if (!pct || o.regularPrice) return o;
    return { ...o, price: round(o.price * (100 - pct) / 100), regularPrice: o.price };
  }
  /** Sale nur als Admin-Vorschau → Kaufen gesperrt (der Server verlangt den echten Preis) */
  readonly salePreviewOnly = computed(() => !!this.status.salePreview());
  eurBundles = computed(() => EUR_BUNDLES.map(o => this.eurOffer(o)));
  eurSingles = computed(() => EUR_SINGLES.map(o => this.eurOffer(o)));
  starter    = computed(() => this.eurOffer(EUR_STARTER));

  // ── Sale (Nacht-Sale "Peitschig" Sa + So 2–3 Uhr, Weihnachts-Sale 24.–26.12.): Card oben, rabattierte Preise kommen vom Server ──
  readonly sale = this.status.sale;
  readonly saleActive = this.status.saleActive;
  readonly saleKind = this.status.saleKind;
  /** letzter Tag des Sales — ends_at ist Mitternacht danach */
  saleLastDay(s: { ends_at: string }): Date {
    return new Date(Date.parse(s.ends_at) - 1000);
  }
  /** Rabatt eines Angebots in % (0 ohne Sale) */
  salePct(o: ShopOffer): number {
    return o.regularPrice ? Math.round((1 - o.price / o.regularPrice) * 100) : 0;
  }

  // ── Euro ──
  eurAvailable     = computed(() => this.shop()?.eur?.available ?? false);
  starterAvailable = computed(() => this.shop()?.eur?.starter_available ?? false);
  eurPending       = computed(() => this.shop()?.eur?.pending ?? []);
  paypalMe         = computed(() => this.shop()?.eur?.paypal_me ?? '');
  /** Zu viele unbezahlte Käufe → erst bezahlen */
  eurBlocked       = computed(() => this.eurPending().length >= EUR_MAX_PENDING);

  offerName(key: string): string {
    return ALL_SHOP_OFFERS.find(o => o.key === key)?.name ?? key;
  }

  copied = signal<string | null>(null);
  copy(text: string): void {
    navigator.clipboard?.writeText(text).then(() => {
      this.copied.set(text);
      setTimeout(() => this.copied.set(null), 1500);
    }).catch(() => {});
  }

  /**
   * Euro-Angebote nach oben, Lukaten nach unten, sobald mit Lukaten nichts mehr kaufbar ist: Guthaben reicht nicht
   * fürs günstigste Pack (oder keine Liga mit Sticker-Album → Lukaten-Käufe gar nicht möglich).
   */
  eurFirst = computed(() => {
    if (this.loading()) return false;
    if (!this.lukatenAvailable()) return true;
    const b = this.budget();
    return b != null && b < Math.min(...this.lukatenOffers().map(o => o.price));
  });

  /** Wie viele Lukaten noch fehlen (0 = leistbar). */
  missingLukaten(o: ShopOffer): number {
    const b = this.budget();
    return b == null ? o.price : Math.max(0, Math.ceil(o.price - b));
  }

  /** Euro: Ersparnis gegenüber dem Wert der enthaltenen Packs (0 bei Einzel-Packs) */
  savingPct(o: ShopOffer): number {
    // ohne Nacht-Sale gerechnet — der Sale-Rabatt steht extra dabei
    return Math.max(0, Math.round((1 - (o.regularPrice ?? o.price) / offerValueEur(o)) * 100));
  }

  // ── Vereins-Pack: Vereine mit Fortschritt, fast komplette zuerst ──
  clubChoices = computed<ClubChoice[]>(() => {
    const col = this.album.collectionFrom(this.status.state()?.collection ?? []);
    const choices = this.album.rows().map(r => ({
      club: r.club,
      logo: this.album.clubLogoUrl(r.club),
      total: r.stickers.length,
      missing: r.stickers.filter(s => !col.counts[s.idx]).length,
    }));
    // komplette Vereine ans Ende (nicht wählbar), sonst am wenigsten fehlend zuerst
    return choices.sort((a, b) => (a.missing === 0 ? 1 : 0) - (b.missing === 0 ? 1 : 0) || a.missing - b.missing);
  });

  // ── Kauf bestätigen ──
  confirming = signal<ShopOffer | null>(null);
  pickedClubId = signal<string | null>(null);
  pickedClub = computed(() => this.clubChoices().find(c => c.club.id === this.pickedClubId()) ?? null);

  open(o: ShopOffer): void {
    this.pickedClubId.set(null);
    this.buyError.set(null);
    this.bought.set(false);
    this.eurResult.set(null);
    this.confirming.set(o);
  }

  @HostListener('document:keydown.escape')
  closeConfirm(): void {
    if (this.buying()) return;
    this.confirming.set(null);
    // erst jetzt die neuen Packs groß einblenden (beim Euro-Kauf zuerst Code + PayPal-Link)
    this.status.announcePaused.set(false);
  }

  constructor() {
    inject(DestroyRef).onDestroy(() => this.status.announcePaused.set(false));
    // Sale beginnt/endet, während der Shop offen ist → Preise neu holen (bezahlt wird, was der Server dann sagt)
    let lastSale: boolean | null = null;
    effect(() => {
      const active = this.saleActive();
      if (lastSale !== null && active !== lastSale) untracked(() => this.reloadTick.update(n => n + 1));
      lastSale = active;
    });
  }

  // ── Kaufen ──
  buying = signal(false);
  buyError = signal<string | null>(null);
  bought = signal(false);
  /** Nach einem Euro-Kauf: Code + PayPal-Link zum Bezahlen */
  eurResult = signal<EurPurchaseResult | null>(null);

  canBuy = computed(() => {
    const o = this.confirming();
    if (!o || this.buying() || this.bought() || this.salePreviewOnly()) return false;
    if (hasClub(o) && !this.pickedClubId()) return false;
    if (o.currency === 'eur') {
      return this.eurAvailable() && !this.eurBlocked() && (!o.once || this.starterAvailable());
    }
    return this.missingLukaten(o) === 0;
  });

  buy(): void {
    const o = this.confirming();
    if (!o || !this.canBuy()) return;
    this.buying.set(true);
    this.buyError.set(null);
    const clubId = hasClub(o) ? this.pickedClubId() : null;
    const done = () => {
      this.buying.set(false);
      this.bought.set(true);
      this.reloadTick.update(n => n + 1);
      this.adminTick.update(n => n + 1); // Admin-Übersicht zeigt den neuen Kauf
    };
    const fail = (err: any) => {
      this.buying.set(false);
      this.status.announcePaused.set(false);
      this.buyError.set(err?.error?.message ?? 'Kauf fehlgeschlagen');
    };
    if (o.currency === 'eur') {
      // Einblendung der neuen Packs erst nach dem Bezahl-Dialog (Code + PayPal-Link zuerst)
      this.status.announcePaused.set(true);
      this.status.buyShopEur(o.key, clubId).subscribe({ next: r => { this.eurResult.set(r); done(); }, error: fail });
    } else {
      this.status.buyShopOffer(o.key, clubId).subscribe({ next: r => { this.lukaten.set(r.budget); done(); }, error: fail });
    }
  }

  // ── Admin: Euro-Käufe bestätigen/stornieren ──
  readonly isAdmin = this.auth.isAdmin();
  private adminTick = signal(0);
  private adminData = toSignal(toObservable(this.adminTick).pipe(
    switchMap(() => !this.isAdmin ? of(null)
      : this.api.get<{ available: boolean; purchases: EurPurchaseRow[] }>('sticker/shop/purchases').pipe(catchError(() => of(null)))),
  ));
  purchases = computed(() => this.adminData()?.purchases ?? []);
  openPurchases = computed(() => this.purchases().filter(p => p.status === 'pending').length);
  purchaseFilter = signal<'pending' | 'all'>('pending');
  shownPurchases = computed(() => this.purchaseFilter() === 'pending'
    ? this.purchases().filter(p => p.status === 'pending') : this.purchases());
  /** Summen in Cent: ausstehend (offen) und bereits bestätigt */
  purchaseSums = computed(() => this.purchases().reduce(
    (s, p) => ({
      pending: s.pending + (p.status === 'pending' ? p.amount_cents : 0),
      paid: s.paid + (p.status === 'paid' ? p.amount_cents : 0),
    }),
    { pending: 0, paid: 0 },
  ));
  adminBusyId = signal<string | null>(null);
  cancelAskId = signal<string | null>(null);
  adminError = signal<string | null>(null);

  handlePurchase(p: EurPurchaseRow, action: 'confirm' | 'cancel'): void {
    // Stornieren löscht Packs + Karten (bzw. zieht die Lukaten wieder ab) → zweiter Klick zur Bestätigung
    if (action === 'cancel' && this.cancelAskId() !== p.id) { this.cancelAskId.set(p.id); return; }
    this.adminBusyId.set(p.id);
    this.adminError.set(null);
    this.api.patch(`sticker/shop/purchases/${p.id}`, { action }).subscribe({
      next: () => { this.adminBusyId.set(null); this.cancelAskId.set(null); this.adminTick.update(n => n + 1); },
      error: err => {
        this.adminBusyId.set(null);
        this.adminError.set(err?.error?.message ?? 'Das hat nicht geklappt');
        this.adminTick.update(n => n + 1);
      },
    });
  }

  readonly purchaseStatusLabel: Record<string, string> = { pending: 'offen', paid: 'bezahlt', cancelled: 'storniert' };

  // ── Admin: Lukaten-Käufe (nur Übersicht — final) ──
  private lukatenData = toSignal(toObservable(this.adminTick).pipe(
    switchMap(() => !this.isAdmin ? of(null)
      : this.api.get<{ purchases: LukatenPurchaseRow[]; total: number }>('sticker/shop/lukaten').pipe(catchError(() => of(null)))),
  ));
  lukatenPurchases = computed(() => this.lukatenData()?.purchases ?? []);
  lukatenTotal = computed(() => this.lukatenData()?.total ?? 0);
  lukatenBooked = computed(() => this.lukatenPurchases().filter(p => p.booked));

  /** Guthaben nach dem Kauf (nur Lukaten). */
  budgetAfter = computed(() => {
    const o = this.confirming(), b = this.budget();
    return o?.currency === 'lukaten' && b != null ? b - o.price : null;
  });

  clubLogo(club: AlbumClub): string { return this.album.clubLogoUrl(club); }

  formatLukaten(v: number | null | undefined): string {
    if (v == null) return '–';
    return Number.isInteger(v) ? String(v) : v.toFixed(2).replace('.', ',');
  }

  formatEur(v: number): string {
    return v.toLocaleString('de-DE', { style: 'currency', currency: 'EUR' });
  }

  /** Pack-Art eines Einzel-Angebots (Lukaten, Euro-Einzelpacks) */
  kindOf(o: ShopOffer): PackKind { return offerKinds(o)[0].kind; }

  /** Vorteile eines einzelnen Packs dieser Art */
  kindPerks(kind: PackKind): string[] {
    const k = PACK_KINDS[kind];
    const perks = [`${k.size} Sticker`];
    if (k.guaranteedNew > 0) perks.push(k.guaranteedNew >= k.size ? 'alle garantiert neu' : `${k.guaranteedNew} garantiert neu`);
    if (k.holoMin > 0) perks.push(`mind. ${k.holoMin} Holo-Karte`);
    if (k.club) perks.push('Verein frei wählbar');
    return perks;
  }
}
