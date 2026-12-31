import { Routes } from '@angular/router';
import { authGuard } from './core/auth.guard';
import { LoginPage } from './features/login/login';
import { OverviewPage } from './features/overview/overview';
import { OrdersPage } from './features/orders/orders';
import { OrderDetailPage } from './features/orders/order-detail';
import { OrderCreatePage } from './features/orders/order-create';
import { ProductsPage } from './features/products/products';

export const routes: Routes = [
  { path: 'login', component: LoginPage, title: 'Entrar · Pedidos' },
  { path: 'overview', component: OverviewPage, canActivate: [authGuard] },
  { path: 'orders', component: OrdersPage, canActivate: [authGuard] },
  // "new" precisa vir antes de ":id", senão vira um pedido chamado "new".
  { path: 'orders/new', component: OrderCreatePage, canActivate: [authGuard] },
  { path: 'orders/:id', component: OrderDetailPage, canActivate: [authGuard] },
  { path: 'products', component: ProductsPage, canActivate: [authGuard] },
  { path: '', pathMatch: 'full', redirectTo: 'overview' },
  { path: '**', redirectTo: 'overview' },
];
