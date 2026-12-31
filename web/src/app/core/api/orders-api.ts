import type { CreateLine, CreateResult, Customer, Order, OrderQuery, Page, Product, Summary, User } from './models';

/** Uma interface, dois adaptadores (mock e http). Ambos lançam ApiProblem. */
export interface OrdersApi {
  login(email: string, password: string): Promise<{ token: string; user: User }>;
  /** Invalida o token no servidor. */
  logout(): Promise<void>;
  me(): Promise<User>;
  customers(): Promise<Customer[]>;
  products(search?: string): Promise<Product[]>;
  summary(): Promise<Summary>;
  listOrders(query: OrderQuery): Promise<Page<Order>>;
  getOrder(id: string): Promise<Order>;
  createOrder(idempotencyKey: string, customerId: string, items: CreateLine[]): Promise<CreateResult>;
  approve(id: string, actionId: string, note?: string): Promise<Order>;
  reject(id: string, actionId: string, note: string): Promise<Order>;
}
