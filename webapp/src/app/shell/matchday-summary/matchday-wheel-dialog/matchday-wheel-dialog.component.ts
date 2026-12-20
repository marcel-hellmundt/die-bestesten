import { Component, HostListener, computed, inject, signal } from '@angular/core';
import { MatchdaySummary, MatchdaySummaryService } from '../../../core/matchday-summary.service';

/**
 * "Dreh den Nils" als eigenes Popup: erscheint nach dem Schließen der Spieltags-Zusammenfassung, je Zusammenfassung mit
 * freigeschaltetem, noch nicht gedrehtem Rad und mind. 2 Lukaten für Einträge (MatchdaySummaryService.wheels). Vor dem
 * Dreh lässt es sich auf später verschieben — dann über die Benachrichtigung zum Spieltag nachholbar (die Zusammenfassung
 * öffnet sich, danach wieder das Rad). Nach dem Dreh "Weiter" zum nächsten bzw. "Fertig".
 */
@Component({
  selector: 'app-matchday-wheel-dialog',
  standalone: false,
  templateUrl: './matchday-wheel-dialog.component.html',
  styleUrl: './matchday-wheel-dialog.component.scss',
})
export class MatchdayWheelDialogComponent {
  svc = inject(MatchdaySummaryService);

  current = computed<MatchdaySummary | null>(() => this.svc.wheels()[0] ?? null);
  /** je Rad neu bauen (track) — Liste mit einem Eintrag */
  pages = computed(() => {
    const s = this.current();
    return s ? [s] : [];
  });
  more = computed(() => this.svc.wheels().length > 1);
  /** Rad, das schon gedreht hat und steht */
  private spun = signal<MatchdaySummary | null>(null);
  /** das angezeigte Rad ist gedreht und steht */
  done = computed(() => this.spun() === this.current());

  @HostListener('document:keydown.escape')
  onEscape(): void {
    if (this.current()) this.close();
  }

  onSpun(s: MatchdaySummary): void {
    this.spun.set(s);
  }

  close(): void {
    const s = this.current();
    if (s) this.svc.closeWheel(s);
  }
}
