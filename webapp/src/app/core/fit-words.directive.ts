import { AfterViewInit, Directive, ElementRef, OnDestroy, inject, input } from '@angular/core';

/**
 * Schrift so weit verkleinern, bis kein Wort mehr über den Rand ragt — z.B. lange Titel wie "Punktemaschine" auf
 * schmalen Handys: `<h1 appFitWords>…</h1>`. Anders als fitText (eine Zeile, nowrap) darf hier zwischen Wörtern
 * umgebrochen werden, in einem Wort nie (setzt overflow-wrap: normal, überschreibt das break-word aus _reset.scss).
 * Ausgangsgröße ist die aus dem CSS; neu gemessen, wenn sich die Breite oder der Text ändert oder die Schrift fertig
 * geladen ist.
 * Das Element braucht eine feste Breite (Block bzw. align-self: stretch), sonst wächst es mit dem Wort mit.
 */
@Directive({ selector: '[appFitWords]', standalone: true })
export class FitWordsDirective implements AfterViewInit, OnDestroy {
  private el = inject(ElementRef<HTMLElement>);

  /** kleinste Schriftgröße in px */
  readonly appFitWordsMin = input(20);

  private observer?: ResizeObserver;
  private textObserver?: MutationObserver;
  private lastWidth = -1;

  ngAfterViewInit(): void {
    const node = this.el.nativeElement as HTMLElement;
    node.style.overflowWrap = 'normal';
    node.style.wordBreak = 'normal';
    this.fit();
    document.fonts?.ready.then(() => this.fit());
    this.observer = new ResizeObserver(() => {
      if (node.clientWidth !== this.lastWidth) this.fit();
    });
    this.observer.observe(node);
    // neuer Text im selben Element (z.B. Angular aktualisiert nur die Bindung) — fit() ändert nur style, löst das
    // hier also nicht wieder aus
    this.textObserver = new MutationObserver(() => this.fit());
    this.textObserver.observe(node, { characterData: true, childList: true, subtree: true });
  }

  ngOnDestroy(): void {
    this.observer?.disconnect();
    this.textObserver?.disconnect();
  }

  private fit(): void {
    const node = this.el.nativeElement as HTMLElement;
    node.style.fontSize = '';
    this.lastWidth = node.clientWidth;
    let size = parseFloat(getComputedStyle(node).fontSize);
    while (node.scrollWidth > node.clientWidth + 1 && size > this.appFitWordsMin()) {
      size -= 1;
      node.style.fontSize = `${size}px`;
    }
  }
}
