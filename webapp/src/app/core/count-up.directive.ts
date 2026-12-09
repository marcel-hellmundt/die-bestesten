import { Directive, ElementRef, OnChanges, OnDestroy, inject, input } from '@angular/core';

/**
 * Zahl, die beim Erscheinen von 0 auf den Wert hochzählt (deutsche Schreibweise), z.B. auf den Wrapped-Slides:
 * `<b [appCountUp]="65"></b>`. Respektiert prefers-reduced-motion (dann sofort der Endwert).
 */
@Directive({ selector: '[appCountUp]', standalone: true })
export class CountUpDirective implements OnChanges, OnDestroy {
  private el = inject(ElementRef<HTMLElement>);

  readonly appCountUp = input.required<number>();
  readonly decimals = input(0);
  /** Dauer in ms */
  readonly duration = input(1400);
  /** Verzögerung in ms (passend zur Eintritts-Animation) */
  readonly delay = input(0);

  private frame = 0;
  private timer: ReturnType<typeof setTimeout> | undefined;

  ngOnChanges(): void {
    this.stop();
    const target = this.appCountUp();
    const format = new Intl.NumberFormat('de-DE', {
      minimumFractionDigits: this.decimals(), maximumFractionDigits: this.decimals(),
    });
    const node = this.el.nativeElement as HTMLElement;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
      node.textContent = format.format(target);
      return;
    }
    node.textContent = format.format(0);
    this.timer = setTimeout(() => {
      const start = performance.now();
      const step = (now: number) => {
        const t = Math.min(1, (now - start) / this.duration());
        const eased = 1 - Math.pow(1 - t, 3);
        // auf die angezeigten Stellen runden, + 0 macht aus -0 eine 0 (sonst blitzt beim Zählen ins Negative "-0" auf)
        const p = 10 ** this.decimals();
        node.textContent = format.format(Math.round(target * eased * p) / p + 0);
        if (t < 1) this.frame = requestAnimationFrame(step);
      };
      this.frame = requestAnimationFrame(step);
    }, this.delay());
  }

  ngOnDestroy(): void { this.stop(); }

  private stop(): void {
    cancelAnimationFrame(this.frame);
    clearTimeout(this.timer);
  }
}
