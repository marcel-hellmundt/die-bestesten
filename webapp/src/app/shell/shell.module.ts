import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule, Routes } from '@angular/router';
import { ShellComponent } from './shell.component';
import { NavComponent } from './nav/nav.component';
import { TopbarComponent } from './topbar/topbar.component';
import { AuthGuard } from '../auth/auth.guard';
import { AdminGuard } from '../auth/admin.guard';
import { IconComponent } from '../core/icon/icon.component';
import { AchievementNotificationComponent } from './achievement-notification/achievement-notification.component';
import { BottomSheetComponent } from './bottom-sheet/bottom-sheet.component';
import { CreateTeamComponent } from './create-team/create-team.component';
import { StickerSharedModule } from '../stickers/sticker-shared.module';
import { MatchdaySummaryComponent } from './matchday-summary/matchday-summary.component';
import { MatchdayWheelComponent } from './matchday-summary/matchday-wheel/matchday-wheel.component';
import { MatchdayWheelDialogComponent } from './matchday-summary/matchday-wheel-dialog/matchday-wheel-dialog.component';
import { FitTextDirective } from '../core/fit-text.directive';
import { SaleBannerComponent } from './sale-banner/sale-banner.component';
import { WrappedBannerComponent } from './wrapped-banner/wrapped-banner.component';
import { ChristmasSaleBannerComponent } from './christmas-sale-banner/christmas-sale-banner.component';
import { SaleCountdownComponent } from '../core/sale-countdown.component';

const routes: Routes = [
  {
    path: '',
    component: ShellComponent,
    canActivate: [AuthGuard],
    children: [
      { path: '', loadChildren: () => import('../home/home.module').then(m => m.HomeModule) },
      { path: 'liga',          loadChildren: () => import('../liga/liga.module').then(m => m.LigaModule) },
      { path: 'team',          loadChildren: () => import('../team/team.module').then(m => m.TeamModule) },
      { path: 'markt',         loadChildren: () => import('../markt/markt.module').then(m => m.MarktModule) },
      { path: 'manager',       loadChildren: () => import('../manager/manager.module').then(m => m.ManagerModule) },
      { path: 'daten',         loadChildren: () => import('../data/data.module').then(m => m.DataModule) },
      { path: 'verwaltung',    loadChildren: () => import('../admin/admin.module').then(m => m.AdminModule), canActivate: [AdminGuard] },
      { path: 'karte',         loadChildren: () => import('../map/map.module').then(m => m.MapModule) },
      { path: 'klebrigsten',   loadChildren: () => import('../stickers/stickers.module').then(m => m.StickersModule) },
      { path: 'lukaten',       loadChildren: () => import('../lukaten/lukaten.module').then(m => m.LukatenModule) },
      { path: 'spielo',        loadChildren: () => import('../arcade/arcade.module').then(m => m.ArcadeModule) },
      { path: 'wrapped',       loadChildren: () => import('../wrapped/wrapped.module').then(m => m.WrappedModule) },
      { path: 'einstellungen',  loadChildren: () => import('../settings/settings.module').then(m => m.SettingsModule) },
      { path: 'achievements',    loadChildren: () => import('../achievements/achievements.module').then(m => m.AchievementsModule) },
      { path: 'benachrichtigungen', loadChildren: () => import('../notifications/notifications.module').then(m => m.NotificationsModule) },
    ]
  }
];

@NgModule({
  declarations: [ShellComponent, NavComponent, TopbarComponent, IconComponent, AchievementNotificationComponent, BottomSheetComponent, CreateTeamComponent, MatchdaySummaryComponent, MatchdayWheelDialogComponent, SaleBannerComponent, ChristmasSaleBannerComponent, WrappedBannerComponent],
  imports: [
    CommonModule,
    RouterModule.forChild(routes),
    StickerSharedModule, // "Die Klebrigsten": globale Ankündigung neuer Packs
    SaleCountdownComponent, // Countdown in den Sale-Bannern
    FitTextDirective,    // Geburtstags-Hinweis im Benutzermenü passt sich einer Zeile an
    MatchdayWheelComponent, // Glücksrad "Dreh den Nils" — eigenes Popup nach der Spieltags-Zusammenfassung
  ]
})
export class ShellModule {}
