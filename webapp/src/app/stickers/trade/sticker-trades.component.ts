import { Component, DestroyRef, HostListener, computed, inject, signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { catchError, of, switchMap } from 'rxjs';
import { ApiService } from '../../core/api.service';
import { DataCacheService } from '../../core/data-cache.service';
import { AuthService } from '../../auth/auth.service';
import {
  OtherCollection, StickerCollectors, StickerStatusService, StickerTrade, StickerTrades,
} from '../../core/sticker-status.service';
import { ALBUM_SOURCE, Collection, StickerAlbumService } from '../album/sticker-album.service';
import { Sticker } from '../album/album.model';

type Mate = StickerCollectors['collectors'][number];

/**
 * Tauschbörse (/klebrigsten/tausch): oben alle anderen Sammler als Fotos (wer mit mir tauschen kann, farbig mit
 * Ring — Klick = Angebot machen), darunter offene Angebote an mich (annehmen/ablehnen), meine gesendeten
 * (zurückziehen) und die Bilanz, unten der Verlauf — gefiltert, getrennt nach von mir / an mich.
 */
@Component({
  selector: 'app-sticker-trades',
  standalone: false,
  templateUrl: './sticker-trades.component.html',
  styleUrl: './sticker-trades.component.scss',
  providers: [{ provide: ALBUM_SOURCE, useValue: 'sticker/album' }, StickerAlbumService],
})
export class StickerTradesComponent {
  private api = inject(ApiService);
  private album = inject(StickerAlbumService);
  private cache = inject(DataCacheService);
  private auth = inject(AuthService);
  status = inject(StickerStatusService);

  constructor() {
    // beim Scrollen (auch im Inhaltsbereich) passt die fixierte Position nicht mehr → Tooltip weg
    const hide = () => this.tip.set(null);
    window.addEventListener('scroll', hide, true);
    inject(DestroyRef).onDestroy(() => window.removeEventListener('scroll', hide, true));
  }

  private reloadTick = signal(0);
  private reload(): void { this.reloadTick.update(n => n + 1); }

  private data = toSignal(toObservable(this.reloadTick).pipe(
    switchMap(() => this.status.trades().pipe(catchError(() => of(null)))),
  ));
  loading = computed(() => this.data() === undefined);
  trades = computed<StickerTrades | null>(() => this.data() ?? null);

  // neu geladen, sobald sich die eigene Sammlung ändert (Tausch angenommen, Pack geöffnet)
  private collectors = toSignal(toObservable(this.status.state).pipe(
    switchMap(() => this.api.get<StickerCollectors>('sticker/collectors').pipe(catchError(() => of(null)))),
  ));
  /** Alle anderen Sammler, nach eingeklebten Stickern absteigend — wer nichts zum Tauschen hat, steht grau dabei. */
  mates = computed(() => {
    const me = this.auth.getManagerId();
    return (this.collectors()?.collectors ?? [])
      .filter(c => c.manager_id !== me)
      .sort((a, b) => b.have - a.have || a.manager_name.localeCompare(b.manager_name, 'de'));
  });
  /** Bilanz mit einem Manager (Tooltip am Foto) */
  private byPartner = computed(() => new Map((this.trades()?.by_partner ?? []).map(p => [p.manager_id, p])));
  partnerStats(managerId: string) {
    return this.byPartner().get(managerId) ?? { offers: 0, accepted: 0, received: 0, given: 0 };
  }
  /** Tooltip am Foto: welcher Manager, Mitte (left) am Fensterrand begrenzt, Pfeil (arrow = Versatz zur Mitte) über dem Foto */
  tip = signal<{ mate: Mate; left: number; top: number; arrow: number } | null>(null);
  showTip(mate: Mate, event: MouseEvent): void {
    if (!matchMedia('(hover: hover)').matches) return; // Handy: kein Hover, Tippen öffnet den Dialog
    const r = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const center = r.left + r.width / 2;
    const half = 130; // halbe Maximalbreite + Rand
    const left = Math.min(Math.max(center, half), window.innerWidth - half);
    this.tip.set({ mate, left, top: r.bottom + 2, arrow: center - left });
  }

  /** Tauschpartner: beide Seiten haben etwas füreinander */
  partnerCount = computed(() => this.mates().filter(m => this.tradeable(m) > 0).length);

  /** So viele Sticker lassen sich mit ihm tauschen: Paare aus seinen Doppelten für mich und meinen für ihn */
  tradeable(p: { trade_get?: number; trade_give?: number }): number {
    return Math.min(p.trade_get ?? 0, p.trade_give ?? 0);
  }

  /** "Tausche mit 4 Managern" unter der Zahl der Bilanz */
  statsLabel(st: StickerTrades['stats']): string {
    const word = st?.trades === 1 ? 'Tausch' : 'Tausche';
    if (!st?.partners) return word;
    return `${word} mit ${st.partners} ${st.partners === 1 ? 'Manager' : 'Managern'}`;
  }

  private byKey = computed(() => new Map(this.album.stickers().map(s => [s.id, s])));
  stickersOf(keys: string[]): Sticker[] {
    const m = this.byKey();
    return keys.flatMap(k => { const s = m.get(k); return s ? [s] : []; });
  }

  /** Tauschsumme einer Seite: Summe der Sticker-Marktwerte, "7,4 Mio" */
  sumOf(stickers: Sticker[]): string {
    const sum = stickers.reduce((a, s) => a + (s.price ?? 0), 0);
    return sum ? (sum / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' Mio' : '';
  }

  photoUrl(managerId: string): string | null { return this.cache.managerPhotoUrl(managerId); }
  photoFailed = signal(new Set<string>());
  onPhotoError(id: string): void { this.photoFailed.update(s => new Set(s).add(id)); }
  initials(name: string): string { return name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase(); }

  readonly statusLabel: Record<string, string> = {
    pending: 'offen', accepted: 'getauscht', declined: 'abgelehnt', cancelled: 'zurückgezogen', void: 'hinfällig',
  };

  // ── Verlauf: Filter nach Ausgang, getrennt nach von mir / an mich ──
  readonly historyFilters = [
    { key: 'all', label: 'Alle' },
    { key: 'accepted', label: 'Getauscht' },
    { key: 'declined', label: 'Abgelehnt' },
    { key: 'void', label: 'Hinfällig' },
  ] as const;
  historyFilter = signal<'all' | 'accepted' | 'declined' | 'void'>('all');
  /** So viele Angebote stehen je Spalte da — "Mehr anzeigen" legt eine Seite nach, ein anderer Filter beginnt von vorn */
  private readonly historyPage = 10;
  historyShown = signal({ outgoing: this.historyPage, incoming: this.historyPage });
  setHistoryFilter(key: 'all' | 'accepted' | 'declined' | 'void'): void {
    this.historyFilter.set(key);
    this.historyShown.set({ outgoing: this.historyPage, incoming: this.historyPage });
  }
  showMore(side: 'outgoing' | 'incoming'): void {
    this.historyShown.update(s => ({ ...s, [side]: s[side] + this.historyPage }));
  }
  // ── Verlauf: Filter nach Manager (Popup mit Häkchen) ──
  /** null = alle Manager; sonst nur die gewählten */
  managerFilter = signal<Set<string> | null>(null);
  managerPopup = signal(false);
  /** Alle Manager zur Auswahl: die anderen Sammler und wer sonst im Verlauf vorkommt, nach Name */
  filterManagers = computed(() => {
    const byId = new Map<string, string>(this.mates().map(m => [m.manager_id, m.manager_name]));
    for (const t of this.trades()?.history ?? []) byId.set(t.partner.manager_id, t.partner.manager_name);
    return [...byId].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name, 'de'));
  });
  managerSelected(id: string): boolean {
    const f = this.managerFilter();
    return !f || f.has(id);
  }
  /** Stehen alle, wählt der erste Klick nur diesen einen; danach an/aus — keiner oder alle = wieder alle */
  toggleManager(id: string): void {
    const f = this.managerFilter();
    let next: Set<string>;
    if (!f) next = new Set([id]);
    else {
      next = new Set(f);
      if (next.has(id)) next.delete(id); else next.add(id);
    }
    const all = next.size === 0 || this.filterManagers().every(m => next.has(m.id));
    this.managerFilter.set(all ? null : next);
    this.historyShown.set({ outgoing: this.historyPage, incoming: this.historyPage });
  }
  resetManagers(): void {
    this.managerFilter.set(null);
    this.historyShown.set({ outgoing: this.historyPage, incoming: this.historyPage });
  }
  /** Beschriftung des Buttons: "Alle Manager", der eine Name oder "3 Manager" */
  managerLabel = computed(() => {
    const f = this.managerFilter();
    if (!f) return 'Alle Manager';
    if (f.size === 1) {
      const id = [...f][0];
      return this.filterManagers().find(m => m.id === id)?.name ?? '1 Manager';
    }
    return `${f.size} Manager`;
  });
  @HostListener('document:keydown.escape')
  closeManagerPopup(): void { this.managerPopup.set(false); }

  /** Verlauf der gewählten Manager — Grundlage für Status-Filter und Zahlen */
  private managerHistory = computed(() => {
    const f = this.managerFilter();
    return (this.trades()?.history ?? []).filter(t => !f || f.has(t.partner.manager_id));
  });
  private filteredHistory = computed(() => {
    const f = this.historyFilter();
    return this.managerHistory().filter(t => f === 'all' || t.status === f);
  });
  historyOutgoing = computed(() => this.filteredHistory().filter(t => t.direction === 'outgoing'));
  historyIncoming = computed(() => this.filteredHistory().filter(t => t.direction === 'incoming'));
  /** Anzahl je Filter (beide Richtungen zusammen, nur die gewählten Manager) */
  historyCount = computed(() => this.countByStatus(this.managerHistory()));
  /** Ziffern der Zahl ohne Manager-Filter (die größte mögliche) — so breit bleibt die Zahl, die Optionen springen nicht */
  historyCountDigits = computed(() => {
    const total = this.countByStatus(this.trades()?.history ?? []);
    const digits: Record<string, number> = {};
    for (const f of this.historyFilters) digits[f.key] = String(total[f.key] ?? 0).length;
    return digits;
  });
  private countByStatus(trades: StickerTrade[]): Record<string, number> {
    const counts: Record<string, number> = { all: 0 };
    for (const t of trades) {
      counts['all']++;
      counts[t.status] = (counts[t.status] ?? 0) + 1;
    }
    return counts;
  }

  // ── Aktionen ──
  busyId = signal<string | null>(null);
  message = signal<string | null>(null);

  respond(t: StickerTrade, action: 'accept' | 'decline'): void {
    this.run(t, this.status.respondTrade(t.id, action), action === 'accept' ? 'Getauscht! Die Sticker sind jetzt in deinem Album.' : null);
  }

  cancel(t: StickerTrade): void {
    this.run(t, this.status.cancelTrade(t.id), null);
  }

  private run(t: StickerTrade, req: ReturnType<StickerStatusService['cancelTrade']>, success: string | null): void {
    this.busyId.set(t.id);
    this.message.set(null);
    req.subscribe({
      next: () => { this.busyId.set(null); this.message.set(success); this.reload(); },
      error: err => { this.busyId.set(null); this.message.set(err?.error?.message ?? 'Das hat nicht geklappt'); this.reload(); },
    });
  }

  // ── Neues Angebot direkt von hier ──
  dialog = signal<{ id: string; name: string; collection: Collection } | null>(null);
  openingId = signal<string | null>(null);

  startTrade(managerId: string, name: string): void {
    this.tip.set(null);
    this.openingId.set(managerId);
    this.api.get<OtherCollection>(`sticker/collection/${managerId}`).subscribe({
      next: c => {
        this.openingId.set(null);
        this.dialog.set({ id: managerId, name, collection: this.album.collectionFrom(c.collection) });
      },
      error: () => this.openingId.set(null),
    });
  }

  closeDialog(): void {
    this.dialog.set(null);
    this.reload();
  }
}
