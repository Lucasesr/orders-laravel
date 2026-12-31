import { Injectable } from '@angular/core';

export type DecisionKind = 'approve' | 'reject';

/**
 * Um actionId por (pedido, ação) enquanto a decisão não tiver resposta. Repetir o clique ou reenviar
 * depois de falha de rede usa o mesmo actionId, então nunca há efeito duplicado.
 */
@Injectable({ providedIn: 'root' })
export class Decisions {
  private readonly ids = new Map<string, string>();

  actionFor(orderId: string, kind: DecisionKind): string {
    const key = `${orderId}:${kind}`;
    let id = this.ids.get(key);
    if (!id) {
      id = crypto.randomUUID();
      this.ids.set(key, id);
    }
    return id;
  }

  settled(orderId: string, kind: DecisionKind): void {
    this.ids.delete(`${orderId}:${kind}`);
  }
}
