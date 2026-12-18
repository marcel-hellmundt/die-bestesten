import { Component, DestroyRef, EventEmitter, OnInit, Output, inject, input, signal } from '@angular/core';
import { LukatenService } from '../../../core/lukaten.service';
import { MatchdaySummary, MatchdaySummaryService, WheelSpin } from '../../../core/matchday-summary.service';

/** So oft steht das Rad hintereinander im Streifen — genug Vorlauf für ein paar Runden (siehe spin) */
const COPIES = 8;
const SPIN_MS = 2600;
const SPIN_MS_REDUCED = 400;

/**
 * "Dreh den Nils" — Glücksrad in der Spieltags-Zusammenfassung: eine einzelne Walze wie in der Spielhalle (man schaut
 * von vorn auf das Rad, die Felder fallen nach unten), jedes Feld ein Faktor für die Lukaten für Einträge dieses
 * Spieltags. Einmal drehen; gewürfelt wird auf dem Server, die Walze dreht danach genau auf das Feld. Das Ergebnis
 * (und der neue Betrag) erscheint, wenn sie steht. Ist schon gedreht, steht die Walze auf dem Feld von damals.
 *
 * Der Streifen steht im DOM von unten nach oben (umgekehrt), ein größerer pos schiebt ihn nach unten — wie bei
 * SlotMachineComponent.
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
  /** nach dem Dreh, sobald die Walze steht — die Zusammenfassung zeigt dann den neuen Betrag */
  @Output() spun = new EventEmitter<WheelSpin>();

  segments: number[] = [];
  cells: number[] = [];      // Streifen von unten nach oben (so steht er im DOM)
  pos = signal(0);
  duration = signal(0);
  spinning = signal(false);
  result = signal<WheelSpin | null>(null);
  error = signal<string | null>(null);

  private reducedMotion = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit(): void {
    this.destroyRef.onDestroy(() => clearTimeout(this.timer));
    const wheel = this.summary().wheel;
    this.segments = wheel?.segments ?? [];
    this.cells = Array.from({ length: COPIES }, () => this.segments).flat().reverse();
    const spin = wheel?.spin ?? null;
    this.result.set(spin);
    // steht wie nach dem Dreh, sonst auf einem zufälligen Feld
    const start = spin?.segment ?? Math.floor(Math.random() * this.segments.length);
    this.pos.set(this.segments.length + start);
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

  /** ein paar Runden drehen und genau auf dem gewürfelten Feld einrasten, danach unauffällig zurücksetzen */
  private animate(r: WheelSpin): void {
    const length = this.segments.length;
    const ms = this.reducedMotion ? SPIN_MS_REDUCED : SPIN_MS;
    this.duration.set(ms);
    this.pos.set((COPIES - 2) * length + r.segment);
    this.timer = setTimeout(() => {
      this.duration.set(0);
      this.pos.set(length + r.segment);
      this.spinning.set(false);
      this.result.set(r);
      this.spun.emit(r);
    }, ms + 80);
  }

  /** Verschiebung des umgekehrten Streifens: Zelle pos steht in der mittleren Reihe des Fensters (in Zellenhöhen) */
  offset(): number {
    return this.cells.length - 2 - this.pos();
  }

  label(m: number): string {
    return '×' + m.toLocaleString('de-DE', { maximumFractionDigits: 2 });
  }

  /** Farbe des Felds: selten = auffällig (×3 Gold, ×0,75 Grau), ×2 Grün, ×1 schlicht */
  tone(m: number): string {
    if (m >= 3) return 'gold';
    if (m >= 2) return 'green';
    if (m < 1) return 'grey';
    return 'plain';
  }

  lukaten(v: number): string {
    return LukatenService.format(v);
  }

  signed(v: number): string {
    return (v > 0 ? '+' : v < 0 ? '−' : '±') + LukatenService.format(Math.abs(v));
  }
}
