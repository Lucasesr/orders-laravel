import { Component, inject, signal } from '@angular/core';
import { FormsModule, NgForm } from '@angular/forms';
import { Router } from '@angular/router';
import { ApiProblem } from '../../core/api/problem';
import { errorKey } from '../../core/errors';
import { I18n } from '../../core/i18n/i18n';
import { Session } from '../../core/session';

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

@Component({
  selector: 'app-login',
  imports: [FormsModule],
  templateUrl: './login.html',
})
export class LoginPage {
  readonly i18n = inject(I18n);
  private readonly session = inject(Session);
  private readonly router = inject(Router);
  readonly email = signal('');
  readonly password = signal('');
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly fieldError = signal<string | null>(null);
  readonly demoPassword = 'demo-password';

  async submit(form: NgForm): Promise<void> {
    if (form.invalid) return;
    this.fieldError.set(null);
    this.error.set(null);
    const email = this.email().trim();
    if (!email || !this.password()) {
      this.fieldError.set(this.i18n.t('login.required'));
      return;
    }
    if (!EMAIL.test(email)) {
      this.fieldError.set(this.i18n.t('login.invalidEmail'));
      return;
    }
    await this.signIn(email, this.password());
  }

  profile(role: 'manager' | 'seller'): void {
    void this.signIn(role === 'manager' ? 'manager@example.com' : 'seller@example.com', this.demoPassword);
  }

  private async signIn(email: string, password: string): Promise<void> {
    this.busy.set(true);
    this.error.set(null);
    try {
      await this.session.login(email, password);
      await this.router.navigateByUrl('/overview');
    } catch (err) {
      this.error.set(this.i18n.t(errorKey(err)));
      if (!(err instanceof ApiProblem)) console.error(err);
    } finally {
      this.busy.set(false);
    }
  }
}
