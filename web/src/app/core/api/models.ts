// Tipos espelham contracts/orders.yaml. Valores monetários em centavos de BRL.
export type Role = 'manager' | 'seller';
export type OrderStatus = 'pending_approval' | 'approved' | 'processing' | 'shipped' | 'rejected';
export type OrderEventType = 'created' | 'approved' | 'rejected' | 'processing' | 'shipped';

export type ProblemCode =
  | 'invalid_credentials'
  | 'unauthenticated'
  | 'forbidden'
  | 'not_found'
  | 'method_not_allowed'
  | 'validation_failed'
  | 'invalid_transition'
  | 'insufficient_stock'
  | 'action_id_conflict'
  | 'idempotency_conflict'
  | 'rate_limited'
  | 'internal_error';

export interface User {
  id: string;
  name: string;
  email: string;
  role: Role;
}

export interface Customer {
  id: string;
  name: string;
  city: string;
}

export interface Product {
  id: string;
  sku: string;
  name: string;
  priceCents: number;
  stock: number;
  lowStockThreshold: number;
}

export interface OrderItem {
  productId: string;
  sku: string;
  name: string;
  quantity: number;
  unitPriceCents: number;
}

export interface OrderEvent {
  type: OrderEventType;
  at: string;
  actor: string | null;
  note: string | null;
}

export interface Order {
  id: string;
  number: string;
  status: OrderStatus;
  customer: Customer;
  items: OrderItem[];
  totalCents: number;
  createdAt: string;
  events: OrderEvent[];
}

export interface PageMeta {
  page: number;
  perPage: number;
  total: number;
}

export interface Page<T> {
  data: T[];
  meta: PageMeta;
}

export interface Summary {
  byStatus: Record<OrderStatus, number>;
  pendingTotalCents: number;
  lowStock: Product[];
}

export interface OrderQuery {
  status?: OrderStatus;
  search?: string;
  page?: number;
  perPage?: number;
}

export interface CreateLine {
  productId: string;
  quantity: number;
}

export interface CreateResult {
  order: Order;
  /** false quando a Idempotency-Key já existia com o mesmo corpo (200 no contrato). */
  created: boolean;
}

export const ORDER_STATUSES: readonly OrderStatus[] = ['pending_approval', 'approved', 'processing', 'shipped', 'rejected'];
