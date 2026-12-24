import { Component, HostListener, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { StickerSale, StickerStatusService } from '../../core/sticker-status.service';
import { MatchdaySummaryService } from '../../core/matchday-summary.service';
import { WrappedService } from '../../core/wrapped.service';

/** je Jahr eine eigene Markierung — nächstes Weihnachten erscheint das Banner wieder */
function dismissedKey(year: number): string {
  return `christmas_sale_banner_dismissed_${year}`;
}

/** Banner auf diesem Gerät dieses Jahr schon weggeklickt? (auch für den UI-Test in der Verwaltung) */
export function isChristmasSaleBannerDismissed(year = new Date().getFullYear()): boolean {
  try { return localStorage.getItem(dismissedKey(year)) === '1'; } catch { return false; }
}

/** UI-Test: Markierung löschen — solange der Sale läuft, erscheint das Banner wieder (nur dieses Gerät). */
export function resetChristmasSaleBannerDismissed(year = new Date().getFullYear()): void {
  try { localStorage.removeItem(dismissedKey(year)); } catch { /* egal */ }
}

/**
 * Weihnachts-Sale (24.–26.12., Rabatt auf alles im Sticker-Shop, Lukaten wie Euro): wer die Seite in diesem
 * Zeitraum aufruft, sieht einmal groß diesen Hinweis mit Countdown bis zum Ende. Weggeklickt (oder zum Shop
 * gegangen) kommt er dieses Jahr nicht wieder — gemerkt im Browser (localStorage, je Gerät und Jahr). Danach weist
 * nur noch die Card oben im Shop auf den Sale hin. Nur für Manager mit Sticker-Album; wartet, solange eine andere
 * Einblendung (Spieltags-Zusammenfassung, neue Packs wie das Weihnachts-Pack, Wrapped-Banner) offen ist.
 */
@Component({
  selector: 'app-christmas-sale-banner',
  standalone: false,
  templateUrl: './christmas-sale-banner.component.html',
  styleUrl: './christmas-sale-banner.component.scss',
})
export class ChristmasSaleBannerComponent {
  private stickers = inject(StickerStatusService);
  private summary = inject(MatchdaySummaryService);
  private wrapped = inject(WrappedService);
  private router = inject(Router);

  private dismissed = signal(isChristmasSaleBannerDismissed());

  private preview = computed(() => this.stickers.saleBannerPreview() === 'christmas');

  /** Funkelnde Sterne im Hintergrund — Position, Größe, Verzögerung je Stern */
  readonly stars = Array.from({ length: 14 }, (_, i) => ({
    left: (i * 41 + 7) % 100,
    top: (i * 29 + 11) % 100,
    size: 6 + (i * 5) % 8,
    delay: -((i * 0.9) % 3),
  }));

  /** Fenster für den Countdown — in der Admin-Vorschau ohne laufenden Weihnachts-Sale: ab jetzt 3 Tage */
  readonly sale = computed<StickerSale | null>(() =>
    this.preview() ? this.stickers.previewSale('christmas') : this.stickers.sale());

  /** gleicher Rabatt auf Lukaten und Euro → eine große Zahl ("auf alles"), sonst zwei */
  readonly samePct = computed(() => {
    const s = this.sale();
    return !!s && s.lukaten_pct === s.eur_pct;
  });

  /** letzter Tag des Sales (ends_at ist Mitternacht danach) */
  readonly lastDay = computed(() => {
    const s = this.sale();
    return s ? new Date(Date.parse(s.ends_at) - 1000) : null;
  });

  visible = computed(() => this.preview() || (
    !this.dismissed()
    && this.stickers.enabled()
    && this.stickers.realSaleOf('christmas') // Shop-Vorschau der Admins löst das echte Banner nicht aus
    && this.stickers.tabVisible()
    && !this.stickers.announcing()
    && !this.summary.blocking()
    && !this.wrapped.bannerDue())); // das Wrapped-Banner kommt zuerst

  @HostListener('document:keydown.escape')
  onEscape(): void { if (this.visible()) this.dismiss(); }

  dismiss(): void {
    // Vorschau: nur schließen, nichts merken
    if (this.preview()) { this.stickers.saleBannerPreview.set(null); return; }
    this.dismissed.set(true);
    try { localStorage.setItem(dismissedKey(new Date().getFullYear()), '1'); } catch { /* privates Fenster o.ä. */ }
  }

  goShop(): void {
    this.dismiss();
    this.router.navigateByUrl('/klebrigsten/shop');
  }
}
