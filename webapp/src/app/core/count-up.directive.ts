import { Directive, ElementRef, OnChanges, OnDestroy, inject, input } from '@angular/core';

/**
 * Zahl, die beim Erscheinen von 0 auf den Wert hochzählt (deutsche Schreibweise), z.B. auf den Wrapped-Slides:
 * `<b [appCountUp]="65"></b>`. Respektiert prefers-reduced-motion (dann sofort der Endwert).
 * Hält von Anfang an die Breite des Endwerts frei (unsichtbar im selben Feld, die laufende Zahl rechtsbündig
 * darüber) — so bricht die Zeile während des Zählens nicht um.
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
  /** laufende Zahl */
  private current?: HTMLSpanElement;
  /** Endwert, unsichtbar — gibt die Breite vor */
  private final?: HTMLSpanElement;
  private timer: ReturnType<typeof setTimeout> | undefined;

  ngOnChanges(): void {
    this.stop();
    const target = this.appCountUp();
    const format = new Intl.NumberFormat('de-DE', {
      minimumFractionDigits: this.decimals(), maximumFractionDigits: this.decimals(),
    });
    const node = this.slots();
    this.final!.textContent = format.format(target);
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

  /** Beide Zahlen in derselben Rasterzelle: die Breite richtet sich nach der breiteren (dem Endwert) */
  private slots(): HTMLSpanElement {
    if (!this.current) {
      const host = this.el.nativeElement as HTMLElement;
      host.style.display = 'inline-grid';
      const cell = 'grid-area: 1 / 1; justify-self: end;';
      this.final = document.createElement('span');
      this.final.style.cssText = cell + 'visibility: hidden;';
      this.final.setAttribute('aria-hidden', 'true');
      this.current = document.createElement('span');
      this.current.style.cssText = cell;
      host.replaceChildren(this.final, this.current);
    }
    return this.current;
  }

  private stop(): void {
    cancelAnimationFrame(this.frame);
    clearTimeout(this.timer);
  }
}
