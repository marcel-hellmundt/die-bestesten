import { Component, computed, inject, input } from '@angular/core';
import { StickerAlbumService } from '../album/sticker-album.service';
import { POSITION_LABEL, Sticker, TIER_LABEL } from '../album/album.model';

/**
 * Kleine Sticker-Kachel für Tauschangebote: Bild (Spielerfoto/Wappen/Stadion), Name, Verein, Marktwert,
 * Rand in Seltenheitsfarbe; compact = nur Bild mit Wert-Badge (Tauschangebote). Braucht einen StickerAlbumService im Injector der Seite.
 */
@Component({
  selector: 'app-sticker-chip',
  standalone: false,
  template: `
    @let s = sticker();
    @if (compact()) {
      <!-- kompakt: nur das Bild im Seltenheitsrahmen, Wert als Badge, Rest im Tooltip -->
      <span class="mini mini--{{ s.tier }}" [title]="compactTitle()">
        <span class="mini__img">
          @if (image(); as url) { <img [src]="url" alt="" loading="lazy" /> }
          @else { <img class="chip__placeholder" src="img/placeholders/player.png" alt="" /> }
        </span>
        @if (shortValue(); as v) { <span class="mini__value">{{ v }}</span> }
      </span>
    } @else {
    <span class="chip chip--{{ s.tier }}" [class.chip--selected]="selected()" [title]="tierLabel[s.tier]">
      <span class="chip__img">
        @if (image(); as url) { <img [src]="url" alt="" loading="lazy" /> }
        @else { <img class="chip__placeholder" src="img/placeholders/player.png" alt="" /> }
      </span>
      <span class="chip__text">
        <span class="chip__name">{{ s.displayname }}</span>
        <span class="chip__meta">
          <img class="chip__logo" [src]="clubLogo()" alt="" />
          {{ s.kind === 'logo' ? 'Wappen' : s.kind === 'stadium' ? 'Stadion' : (s.position ? positionLabel[s.position] : '') }}
          @if (marketValue(); as mv) { <span class="chip__value">· {{ mv }}</span> }
        </span>
      </span>
      @if (selected()) { <span class="chip__check" aria-hidden="true">✓</span> }
    </span>
    }
  `,
  styleUrl: './sticker-chip.component.scss',
})
export class StickerChipComponent {
  private album = inject(StickerAlbumService);

  sticker = input.required<Sticker>();
  selected = input(false);
  /** Nur Bild + Wert-Badge (Tauschangebote), Name usw. im Tooltip */
  compact = input(false);

  image = computed(() => this.album.stickerImageUrl(this.sticker()));
  clubLogo = computed(() => this.album.clubLogoUrl(this.album.clubs()[this.sticker().clubIdx]));

  // Eingefrorener Gewichtungs-Marktwert (Wappen/Stadion: fiktiver Wert nach Tabellenplatz) — je höher, desto seltener
  marketValue = computed(() => {
    const p = this.sticker().price;
    return p ? (p / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 2 }) + ' Mio' : null;
  });

  /** "2,5" (Mio) für die Badge der kompakten Kachel */
  shortValue = computed(() => {
    const p = this.sticker().price;
    return p ? (p / 1e6).toLocaleString('de-DE', { maximumFractionDigits: 1 }) : null;
  });
  compactTitle = computed(() => {
    const s = this.sticker();
    const what = s.kind === 'logo' ? 'Wappen' : s.kind === 'stadium' ? 'Stadion' : (s.position ? POSITION_LABEL[s.position] : '');
    return [s.displayname, what, this.marketValue(), TIER_LABEL[s.tier]].filter(Boolean).join(' · ');
  });

  readonly tierLabel = TIER_LABEL;
  readonly positionLabel = POSITION_LABEL;
}
