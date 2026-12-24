import { Component, DestroyRef, computed, inject, input, signal } from '@angular/core';

/**
 * Live-Countdown bis zu einem Zeitpunkt (ISO 8601), sekundengenau als "MM:SS" (ab einer Stunde "H:MM:SS", ab einem
 * Tag "N Tage H Std. M Min."). Für die Sales im Shop (Banner in der Shell + Card auf /klebrigsten/shop).
 */
@Component({
  selector: 'app-sale-countdown',
  standalone: true,
  template: `<span class="countdown" [attr.aria-label]="'noch ' + text()">{{ text() }}</span>`,
  styles: [':host { font-variant-numeric: tabular-nums; }'],
})
export class SaleCountdownComponent {
  until = input.required<string>();

  private now = signal(Date.now());

  constructor() {
    const id = setInterval(() => this.now.set(Date.now()), 1000);
    inject(DestroyRef).onDestroy(() => clearInterval(id));
  }

  text = computed(() => {
    const left = Math.max(0, Math.floor((Date.parse(this.until()) - this.now()) / 1000));
    const d = Math.floor(left / 86400), h = Math.floor((left % 86400) / 3600), m = Math.floor((left % 3600) / 60), s = left % 60;
    const hh = String(h).padStart(2, '0'), mm = String(m).padStart(2, '0'), ss = String(s).padStart(2, '0');
    // ab einem Tag (Weihnachts-Sale) mit ausgeschriebenen Einheiten: "2 Tage 15 Std. 14 Min." — "2 Tage 15:14:53"
    // läse sich wie eine Uhrzeit bzw. wie nur der Rest von heute
    if (d > 0) return `${d} ${d === 1 ? 'Tag' : 'Tage'} ${h} Std. ${m} Min.`;
    return h > 0 ? `${h}:${mm}:${ss}` : `${mm}:${ss}`;
  });
}
