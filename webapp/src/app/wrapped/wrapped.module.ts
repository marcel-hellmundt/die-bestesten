import { NgModule } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule, Routes } from '@angular/router';
import { CountUpDirective } from '../core/count-up.directive';
import { FitWordsDirective } from '../core/fit-words.directive';
import { WrappedComponent } from './wrapped.component';

// /wrapped — Jahresrückblick in der Weihnachtszeit (Zeitfenster + Banner: core/wrapped.service.ts)
const routes: Routes = [
  { path: '', component: WrappedComponent },
];

@NgModule({
  declarations: [WrappedComponent],
  imports: [CommonModule, RouterModule.forChild(routes), CountUpDirective, FitWordsDirective],
})
export class WrappedModule {}
