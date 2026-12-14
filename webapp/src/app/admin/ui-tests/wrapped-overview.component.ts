import {
  Component, ElementRef, OnDestroy, computed, effect, inject, input, output, signal, viewChildren,
} from '@angular/core';
import { catchError, of } from 'rxjs';
import { ApiService } from '../../core/api.service';
import { DataCacheService } from '../../core/data-cache.service';
import { STAT_SLIDES, StatSlideConfig } from '../../wrapped/wrapped-slides';

/** GET /wrapped/overview — alle Werte je Kategorie */
interface WrappedOverview {
  year: number;
  managers: { manager_id: string; manager_name: string }[];
  stats: Record<string, {
    average: number; min: number; max: number; count: number; above: number;
    values: { manager_id: string; value: number; rank: number; tier: 1 | 2 | 3 | 4 }[];
  }>;
}

interface Marker {
  id: string;
  name: string;
  value: number;
  rank: number;
  tier: 1 | 2 | 3 | 4;
  /** Titel der Slide (der Gruppe bzw. titleZero) */
  title: string;
  /** Position auf der Leiste in Prozent (Anfang … max) */
  x: number;
  /** Reihe von unten, damit sich Fotos nicht verdecken */
  lane: number;
}

interface CategoryView {
  cfg: StatSlideConfig;
  average: number;
  /** Anfang der Leiste: niedrigster Wert der Liga bzw. 0 */
  from: number;
  max: number;
  /** Ø-Linie in Prozent */
  avgX: number;
  lanes: number;
  markers: Marker[];
  /** Bereiche der vier Gruppen (Hintergrund), von links nach rechts in Prozent; leer ohne Spanne */
  zones: { tier: 1 | 2 | 3 | 4; left: number; width: number }[];
  /** Gruppen von gut nach schlecht (higherIsBetter beachtet) — Titel + wer drin ist, ebenfalls gut → schlecht */
  groups: { tier: 1 | 2 | 3 | 4; title: string; members: Marker[] }[];
}

/** Durchmesser der Fotos auf der Leiste (px) — gleicher Wert wie $photo im SCSS */
const PHOTO = 30;
const LANE_GAP = 4;

/**
 * UI-Test Wrapped: je Slide (Kategorie) alle Manager der Vergleichsgruppe auf einer Leiste bis zum höchsten Wert der
 * Liga — Anfang umschaltbar: niedrigster Wert (Standard) oder 0 —, als Foto mit farbigem Ring je Titel-Gruppe (tier) — zum Prüfen, wer welchen Titel bekommt.
 * Darunter je Gruppe Titel + Manager (zugleich die Textansicht). Klick auf ein Foto wählt den Manager.
 */
@Component({
  selector: 'app-wrapped-overview',
  standalone: false,
  templateUrl: './wrapped-overview.component.html',
  styleUrl: './wrapped-overview.component.scss',
})
export class WrappedOverviewComponent implements OnDestroy {
  private api = inject(ApiService);
  readonly cache = inject(DataCacheService);

  /** gewählter Manager (Dropdown) — wird hervorgehoben */
  selectedId = input<string | null>(null);
  pick = output<string>();

  data = signal<WrappedOverview | null | undefined>(undefined);
  /** Anfang der Leiste: min = niedrigster Wert der Liga, zero = 0 */
  scale = signal<'min' | 'zero'>('min');
  failedPhotos = signal<ReadonlySet<string>>(new Set());

  /** Breite der Leiste in px — bestimmt, ab wann Fotos in eine zweite Reihe ausweichen */
  private trackWidth = signal(320);
  private tracks = viewChildren<ElementRef<HTMLElement>>('track');
  private observer = new ResizeObserver(entries => {
    const w = entries[0]?.contentRect.width;
    if (w) this.trackWidth.set(w);
  });

  categories = computed<CategoryView[]>(() => {
    const d = this.data();
    if (!d) return [];
    const names = new Map(d.managers.map(m => [m.manager_id, m.manager_name]));
    const width = this.trackWidth();
    const minGap = ((PHOTO + 2) / width) * 100;
    const fromZero = this.scale() === 'zero';

    // nur Slides mit Vergleich (vier Titel) — Best-of-Slides haben keine Gruppen
    return STAT_SLIDES.filter(cfg => cfg.titles && d.stats[cfg.key]).map(cfg => {
      const s = d.stats[cfg.key];
      const titles = cfg.titles!;
      // Anfang … max der Liga; keine Spanne (alle gleich) → alle in die Mitte
      const from = fromZero ? 0 : s.min;
      const span = s.max - from;
      const pos = (v: number) => (span > 0 ? ((v - from) / span) * 100 : 50);
      const markers: Marker[] = s.values.map(v => ({
        id: v.manager_id, name: names.get(v.manager_id) ?? '?', value: v.value, rank: v.rank, tier: v.tier,
        title: (v.value === 0 ? cfg.titleZero : undefined) ?? titles[v.tier - 1],
        x: pos(v.value), lane: 0,
      }));

      // von links nach rechts in die unterste Reihe, in der links genug Platz ist
      const lastX: number[] = [];
      for (const m of [...markers].sort((a, b) => a.x - b.x || a.name.localeCompare(b.name))) {
        let lane = lastX.findIndex(x => m.x - x >= minGap);
        if (lane === -1) lane = lastX.length;
        lastX[lane] = m.x;
        m.lane = lane;
      }

      // Grenzen wie in der API (wrappedStat): am Durchschnitt, jede Seite in der Mitte ihres Wertebereichs
      const edges = [0, pos((s.min + s.average) / 2), pos(s.average), pos((s.average + s.max) / 2), 100];
      const zones = s.max > s.min
        ? ([4, 3, 2, 1] as const).map((tier, i) => ({ tier, left: edges[i], width: edges[i + 1] - edges[i] }))
        : [];

      // von gut nach schlecht: tier 1 = höchste Werte, bei "weniger ist besser" also umgekehrt
      const better = cfg.higherIsBetter ?? true;
      const tiers = better ? ([1, 2, 3, 4] as const) : ([4, 3, 2, 1] as const);
      // ein eigener Titel für 0 (titleZero) steht als eigene Zeile hinter seiner Gruppe
      const rows = tiers.flatMap(tier => {
        const zero = markers.find(m => m.tier === tier && m.title !== titles[tier - 1]);
        return [{ tier, title: titles[tier - 1] }, ...(zero ? [{ tier, title: zero.title }] : [])];
      });
      const groups = rows.map(row => ({
        ...row,
        members: markers.filter(m => m.title === row.title)
          .sort((a, b) => (better ? b.value - a.value : a.value - b.value) || a.name.localeCompare(b.name)),
      }));
      return {
        cfg, average: s.average, from, max: s.max, avgX: pos(s.average),
        lanes: Math.max(1, lastX.length), markers, zones, groups,
      };
    });
  });

  constructor() {
    this.api.get<WrappedOverview>('wrapped/overview').pipe(catchError(() => of(null)))
      .subscribe(d => this.data.set(d));

    effect(() => {
      const el = this.tracks()[0]?.nativeElement;
      this.observer.disconnect();
      if (el) this.observer.observe(el);
    });
  }

  ngOnDestroy(): void {
    this.observer.disconnect();
  }

  /** Höhe der Fläche über der Leiste für n Reihen */
  areaHeight(lanes: number): number {
    return lanes * (PHOTO + LANE_GAP);
  }

  laneBottom(lane: number): number {
    return lane * (PHOTO + LANE_GAP);
  }

  initials(name: string): string {
    return name.slice(0, 3).toUpperCase();
  }

  photoFailed(id: string): void {
    this.failedPhotos.update(s => new Set(s).add(id));
  }

  fmt(n: number): string {
    return new Intl.NumberFormat('de-DE', { maximumFractionDigits: 1 }).format(n);
  }
}
