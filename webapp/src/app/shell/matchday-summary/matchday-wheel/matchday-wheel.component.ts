import { Component, DestroyRef, EventEmitter, OnInit, Output, inject, input, signal } from '@angular/core';
import { LukatenService } from '../../../core/lukaten.service';
import { MatchdaySummary, MatchdaySummaryService, WheelSpin } from '../../../core/matchday-summary.service';

/** so viele volle Runden dreht das Rad, bevor es auf dem Feld hält */
const TURNS = 5;
const SPIN_MS = 3400;
const SPIN_MS_REDUCED = 400;
/** Radius der Scheibe im SVG (viewBox -R … R) */
const R = 100;

/**
 * Bild je Faktor (public/img/dreh-den-nils/) — füllt den inneren Teil des Felds (Tortenstück bis INNER_R), aufrecht,
 * wenn das Feld oben steht; außen im Ring steht bei jedem Feld der Faktor. Ohne Bild bleibt das Feld in seiner Farbe.
 * Weitere Bilder hier eintragen (Schlüssel = Faktor); align = welcher Teil des Bilds ins Feld kommt
 * (preserveAspectRatio: xMidYMin = oben, xMidYMid = Mitte) — je nachdem, wo das Gesicht sitzt.
 */
const FIELD_IMAGES: Record<string, { src: string; align: string }> = {
  '0.75': { src: 'img/dreh-den-nils/075.jpg', align: 'xMidYMid' },
  '3': { src: 'img/dreh-den-nils/300.jpg', align: 'xMidYMin' },
};

/** fortlaufende Nummer je Rad — eindeutige IDs der Clip-Pfade, wenn zwei Räder gleichzeitig da sind */
let nextUid = 0;

/** Bis hierhin reicht das Bild eines Felds, außen davon steht im Ring der Wert */
const INNER_R = 80;

interface Slice {
  path: string;
  /** innerer Teil des Felds (r ≤ INNER_R) — Ausschnitt fürs Bild */
  inner: string;
  /** Mitte des Felds in Grad, im Uhrzeigersinn ab oben */
  angle: number;
  multiplier: number;
  tone: string;
  image: { src: string; align: string } | null;
}

/**
 * "Dreh den Nils" — Glücksrad in der Spieltags-Zusammenfassung: eine Scheibe mit allen Feldern (jedes ein Faktor für die
 * Lukaten für Einträge dieses Spieltags), oben ein Zeiger. Alle Felder sind gleich groß und zu sehen — wie oft ein Faktor
 * vorkommt, ist so seine Chance. Einmal drehen; gewürfelt wird auf dem Server, die Scheibe dreht danach ein paar Runden
 * und hält mit dem gewürfelten Feld unter dem Zeiger. Das Ergebnis (und der neue Betrag) erscheint, wenn sie steht.
 * Ist schon gedreht, steht sie auf dem Feld von damals.
 */
@Component({
  selector: 'app-matchday-wheel',
  // standalone: steckt in der Zusammenfassung (ShellModule) und im UI-Test "Glücksrad" (AdminModule)
  standalone: true,
  templateUrl: './matchday-wheel.component.html',
  styleUrl: './matchday-wheel.component.scss',
})
export class MatchdayWheelComponent implements OnInit {
  private svc = inject(MatchdaySummaryService);
  private destroyRef = inject(DestroyRef);

  summary = input.required<MatchdaySummary>();
  /** als eigenes Popup: Scheibe groß oben, Text darunter (sonst nebeneinander, z.B. im UI-Test) */
  stacked = input(false);
  /** nach dem Dreh, sobald das Rad steht — die Zusammenfassung zeigt dann den neuen Betrag */
  @Output() spun = new EventEmitter<WheelSpin>();

  readonly uid = `wheel-${nextUid++}`;
  segments: number[] = [];
  slices: Slice[] = [];
  /** Drehung der Scheibe in Grad (wächst nur, damit sie immer vorwärts dreht) */
  rotation = signal(0);
  duration = signal(0);
  spinning = signal(false);
  result = signal<WheelSpin | null>(null);
  error = signal<string | null>(null);
  /** Feld unter dem Zeiger, nachdem das Rad steht — wird hervorgehoben */
  landed = signal<number | null>(null);

  private reducedMotion = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit(): void {
    this.destroyRef.onDestroy(() => clearTimeout(this.timer));
    const wheel = this.summary().wheel;
    this.segments = wheel?.segments ?? [];
    this.slices = this.buildSlices(this.segments);
    const spin = wheel?.spin ?? null;
    this.result.set(spin);
    this.landed.set(spin?.segment ?? null);
    // steht wie nach dem Dreh, sonst auf einem zufälligen Feld
    const start = spin?.segment ?? Math.floor(Math.random() * Math.max(1, this.segments.length));
    this.rotation.set(this.targetAngle(start));
  }

  /** Kopfzeile im Popup: welcher Spieltag, welche Liga */
  get kicker(): string {
    const s = this.summary();
    return `Spieltag ${s.matchday.number}` + (s.league.name ? ` · ${s.league.name}` : '');
  }

  get ariaLabel(): string {
    return 'Glücksrad mit den Feldern ' + this.segments.map(m => this.label(m)).join(', ');
  }

  get base(): number {
    return this.summary().extras.lukaten_entries?.amount ?? 0;
  }

  spin(): void {
    if (this.spinning() || this.result() || !this.segments.length) return;
    this.spinning.set(true);
    this.error.set(null);
    this.svc.spinWheel(this.summary()).subscribe({
      next: r => this.animate(r),
      error: err => {
        this.spinning.set(false);
        this.error.set(err?.error?.message ?? 'Der Dreh hat nicht geklappt');
      },
    });
  }

  /** ein paar Runden vorwärts und mit dem gewürfelten Feld unter dem Zeiger halten — nicht genau mittig, wie echt */
  private animate(r: WheelSpin): void {
    const ms = this.reducedMotion ? SPIN_MS_REDUCED : SPIN_MS;
    const step = 360 / this.segments.length;
    const jitter = (Math.random() - 0.5) * step * 0.6;
    const current = this.rotation();
    const target = this.targetAngle(r.segment) + jitter;
    // nächste Drehung ≥ jetzt, die auf das Feld zeigt, plus volle Runden
    let next = Math.ceil((current - target) / 360) * 360 + target + TURNS * 360;
    if (this.reducedMotion) next -= (TURNS - 1) * 360;
    this.landed.set(null);
    this.duration.set(ms);
    this.rotation.set(next);
    this.timer = setTimeout(() => {
      this.spinning.set(false);
      this.landed.set(r.segment);
      this.result.set(r);
      this.spun.emit(r);
    }, ms + 80);
  }

  /** Drehung (0–360), bei der die Mitte von Feld i oben unter dem Zeiger steht */
  private targetAngle(i: number): number {
    const step = 360 / Math.max(1, this.segments.length);
    return (360 - (i + 0.5) * step) % 360;
  }

  private buildSlices(segments: number[]): Slice[] {
    const n = segments.length;
    if (!n) return [];
    const step = 360 / n;
    const point = (deg: number, r: number) => {
      const rad = ((deg - 90) * Math.PI) / 180;
      return `${(r * Math.cos(rad)).toFixed(2)} ${(r * Math.sin(rad)).toFixed(2)}`;
    };
    const sector = (i: number, r: number) =>
      `M 0 0 L ${point(i * step, r)} A ${r} ${r} 0 0 1 ${point((i + 1) * step, r)} Z`;
    return segments.map((m, i) => ({
      path: sector(i, R),
      inner: sector(i, INNER_R),
      angle: (i + 0.5) * step,
      multiplier: m,
      tone: this.tone(m),
      image: FIELD_IMAGES[String(m)] ?? null,
    }));
  }

  label(m: number): string {
    return '×' + m.toLocaleString('de-DE', { maximumFractionDigits: 2 });
  }

  /** Farbe des Felds (Farben der Seite): selten = auffällig (×3 Akzent, ×0,75 gedämpft), ×2 Grün, ×1 schlicht */
  tone(m: number): string {
    if (m >= 3) return 'top';
    if (m >= 2) return 'good';
    if (m < 1) return 'low';
    return 'plain';
  }

  lukaten(v: number): string {
    return LukatenService.format(v);
  }

  signed(v: number): string {
    return (v > 0 ? '+' : v < 0 ? '−' : '±') + LukatenService.format(Math.abs(v));
  }
}
