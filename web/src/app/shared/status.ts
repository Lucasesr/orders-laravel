import { Component, computed, inject, input } from '@angular/core';
import { I18n } from '../core/i18n/i18n';
import type { OrderStatus } from '../core/api/models';

@Component({
  selector: 'app-status',
  template: `<span class="status" [attr.data-status]="status()">{{ label() }}</span>`,
})
export class StatusBadge {
  readonly status = input.required<OrderStatus>();
  private readonly i18n = inject(I18n);
  readonly label = computed(() => this.i18n.t(`status.${this.status()}`));
}
