import { Component, computed, effect, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { catchError, map, of, switchMap } from 'rxjs';
import { ApiService } from '../../core/api.service';
import { WrappedService } from '../../core/wrapped.service';
import { StickerStatusService } from '../../core/sticker-status.service';
import { isSaleBannerDismissed, resetSaleBannerDismissed } from '../../shell/sale-banner/sale-banner.component';

type UiTest = 'spieltag' | 'packs' | 'preise' | 'sale' | 'wrapped';

/** Die Test-Oberflächen — eine neue kommt hier als weitere Option dazu (+ ihr Baustein im Template). */
const TESTS: { key: UiTest; label: string }[] = [
  { key: 'spieltag', label: 'Spieltags-Abschluss' },
  { key: 'packs', label: 'Sticker-Packs' },
  { key: 'preise', label: 'Preise' },
  { key: 'sale', label: 'Nacht-Sale' },
  { key: 'wrapped', label: 'Wrapped' },
];

/**
 * /verwaltung/ui-tests: alle Test-Oberflächen für Admins an einer Stelle — was hier liegt, sieht sonst niemand, und
 * nichts davon schreibt etwas. Umschalter zwischen den Tests, die Auswahl steht als ?test=… in der Adresse
 * (Neuladen und Links bleiben beim gewählten Test).
 *   Spieltags-Abschluss — Vorschau der Spieltags-Zusammenfassung (admin/matchday-summary)
 *   Sticker-Packs       — alle Pack-Designs zum Aufreißen (stickers/packs, PackGalleryModule)
 *   Preise              — Preis-Dreieck Euro / Lukaten / Sticker mit Was-wäre-wenn (admin/price-triangle)
 *   Nacht-Sale          — Banner "Peitschig" zeigen, Sale im Shop simulieren (nur dieser Tab, Kaufen gesperrt)
 *   Wrapped             — Jahresrückblick eines Managers ansehen (/wrapped?manager=…), Banner zeigen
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

  // ── Nacht-Sale ──
  readonly stickers = inject(StickerStatusService);
  /** echtes Fenster vom Server (laufend bzw. nächstes), unabhängig von der Vorschau */
  realSale = computed(() => this.stickers.state()?.sale ?? null);
  bannerDismissed = signal(isSaleBannerDismissed());
  resetBanner(): void {
    resetSaleBannerDismissed();
    this.bannerDismissed.set(false);
  }

  // ── Wrapped ──
  private api = inject(ApiService);
  readonly wrapped = inject(WrappedService);
  /** Manager mit Team in der laufenden Saison dieser Liga — undefined = noch nicht geladen */
  wrappedManagers = signal<{ manager_id: string; manager_name: string }[] | undefined>(undefined);
  wrappedManagerId = signal<string | null>(null);

  constructor() {
    effect(() => {
      if (this.view() !== 'wrapped' || this.wrappedManagers() !== undefined) return;
      this.wrappedManagers.set([]);
      this.api.get<{ id: string }>('season/active').pipe(
        switchMap(season => this.api.get<{ manager_id: string; manager_name: string }[]>(`team?season_id=${season.id}`)),
        catchError(() => of([])),
      ).subscribe(teams => {
        const managers = [...teams].sort((a, b) => a.manager_name.localeCompare(b.manager_name, 'de'));
        this.wrappedManagers.set(managers);
        this.wrappedManagerId.set(managers[0]?.manager_id ?? null);
      });
    });
  }

  openWrapped(): void {
    const id = this.wrappedManagerId();
    this.router.navigate(['/wrapped'], id ? { queryParams: { manager: id } } : {});
  }
}
