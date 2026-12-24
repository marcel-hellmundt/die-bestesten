import { Component, computed, effect, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { catchError, map, of } from 'rxjs';
import { ApiService } from '../../core/api.service';
import { WrappedService } from '../../core/wrapped.service';
import { StickerSaleKind, StickerStatusService } from '../../core/sticker-status.service';
import { isSaleBannerDismissed, resetSaleBannerDismissed } from '../../shell/sale-banner/sale-banner.component';
import { isChristmasSaleBannerDismissed, resetChristmasSaleBannerDismissed } from '../../shell/christmas-sale-banner/christmas-sale-banner.component';
import { EXAMPLE_WHEEL_SEGMENTS, MatchdaySummary, MatchdaySummaryService, WheelSpin } from '../../core/matchday-summary.service';

type UiTest = 'spieltag' | 'packs' | 'preise' | 'sale' | 'weihnachten' | 'wrapped' | 'rad';

/** Die Test-Oberflächen — eine neue kommt hier als weitere Option dazu (+ ihr Baustein im Template). */
const TESTS: { key: UiTest; label: string }[] = [
  { key: 'spieltag', label: 'Spieltags-Abschluss' },
  { key: 'packs', label: 'Sticker-Packs' },
  { key: 'preise', label: 'Preise' },
  { key: 'sale', label: 'Nacht-Sale' },
  { key: 'weihnachten', label: 'Weihnachts-Sale' },
  { key: 'wrapped', label: 'Wrapped' },
  { key: 'rad', label: 'Glücksrad' },
];

/** Zusammenfassung nur fürs Glücksrad: ohne Team und Ergebnis, nur die Lukaten für Einträge — id null = Vorschau */
function wheelSummary(base: number): MatchdaySummary {
  return {
    id: null, created_at: null, seen_at: null,
    matchday: { id: 'preview', number: 17, season_id: '' }, // Beispiel-Spieltag für die Überschrift
    league: { id: null, name: 'Vorschau' },
    team: null,
    result: null,
    extras: { lukaten_entries: { amount: base, by_type: { participation: base, note: 0, stats: 0 } }, bets: null, packs: [], achievements: [] },
    wheel: { segments: EXAMPLE_WHEEL_SEGMENTS, spin: null },
  };
}

/**
 * /verwaltung/ui-tests: alle Test-Oberflächen für Admins an einer Stelle — was hier liegt, sieht sonst niemand, und
 * nichts davon schreibt etwas. Umschalter zwischen den Tests, die Auswahl steht als ?test=… in der Adresse
 * (Neuladen und Links bleiben beim gewählten Test).
 *   Spieltags-Abschluss — Vorschau der Spieltags-Zusammenfassung (admin/matchday-summary)
 *   Sticker-Packs       — alle Pack-Designs zum Aufreißen (stickers/packs, PackGalleryModule)
 *   Preise              — Preis-Dreieck Euro / Lukaten / Sticker mit Was-wäre-wenn (admin/price-triangle)
 *   Nacht-Sale          — Banner "Peitschig" zeigen, Sale im Shop simulieren (nur dieser Tab, Kaufen gesperrt)
 *   Weihnachts-Sale     — dasselbe für den Weihnachts-Sale (24.–26.12., −16 % auf alles), gleicher Baustein
 *   Wrapped             — Gruppen je Slide (wrapped-overview), Jahresrückblick eines Managers ansehen
 *                         (/wrapped?manager=…), Banner zeigen
 *   Glücksrad           — "Dreh den Nils" beliebig oft drehen (nur im Browser), Felder + Chancen, Strichliste;
 *                         auch in der Einblendung der Spieltags-Zusammenfassung
 */
@Component({
  selector: 'app-ui-tests',
  standalone: false,
  templateUrl: './ui-tests.component.html',
  styleUrl: './ui-tests.component.scss',
})
export class UiTestsComponent {
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  readonly TESTS = TESTS;

  private param = toSignal(this.route.queryParamMap.pipe(map(p => p.get('test'))),
    { initialValue: this.route.snapshot.queryParamMap.get('test') });
  /** gewählter Test; unbekannter oder fehlender Parameter = der erste */
  view = computed<UiTest>(() => TESTS.find(t => t.key === this.param())?.key ?? TESTS[0].key);

  setView(key: UiTest): void {
    this.router.navigate([], { relativeTo: this.route, queryParams: { test: key }, replaceUrl: true });
  }

  // ── Nacht-Sale / Weihnachts-Sale ──
  readonly stickers = inject(StickerStatusService);
  /** echtes Fenster vom Server (laufend bzw. nächstes), unabhängig von der Vorschau */
  realSale = computed(() => this.stickers.state()?.sale ?? null);
  private dismissed = signal<Record<StickerSaleKind, boolean>>({
    night: isSaleBannerDismissed(),
    christmas: isChristmasSaleBannerDismissed(),
  });
  bannerDismissed(kind: StickerSaleKind): boolean {
    return this.dismissed()[kind];
  }
  resetBanner(kind: StickerSaleKind): void {
    if (kind === 'christmas') resetChristmasSaleBannerDismissed(); else resetSaleBannerDismissed();
    this.dismissed.update(d => ({ ...d, [kind]: false }));
  }

  // ── Wrapped ──
  private api = inject(ApiService);
  readonly wrapped = inject(WrappedService);
  /** Vergleichsgruppe des Wrapped (GET /wrapped/managers, Liga die-bestesten) — undefined = noch nicht geladen */
  wrappedManagers = signal<{ manager_id: string; manager_name: string }[] | undefined>(undefined);
  wrappedManagerId = signal<string | null>(null);

  constructor() {
    effect(() => {
      if (this.view() !== 'wrapped' || this.wrappedManagers() !== undefined) return;
      this.wrappedManagers.set([]);
      this.api.get<{ manager_id: string; manager_name: string }[]>('wrapped/managers').pipe(
        catchError(() => of([])),
      ).subscribe(managers => {
        this.wrappedManagers.set(managers);
        this.wrappedManagerId.set(managers[0]?.manager_id ?? null);
      });
    });
  }

  // ── Glücksrad "Dreh den Nils" ──
  private summaries = inject(MatchdaySummaryService);
  /** Lukaten für Einträge, die das Rad vervielfacht */
  wheelBase = signal(20);
  /** neue Runde = neue Zusammenfassung → das Rad (eine Instanz je Runde, siehe @for im Template) steht wieder bereit */
  wheelRound = signal(0);
  wheelSummary = computed(() => (this.wheelRound(), wheelSummary(this.wheelBase())));
  /** Strichliste der Drehs hier: je Faktor wie oft */
  wheelSpins = signal<WheelSpin[]>([]);
  /** Felder zusammengefasst: Faktor, wie viele Felder, Chance — höchster Faktor zuerst */
  readonly wheelFields = [...new Set(EXAMPLE_WHEEL_SEGMENTS)].sort((a, b) => b - a).map(m => {
    const count = EXAMPLE_WHEEL_SEGMENTS.filter(s => s === m).length;
    return { multiplier: m, count, chance: count / EXAMPLE_WHEEL_SEGMENTS.length };
  });
  readonly wheelExpected = EXAMPLE_WHEEL_SEGMENTS.reduce((a, m) => a + m, 0) / EXAMPLE_WHEEL_SEGMENTS.length;
  wheelSpinCount(m: number): number {
    return this.wheelSpins().filter(s => s.multiplier === m).length;
  }
  wheelAverage = computed(() => {
    const spins = this.wheelSpins();
    return spins.length ? spins.reduce((a, s) => a + s.multiplier, 0) / spins.length : null;
  });

  setWheelBase(value: string): void {
    const n = Math.round(Number(value));
    this.wheelBase.set(Number.isFinite(n) ? Math.min(Math.max(n, 2), 9999) : 20);
    this.wheelRound.update(r => r + 1);
  }
  wheelSpun(spin: WheelSpin): void {
    this.wheelSpins.update(list => [...list, spin]);
  }
  /** das Rad in der echten Einblendung — ohne Team und Ergebnis, nur die Lukaten für Einträge */
  openWheelInSummary(): void {
    this.summaries.show([wheelSummary(this.wheelBase())], true);
  }

  openWrapped(): void {
    const id = this.wrappedManagerId();
    this.router.navigate(['/wrapped'], id ? { queryParams: { manager: id } } : {});
  }
}
