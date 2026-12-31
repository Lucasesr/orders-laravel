import type { Order, Product } from './api/models';

export interface CoverageLine {
  productId: string;
  sku: string;
  name: string;
  needed: number;
  available: number;
  short: number;
}

/** Quanto do pedido o estoque atual cobre. Itens repetidos do mesmo produto são somados. */
export function coverage(order: Order, products: readonly Product[]): CoverageLine[] {
  const need = new Map<string, { sku: string; name: string; qty: number }>();
  for (const item of order.items) {
    const entry = need.get(item.productId) ?? { sku: item.sku, name: item.name, qty: 0 };
    entry.qty += item.quantity;
    need.set(item.productId, entry);
  }
  return [...need].map(([productId, entry]) => {
    const available = products.find((p) => p.id === productId)?.stock ?? 0;
    return { productId, sku: entry.sku, name: entry.name, needed: entry.qty, available, short: Math.max(0, entry.qty - available) };
  });
}

export function isCovered(lines: readonly CoverageLine[]): boolean {
  return lines.every((l) => l.short === 0);
}
