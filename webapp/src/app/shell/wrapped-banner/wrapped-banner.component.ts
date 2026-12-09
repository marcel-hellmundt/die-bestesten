import { Component, HostListener, computed, inject } from '@angular/core';
import { Router } from '@angular/router';
import { WrappedService } from '../../core/wrapped.service';
import { StickerStatusService } from '../../core/sticker-status.service';
import { MatchdaySummaryService } from '../../core/matchday-summary.service';

/**
 * Wrapped (Jahresrückblick): im Zeitfenster einmal groß über der Seite — "Jetzt ansehen" führt zu /wrapped,
 * "Überspringen" schließt. Danach erscheint es nie wieder (je Konto, siehe WrappedService). Wartet, solange eine
 * andere Einblendung (Spieltags-Zusammenfassung, neue Packs) offen ist; der Nacht-Sale wartet auf dieses Banner.
 */
@Component({
  selector: 'app-wrapped-banner',
  standalone: false,
  templateUrl: './wrapped-banner.component.html',
  styleUrl: './wrapped-banner.component.scss',
})
export class WrappedBannerComponent {
  private wrapped = inject(WrappedService);
  private stickers = inject(StickerStatusService);
  private summary = inject(MatchdaySummaryService);
  private router = inject(Router);

  readonly year = computed(() => this.wrapped.status()?.year ?? new Date().getFullYear());
  /** Schneeflocken — Position, Größe, Dauer und Verzögerung je Flocke */
  readonly flakes = Array.from({ length: 18 }, (_, i) => ({
    left: (i * 37) % 100,
    size: 4 + (i * 7) % 6,
    duration: 6 + (i * 3) % 7,
    delay: -((i * 1.7) % 8),
  }));

  visible = computed(() => this.wrapped.bannerPreview() || (
    this.wrapped.bannerDue()
    && !this.router.url.startsWith('/wrapped')
    && this.stickers.tabVisible()
    && !this.stickers.announcing()
    && !this.summary.blocking()));

  @HostListener('document:keydown.escape')
  onEscape(): void { if (this.visible()) this.skip(); }

  skip(): void {
    this.wrapped.dismissBanner();
  }

  open(): void {
    this.wrapped.dismissBanner();
    this.router.navigateByUrl('/wrapped');
  }
}
